<?php

/*
	Benchy
	phoromatic_oidc.php: OpenID Connect for the web login, protocol only (discovery, authorize URL, code exchange, signing keys, ID token check)

	This program is free software; you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation; either version 3 of the License, or
	(at your option) any later version.

	This program is distributed in the hope that it will be useful,
	but WITHOUT ANY WARRANTY; without even the implied warranty of
	MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
	GNU General Public License for more details.

	You should have received a copy of the GNU General Public License
	along with this program. If not, see <http://www.gnu.org/licenses/>.
*/

// Limits of this file. They are why an in-house check is acceptable, so keep them:
//  - RS256 only. Needing ES256, PS256 or anything else means choosing a maintained library then, not extending this.
//  - It only checks ID tokens that Benchy itself fetched from the token endpoint over verified TLS. Back-channel logout tokens, bearer
//    tokens and a desktop client sign-in arrive from outside, where the signature is the only protection: each needs a new review and a library.
//  - The signature is a second layer. The keys come over the same kind of TLS connection as the token, so it does not help if TLS or an
//    accepted CA is compromised; it catches mix-ups, and a bug in it alone lets nobody in.
//  - The bad-token tests (tests/sso, run.sh sso) run at every release that touches this file or moves to a new Ubuntu PHP.
// The pasted CA certificate is passed only as CURLOPT_CAINFO_BLOB on the requests made here. It is never written to a shared file, never set
// process-wide, and never used for the token's signature or for certificates named inside a token (jwk, jku, x5u and x5c are ignored).
// No database and no session in here, and nothing is logged: the caller audits what a refusal says (its message holds no provider text,
// code, token or secret). The only state is a work folder (set_work_dir) for the two lock files and the discovery cache.

class phoromatic_oidc
{
	const MAX_BODY = 262144;       // the most read from any provider response, counted while reading
	const MAX_TOKEN = 65536;
	const MAX_URL = 2048;
	const SKEW = 120;              // seconds allowed on exp, iat and nbf
	const DISCOVERY_TTL = 600;     // a checked discovery document is kept this long
	const FAILURE_TTL = 30;        // a failed discovery is remembered this long, so a down provider isn't asked again at every click
	const SLOTS = 2;               // at most this many requests talk to the provider at once
	const MIN_KEY_BITS = 2048;
	const MAX_CA_BYTES = 65536;

	public static $connect_timeout = 3;
	public static $total_timeout = 5;
	public static $now = null;     // (tests only: a fixed clock)
	protected static $work_dir = null;

	// ---- small helpers ----

	protected static function now()
	{
		return self::$now !== null ? (int)self::$now : time();
	}
	protected static function refuse($reason, $message, $seconds = null)
	{
		return new phoromatic_oidc_refusal($reason, $message, $seconds);
	}
	public static function set_work_dir($dir)
	{
		self::$work_dir = rtrim((string)$dir, '/') . '/';
	}
	protected static function work_dir()
	{
		if(self::$work_dir === null || self::$work_dir === '/')
		{
			throw self::refuse(phoromatic_oidc_refusal::STORAGE, 'The folder for sign-in work files is not set.');
		}
		if(!is_dir(self::$work_dir) && !@mkdir(self::$work_dir, 0700, true) && !is_dir(self::$work_dir))
		{
			throw self::refuse(phoromatic_oidc_refusal::STORAGE, 'The folder for sign-in work files could not be made.');
		}
		return self::$work_dir;
	}
	public static function b64u_encode($bin)
	{
		return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
	}
	public static function b64u_decode($s)
	{
		// Strict: the URL-safe alphabet only, no padding, and the text must be the canonical encoding of what it decodes to
		if(!is_string($s) || $s === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $s) !== 1 || strlen($s) % 4 === 1)
		{
			return false;
		}
		$bin = base64_decode(strtr($s, '-_', '+/'), true);
		return ($bin !== false && self::b64u_encode($bin) === $s) ? $bin : false;
	}
	public static function good_url($url)
	{
		// https, a host, no user information, no fragment, plain printable ASCII, not long
		if(!is_string($url) || $url === '' || strlen($url) > self::MAX_URL || preg_match('/\A[\x21-\x7e]+\z/', $url) !== 1 || strpos($url, '#') !== false)
		{
			return false;
		}
		$p = parse_url($url);
		return is_array($p) && isset($p['scheme'], $p['host']) && $p['scheme'] === 'https' && $p['host'] !== '' && !isset($p['user']) && !isset($p['pass']);
	}
	protected static function json_object($body)
	{
		$body = trim((string)$body);
		if($body === '' || $body[0] !== '{')
		{
			return null;
		}
		try
		{
			$v = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
		}
		catch(Throwable $e)
		{
			return null;
		}
		return is_array($v) ? $v : null;
	}
	protected static function check_settings($s)
	{
		// issuer, client_id, client_secret, redirect_uri; ca_pem is optional
		if(!is_array($s))
		{
			throw self::refuse(phoromatic_oidc_refusal::SETTINGS, 'The sign-in settings are missing.');
		}
		foreach(array('client_id', 'client_secret') as $k)
		{
			if(!isset($s[$k]) || !is_string($s[$k]) || $s[$k] === '' || strlen($s[$k]) > 1024)
			{
				throw self::refuse(phoromatic_oidc_refusal::SETTINGS, 'The sign-in settings lack ' . $k . '.');
			}
		}
		if(!isset($s['issuer'], $s['redirect_uri']) || !self::good_url($s['issuer']) || !self::good_url($s['redirect_uri']) || strpos($s['issuer'], '?') !== false)
		{
			throw self::refuse(phoromatic_oidc_refusal::SETTINGS, 'The issuer or the redirect address is not a usable https address.');
		}
		if(isset($s['ca_pem']) && (!is_string($s['ca_pem']) || strlen($s['ca_pem']) > self::MAX_CA_BYTES))
		{
			throw self::refuse(phoromatic_oidc_refusal::SETTINGS, 'The CA certificate is not usable.');
		}
	}
	public static function fingerprint($s)
	{
		// Names the settings a discovery document and a pending sign-in belong to. The secret is not in it: changing the secret changes
		// nobody's provider, and the fingerprint is kept in session files.
		return hash('sha256', json_encode(array((string)$s['issuer'], (string)$s['client_id'], (string)$s['redirect_uri'], hash('sha256', (string)(isset($s['ca_pem']) ? $s['ca_pem'] : '')))));
	}

	// ---- the two provider slots ----

	public static function acquire_slot()
	{
		// A lock handle, or null at once when both slots are taken. Never waits. Held until release_slot, or until the process ends.
		$dir = self::work_dir();
		$opened = 0;
		for($i = 0; $i < self::SLOTS; $i++)
		{
			$h = @fopen($dir . 'slot-' . $i . '.lock', 'c');
			if($h === false)
			{
				continue;
			}
			$opened++;
			@chmod($dir . 'slot-' . $i . '.lock', 0600);
			if(flock($h, LOCK_EX | LOCK_NB))
			{
				return $h;
			}
			fclose($h);
		}
		if($opened === 0)
		{
			throw self::refuse(phoromatic_oidc_refusal::STORAGE, 'The lock files for sign-in could not be opened.');
		}
		return null;
	}
	public static function release_slot($slot)
	{
		if(is_resource($slot))
		{
			flock($slot, LOCK_UN);
			fclose($slot);
		}
	}
	protected static function take($slot, &$own)
	{
		$own = false;
		if($slot !== null)
		{
			return $slot;
		}
		$slot = self::acquire_slot();
		if($slot === null)
		{
			throw self::refuse(phoromatic_oidc_refusal::BUSY, 'Too many sign-ins are talking to the provider.');
		}
		$own = true;
		return $slot;
	}

	// ---- one HTTPS request to the provider ----

	protected static function request($url, $s, $post = null, $basic = null)
	{
		// array(status, body). https only, no redirects, certificate and name checked, the pasted CA (if any) trusted for this handle only.
		if(!self::good_url($url))
		{
			throw self::refuse(phoromatic_oidc_refusal::BAD_RESPONSE, 'A provider address is not a usable https address.');
		}
		$ca = isset($s['ca_pem']) ? (string)$s['ca_pem'] : '';
		if($ca !== '' && !defined('CURLOPT_CAINFO_BLOB'))
		{
			throw self::refuse(phoromatic_oidc_refusal::SETTINGS, 'This PHP cannot take a CA certificate as text (it needs PHP 8.2).');
		}
		$body = '';
		$too_big = false;
		$headers = array('Accept: application/json');
		if($post !== null)
		{
			$headers[] = 'Content-Type: application/x-www-form-urlencoded';
		}
		if($basic !== null)
		{
			$headers[] = 'Authorization: Basic ' . base64_encode($basic);
		}
		$c = curl_init();
		curl_setopt_array($c, array(
			CURLOPT_URL => $url,
			CURLOPT_PROTOCOLS_STR => 'https',
			CURLOPT_REDIR_PROTOCOLS_STR => 'https',
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
			CURLOPT_CONNECTTIMEOUT => self::$connect_timeout,
			CURLOPT_TIMEOUT => self::$total_timeout,
			CURLOPT_USERAGENT => 'benchy-server',
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_WRITEFUNCTION => function($ch, $data) use (&$body, &$too_big)
			{
				if(strlen($body) + strlen($data) > phoromatic_oidc::MAX_BODY)
				{
					$too_big = true;
					return 0;
				}
				$body .= $data;
				return strlen($data);
			}
		));
		if($ca !== '')
		{
			curl_setopt($c, CURLOPT_CAINFO_BLOB, $ca);
		}
		if($post !== null)
		{
			curl_setopt($c, CURLOPT_POST, true);
			curl_setopt($c, CURLOPT_POSTFIELDS, $post);
		}
		curl_exec($c);
		$errno = curl_errno($c);
		$status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
		unset($c);
		if($too_big)
		{
			throw self::refuse(phoromatic_oidc_refusal::BAD_RESPONSE, 'The provider sent more than ' . (self::MAX_BODY / 1024) . ' KiB.');
		}
		if($errno !== 0)
		{
			if(in_array($errno, array(35, 51, 58, 60, 77, 83, 90), true))
			{
				throw self::refuse(phoromatic_oidc_refusal::TLS, 'The provider\'s certificate is not trusted or does not match its name (curl ' . $errno . ').');
			}
			throw self::refuse(phoromatic_oidc_refusal::UNREACHABLE, 'The provider could not be reached (curl ' . $errno . ').');
		}
		return array($status, $body);
	}

	// ---- discovery, cached ----

	protected static function cache_path($s)
	{
		return self::work_dir() . 'disc-' . substr(self::fingerprint($s), 0, 24) . '.json';
	}
	protected static function cache_read($s)
	{
		$raw = @file_get_contents(self::cache_path($s), false, null, 0, 65536);
		$c = $raw === false ? null : self::json_object($raw);
		if($c === null || !isset($c['fp'], $c['until'], $c['kind']) || $c['fp'] !== self::fingerprint($s) || !is_int($c['until']) || $c['until'] <= self::now())
		{
			return null;
		}
		if($c['kind'] === 'ok' && isset($c['doc']) && is_array($c['doc']))
		{
			return $c;
		}
		return ($c['kind'] === 'fail' && isset($c['reason']) && is_string($c['reason']) && preg_match('/\A[a-z_]{1,32}\z/', $c['reason']) === 1) ? $c : null;
	}
	protected static function cache_write($s, $entry)
	{
		$path = self::cache_path($s);
		$entry['fp'] = self::fingerprint($s);
		$tmp = @tempnam(dirname($path), '.disc-');
		if($tmp === false)
		{
			return;
		}
		if(@file_put_contents($tmp, json_encode($entry)) === false || !@rename($tmp, $path))
		{
			@unlink($tmp);
			return;
		}
		foreach((array)glob(dirname($path) . '/disc-*.json') as $old)
		{
			if($old !== $path)
			{
				@unlink($old);   // a document of settings that are gone
			}
		}
	}
	public static function discovery($s, $slot = null, $fresh = false)
	{
		// The checked endpoints: array(issuer, authorization_endpoint, token_endpoint, jwks_uri, auth_post). From the cache (10 minutes, and a
		// failure 30 seconds) when the settings are the same; otherwise one request, under a slot that is never waited for. $fresh (Check connection
		// on the settings page) asks the provider whatever the cache holds, and leaves the new answer in it.
		self::check_settings($s);
		$hit = $fresh ? null : self::cache_read($s);
		if($hit !== null)
		{
			if($hit['kind'] === 'ok')
			{
				return $hit['doc'];
			}
			throw self::refuse($hit['reason'], 'The provider failed a moment ago (' . $hit['reason'] . '); not asked again yet.');
		}
		$own = false;
		$slot = self::take($slot, $own);
		try
		{
			if(!$fresh && ($hit = self::cache_read($s)) !== null && $hit['kind'] === 'ok')
			{
				return $hit['doc'];   // another request fetched it while this one took the slot
			}
			try
			{
				list($status, $body) = self::request(rtrim($s['issuer'], '/') . '/.well-known/openid-configuration', $s);
				$doc = self::check_discovery($status, $body, $s);
			}
			catch(phoromatic_oidc_refusal $e)
			{
				self::cache_write($s, array('kind' => 'fail', 'until' => self::now() + self::FAILURE_TTL, 'reason' => $e->reason));
				throw $e;
			}
			self::cache_write($s, array('kind' => 'ok', 'until' => self::now() + self::DISCOVERY_TTL, 'doc' => $doc));
			return $doc;
		}
		finally
		{
			if($own)
			{
				self::release_slot($slot);
			}
		}
	}
	protected static function check_discovery($status, $body, $s)
	{
		$d = $status === 200 ? self::json_object($body) : null;
		if($d === null)
		{
			throw self::refuse($status === 200 || $status === 404 ? phoromatic_oidc_refusal::NOT_OIDC : phoromatic_oidc_refusal::UNREACHABLE, 'The issuer address gave no OpenID Connect configuration (status ' . $status . ').');
		}
		if(!isset($d['issuer']) || !is_string($d['issuer']) || rtrim($d['issuer'], '/') !== rtrim($s['issuer'], '/') || !self::good_url($d['issuer']))
		{
			throw self::refuse(phoromatic_oidc_refusal::ISSUER_MISMATCH, 'The provider calls itself something other than the issuer address.');
		}
		foreach(array('authorization_endpoint', 'token_endpoint', 'jwks_uri') as $k)
		{
			if(!isset($d[$k]) || !self::good_url($d[$k]))
			{
				throw self::refuse(phoromatic_oidc_refusal::NOT_OIDC, 'The provider\'s ' . $k . ' is missing or is not a plain https address.');
			}
		}
		if(isset($d['id_token_signing_alg_values_supported']) && (!is_array($d['id_token_signing_alg_values_supported']) || !in_array('RS256', $d['id_token_signing_alg_values_supported'], true)))
		{
			throw self::refuse(phoromatic_oidc_refusal::NO_RS256, 'The provider does not sign ID tokens with RS256.');
		}
		if(isset($d['code_challenge_methods_supported']) && (!is_array($d['code_challenge_methods_supported']) || !in_array('S256', $d['code_challenge_methods_supported'], true)))
		{
			throw self::refuse(phoromatic_oidc_refusal::NO_PKCE, 'The provider does not offer PKCE with S256.');
		}
		if(isset($d['response_types_supported']) && (!is_array($d['response_types_supported']) || !in_array('code', $d['response_types_supported'], true)))
		{
			throw self::refuse(phoromatic_oidc_refusal::NOT_OIDC, 'The provider does not offer the code flow.');
		}
		$methods = isset($d['token_endpoint_auth_methods_supported']) && is_array($d['token_endpoint_auth_methods_supported']) ? $d['token_endpoint_auth_methods_supported'] : array();
		return array('issuer' => $d['issuer'], 'authorization_endpoint' => $d['authorization_endpoint'], 'token_endpoint' => $d['token_endpoint'], 'jwks_uri' => $d['jwks_uri'],
			'auth_post' => in_array('client_secret_post', $methods, true));
	}

	// ---- the start of a sign-in ----

	public static function check_connection($s)
	{
		// Check connection: a fresh discovery and the key list, under one slot. Returns array(doc, number of usable signing keys); refuses like discovery() and keys().
		self::check_settings($s);
		$own = false;
		$slot = self::take(null, $own);
		try
		{
			$doc = self::discovery($s, $slot, true);
			$keys = self::keys($s, $doc, $slot);
		}
		finally
		{
			if($own)
			{
				self::release_slot($slot);
			}
		}
		return array($doc, count($keys));
	}
	public static function new_flow()
	{
		// state and nonce in hex, the PKCE verifier in base64url, 32 random bytes each
		return array('state' => bin2hex(random_bytes(32)), 'nonce' => bin2hex(random_bytes(32)), 'verifier' => self::b64u_encode(random_bytes(32)));
	}
	public static function pkce_challenge($verifier)
	{
		return self::b64u_encode(hash('sha256', $verifier, true));
	}
	public static function authorize_url($s, $doc, $state, $nonce, $verifier, $prompt_login = false)
	{
		// $prompt_login is for Connect and for "Try again": the provider is asked for a fresh login (it only SHOULD honor it)
		self::check_settings($s);
		$q = array('response_type' => 'code', 'response_mode' => 'query', 'client_id' => $s['client_id'], 'redirect_uri' => $s['redirect_uri'],
			'scope' => 'openid email profile', 'state' => $state, 'nonce' => $nonce, 'code_challenge' => self::pkce_challenge($verifier), 'code_challenge_method' => 'S256');
		if($prompt_login)
		{
			$q['prompt'] = 'login';
		}
		return $doc['authorization_endpoint'] . (strpos($doc['authorization_endpoint'], '?') === false ? '?' : '&') . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
	}

	// ---- the callback: code, then keys, then the token ----

	protected static function exchange($s, $doc, $code, $verifier)
	{
		if(!is_string($code) || $code === '' || strlen($code) > 4096 || !is_string($verifier) || $verifier === '')
		{
			throw self::refuse(phoromatic_oidc_refusal::CODE_REFUSED, 'The code is missing or too long.');
		}
		$form = array('grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $s['redirect_uri'], 'code_verifier' => $verifier);
		$basic = null;
		if($doc['auth_post'])
		{
			$form['client_id'] = $s['client_id'];
			$form['client_secret'] = $s['client_secret'];
		}
		else
		{
			// RFC 6749 2.3.1: both parts are form-encoded before they are joined, or a secret with symbols fails
			$basic = urlencode($s['client_id']) . ':' . urlencode($s['client_secret']);
		}
		list($status, $body) = self::request($doc['token_endpoint'], $s, http_build_query($form, '', '&', PHP_QUERY_RFC1738), $basic);
		$j = self::json_object($body);
		if($status !== 200)
		{
			$err = ($j !== null && isset($j['error']) && is_string($j['error'])) ? $j['error'] : '';
			if($err === 'invalid_client')
			{
				throw self::refuse(phoromatic_oidc_refusal::CLIENT_REFUSED, 'The provider refused the client ID or secret.');
			}
			if($err === 'invalid_grant')
			{
				throw self::refuse(phoromatic_oidc_refusal::CODE_REFUSED, 'The provider refused the code.');
			}
			throw self::refuse(phoromatic_oidc_refusal::TOKEN_ERROR, 'The token endpoint answered with status ' . $status . '.');
		}
		if($j === null || !isset($j['id_token']) || !is_string($j['id_token']) || $j['id_token'] === '')
		{
			throw self::refuse(phoromatic_oidc_refusal::TOKEN_ERROR, 'The token endpoint sent no ID token.');
		}
		return $j['id_token'];
	}
	public static function keys($s, $doc, $slot = null)
	{
		// The usable signing keys: list of array(kid, pem, bits). RSA, use absent or sig, alg absent or RS256, 2048 bits or more. Two keys
		// with one kid are refused. Never cached: called once per successful code exchange.
		self::check_settings($s);
		$own = false;
		$slot = self::take($slot, $own);
		try
		{
			list($status, $body) = self::request($doc['jwks_uri'], $s);
		}
		finally
		{
			if($own)
			{
				self::release_slot($slot);
			}
		}
		$j = $status === 200 ? self::json_object($body) : null;
		if($j === null || !isset($j['keys']) || !is_array($j['keys']))
		{
			throw self::refuse($status === 200 ? phoromatic_oidc_refusal::BAD_RESPONSE : phoromatic_oidc_refusal::UNREACHABLE, 'The provider\'s key list is not usable (status ' . $status . ').');
		}
		return self::usable_keys($j['keys']);
	}
	public static function usable_keys($list)
	{
		$seen = array();
		$out = array();
		foreach($list as $k)
		{
			if(!is_array($k))
			{
				continue;
			}
			$kid = (isset($k['kid']) && is_string($k['kid'])) ? $k['kid'] : null;
			if($kid !== null)
			{
				if(isset($seen[$kid]))
				{
					throw self::refuse(phoromatic_oidc_refusal::BAD_KEYS, 'The provider\'s key list has two keys with one kid.');
				}
				$seen[$kid] = true;
			}
			if(!isset($k['kty']) || $k['kty'] !== 'RSA' || (isset($k['use']) && $k['use'] !== 'sig') || (isset($k['alg']) && $k['alg'] !== 'RS256'))
			{
				continue;
			}
			$n = isset($k['n']) ? self::b64u_decode($k['n']) : false;
			$e = isset($k['e']) ? self::b64u_decode($k['e']) : false;
			if($n === false || $e === false || strlen($n) > 1024 || strlen($e) > 4)
			{
				continue;
			}
			$pem = self::rsa_pem($n, $e);
			$key = @openssl_pkey_get_public($pem);
			$details = $key === false ? false : openssl_pkey_get_details($key);
			while(openssl_error_string() !== false)
			{
			}
			if($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < self::MIN_KEY_BITS)
			{
				continue;
			}
			$out[] = array('kid' => $kid, 'pem' => $pem, 'bits' => $details['bits']);
		}
		if(count($out) === 0)
		{
			throw self::refuse(phoromatic_oidc_refusal::NO_KEYS, 'The provider has no RS256 signing key of 2048 bits or more.');
		}
		return $out;
	}
	protected static function der($tag, $content)
	{
		$n = strlen($content);
		return chr($tag) . ($n < 128 ? chr($n) : chr(0x80 | strlen(ltrim(pack('N', $n), "\0"))) . ltrim(pack('N', $n), "\0")) . $content;
	}
	protected static function der_uint($bin)
	{
		$bin = ltrim($bin, "\0");
		return self::der(0x02, ($bin === '' || (ord($bin[0]) & 0x80)) ? "\0" . $bin : $bin);
	}
	protected static function rsa_pem($n, $e)
	{
		$rsa = self::der(0x30, self::der_uint($n) . self::der_uint($e));
		$spki = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\0" . $rsa));
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
	}

	public static function complete($s, $doc, $code, $verifier, $nonce, $slot = null)
	{
		// The whole callback: exchange the code and only if that worked fetch the keys, then check the ID token. Returns the claims.
		// A failed exchange makes no key request. Both requests run under one slot.
		self::check_settings($s);
		$own = false;
		$slot = self::take($slot, $own);
		try
		{
			$token = self::exchange($s, $doc, $code, $verifier);
			$keys = self::keys($s, $doc, $slot);
		}
		finally
		{
			if($own)
			{
				self::release_slot($slot);
			}
		}
		return self::verify_id_token($token, $keys, $s, $doc['issuer'], $nonce);
	}

	// ---- the ID token ----

	public static function verify_id_token($jwt, $keys, $s, $issuer, $nonce)
	{
		// The claims of an ID token that passed every check, or a refusal. RS256 only; the client secret is never a key.
		try
		{
			return self::check_token($jwt, $keys, (string)$s['client_id'], (string)$issuer, $nonce);
		}
		catch(phoromatic_oidc_refusal $e)
		{
			throw $e;
		}
		catch(Throwable $e)
		{
			throw self::refuse(phoromatic_oidc_refusal::BAD_TOKEN, 'The ID token could not be checked.');
		}
	}
	protected static function bad($why)
	{
		return self::refuse(phoromatic_oidc_refusal::BAD_TOKEN, 'The ID token was refused: ' . $why . '.');
	}
	protected static function check_token($jwt, $keys, $client_id, $issuer, $nonce)
	{
		if(!is_string($jwt) || $jwt === '' || strlen($jwt) > self::MAX_TOKEN)
		{
			throw self::bad('missing or too big');
		}
		$parts = explode('.', $jwt);
		if(count($parts) !== 3)
		{
			throw self::bad('not three parts');
		}
		$h = self::b64u_decode($parts[0]);
		$p = self::b64u_decode($parts[1]);
		$sig = self::b64u_decode($parts[2]);
		$header = $h === false ? null : self::json_object($h);
		$claims = $p === false ? null : self::json_object($p);
		if($header === null || $claims === null || $sig === false)
		{
			throw self::bad('the parts are not valid');
		}
		if(!isset($header['alg']) || $header['alg'] !== 'RS256')
		{
			throw self::bad('the algorithm is not RS256');
		}
		if(array_key_exists('crit', $header))
		{
			throw self::bad('crit is not supported');
		}
		if(array_key_exists('kid', $header) && !is_string($header['kid']))
		{
			throw self::bad('kid is not a string');
		}
		// jwk, jku, x5u and x5c in the header are ignored: only the provider's key list is used
		if(!is_array($keys))
		{
			throw self::bad('no key list');
		}
		$candidates = array();
		foreach($keys as $k)
		{
			if(isset($header['kid']) ? $k['kid'] === $header['kid'] : true)
			{
				$candidates[] = $k;
			}
		}
		if(count($candidates) !== 1)
		{
			throw self::bad(isset($header['kid']) ? 'no key with that kid' : 'no kid and not exactly one key');
		}
		$ok = openssl_verify($parts[0] . '.' . $parts[1], $sig, $candidates[0]['pem'], OPENSSL_ALGO_SHA256);
		while(openssl_error_string() !== false)
		{
		}
		if($ok !== 1)
		{
			throw self::bad('the signature does not match');
		}
		foreach(array('iss', 'nonce', 'sub') as $k)
		{
			if(!isset($claims[$k]) || !is_string($claims[$k]))
			{
				throw self::bad($k . ' is missing or not a string');
			}
		}
		if($claims['iss'] !== $issuer)
		{
			throw self::bad('wrong issuer');
		}
		if(!is_string($nonce) || $nonce === '' || !hash_equals($nonce, $claims['nonce']))
		{
			throw self::bad('wrong nonce');
		}
		if(strlen($claims['sub']) < 1 || strlen($claims['sub']) > 255)
		{
			throw self::bad('sub has a bad length');
		}
		if(!isset($claims['aud']))
		{
			throw self::bad('aud is missing');
		}
		$aud = $claims['aud'];
		if(is_string($aud))
		{
			$aud = array($aud);
		}
		if(!is_array($aud) || !array_is_list($aud) || count($aud) < 1 || count($aud) > 16)
		{
			throw self::bad('aud is not usable');
		}
		foreach($aud as $a)
		{
			if(!is_string($a))
			{
				throw self::bad('aud is not usable');
			}
		}
		if(!in_array($client_id, $aud, true))
		{
			throw self::bad('wrong audience');
		}
		if(array_key_exists('azp', $claims) && $claims['azp'] !== $client_id)
		{
			throw self::bad('wrong azp');
		}
		if(count($aud) > 1 && !array_key_exists('azp', $claims))
		{
			throw self::bad('several audiences and no azp');
		}
		$now = self::now();
		foreach(array('exp', 'iat') as $k)
		{
			if(!isset($claims[$k]) || !(is_int($claims[$k]) || is_float($claims[$k])))
			{
				throw self::bad($k . ' is missing or not a number');
			}
		}
		if(array_key_exists('nbf', $claims) && !(is_int($claims['nbf']) || is_float($claims['nbf'])))
		{
			throw self::bad('nbf is not a number');
		}
		if($claims['exp'] < $now - self::SKEW)
		{
			throw self::refuse(phoromatic_oidc_refusal::CLOCK, 'The ID token has expired.', (int)($now - $claims['exp']));
		}
		if($claims['iat'] > $now + self::SKEW)
		{
			throw self::refuse(phoromatic_oidc_refusal::CLOCK, 'The ID token was issued in the future.', (int)($claims['iat'] - $now));
		}
		if(isset($claims['nbf']) && $claims['nbf'] > $now + self::SKEW)
		{
			throw self::refuse(phoromatic_oidc_refusal::CLOCK, 'The ID token is not valid yet.', (int)($claims['nbf'] - $now));
		}
		return $claims;
	}

	// ---- the pasted CA certificate, checked when it is saved ----

	public static function check_ca_pem($pem, $now = null)
	{
		// array(pem, certs) where pem is what to store (each certificate parsed and written again by OpenSSL) and certs lists
		// array(subject, not_after, sha256) for the page; or a ca_bad refusal. Certificates only: any private key block is refused, and the
		// refusal never repeats what was pasted. Every certificate must be a CA and not expired.
		$now = $now === null ? self::now() : (int)$now;
		if(!is_string($pem) || trim($pem) === '')
		{
			throw self::refuse(phoromatic_oidc_refusal::CA_BAD, 'Nothing was pasted.');
		}
		if(strlen($pem) > self::MAX_CA_BYTES)
		{
			throw self::refuse(phoromatic_oidc_refusal::CA_BAD, 'The certificate text is longer than 64 KiB.');
		}
		if(stripos($pem, 'PRIVATE KEY') !== false)
		{
			throw self::refuse(phoromatic_oidc_refusal::CA_BAD, 'That text holds a private key. Paste the CA certificate only; nothing was stored.');
		}
		$n = preg_match_all('/-----BEGIN CERTIFICATE-----\r?\n[A-Za-z0-9+\/=\r\n]+?-----END CERTIFICATE-----/', $pem, $m);
		if($n === false || $n < 1 || $n > 8 || trim(str_replace($m[0], '', $pem)) !== '')
		{
			throw self::refuse(phoromatic_oidc_refusal::CA_BAD, 'That is not one to eight PEM certificates (BEGIN CERTIFICATE ... END CERTIFICATE) and nothing else.');
		}
		$out = '';
		$certs = array();
		foreach($m[0] as $block)
		{
			$x = @openssl_x509_read($block);
			$info = $x === false ? false : openssl_x509_parse($x);
			$exported = '';
			if($info === false || !openssl_x509_export($x, $exported))
			{
				while(openssl_error_string() !== false)
				{
				}
				throw self::refuse(phoromatic_oidc_refusal::CA_BAD, 'A certificate in that text could not be read.');
			}
			if(!isset($info['extensions']['basicConstraints']) || strpos($info['extensions']['basicConstraints'], 'CA:TRUE') === false)
			{
				throw self::refuse(phoromatic_oidc_refusal::CA_BAD, 'A certificate in that text is not a CA certificate (a server certificate cannot be used here).');
			}
			if($info['validTo_time_t'] < $now)
			{
				throw self::refuse(phoromatic_oidc_refusal::CA_BAD, 'A CA certificate in that text has expired.');
			}
			$out .= $exported;
			$certs[] = array('subject' => isset($info['name']) ? (string)$info['name'] : '', 'not_after' => gmdate('Y-m-d', $info['validTo_time_t']), 'sha256' => openssl_x509_fingerprint($x, 'sha256'));
		}
		return array('pem' => $out, 'certs' => $certs);
	}
}

?>
