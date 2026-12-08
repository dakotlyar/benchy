<?php

// Unit-level checks of phoromatic_oidc (B6 S2a): the ID token checks, the signing keys, the pasted CA, discovery and its cache, the two provider
// slots, the code exchange, slow and broken providers, what the CA is trusted for, and that no secret reaches a message or a log. Run by sso.sh in a
// throw-away container (php /bench/tests/sso/sso_unit.php; tree at /bench), against two fake providers (fake_provider.py) it started. Every key is
// made here, at run time. Prints "  PASS  ..." / "  FAIL  ..." lines and a RESULT line.

define('PTS_MODE', 'CLIENT');
define('PTS_AUTO_LOAD_OBJECTS', true);
define('PHOROMATIC_SERVER', true);
$args = $argv;
$_SERVER['argv'] = array('x');
include('/bench/pts-core/pts-core.php');
pts_core::init();

$pass = 0;
$fail = 0;
function check($desc, $ok, $detail = '')
{
	global $pass, $fail;
	if($ok)
	{
		$pass++;
		echo '  PASS  ' . $desc . PHP_EOL;
	}
	else
	{
		$fail++;
		echo '  FAIL  ' . $desc . PHP_EOL;
		if($detail !== '')
		{
			echo '        | ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 500) . PHP_EOL;
		}
	}
}
function reason_of($fn)
{
	// the refusal's reason word, or 'ok' when nothing was refused, or the class of any other exception
	try
	{
		$fn();
		return 'ok';
	}
	catch(phoromatic_oidc_refusal $e)
	{
		$GLOBALS['messages'][] = $e->getMessage();
		return $e->reason;
	}
	catch(Throwable $e)
	{
		return 'EXCEPTION ' . get_class($e) . ': ' . $e->getMessage();
	}
}
$messages = array();

// ---- the providers ----
function prov($which)
{
	static $p = array();
	if(!isset($p[$which]))
	{
		$dir = getenv('IDP_' . $which . '_DIR');
		$p[$which] = array('dir' => $dir, 'ctl' => (int)getenv('IDP_' . $which . '_CTL'), 'port' => (int)getenv('IDP_' . $which . '_PORT'),
			'name' => getenv('IDP_' . $which . '_NAME'), 'ca' => file_get_contents($dir . '/ca.pem'), 'leaf' => file_get_contents($dir . '/server.pem'));
		$p[$which]['base'] = 'https://' . $p[$which]['name'] . ':' . $p[$which]['port'];
	}
	return $p[$which];
}
function ctl($which, $path, $data = array())
{
	$p = prov($which);
	$r = file_get_contents('http://127.0.0.1:' . $p['ctl'] . $path, false, stream_context_create(array('http' => array('method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode((object)$data), 'timeout' => 10))));
	return $r;
}
function plog($which)
{
	$p = prov($which);
	$out = array();
	foreach(explode("\n", (string)file_get_contents('http://127.0.0.1:' . $p['ctl'] . '/log')) as $l)
	{
		if($l !== '')
		{
			$out[] = json_decode($l, true);
		}
	}
	return $out;
}
function paths($which)
{
	return array_map(function($r) { return $r['path']; }, plog($which));
}
function reset_provider($which)
{
	ctl($which, '/reset');
	foreach((array)glob(WORK . 'disc-*.json') as $f)
	{
		unlink($f);
	}
}

define('WORK', '/tmp/sso-work/');
@mkdir(WORK, 0700, true);
phoromatic_oidc::set_work_dir(WORK);
phoromatic_oidc::$total_timeout = 3;
phoromatic_oidc::$connect_timeout = 2;

$SECRET = 's3cr3t!&+ %/=Z';
function settings($which = 'B', $extra = array())
{
	global $SECRET;
	$p = prov($which);
	return array_merge(array('issuer' => $p['base'], 'client_id' => 'benchy-client', 'client_secret' => $SECRET, 'redirect_uri' => 'https://bench.example.test:39443/sso.php', 'ca_pem' => $p['ca']), $extra);
}

if(isset($args[1]) && $args[1] === 'child')
{
	// a second or third request that the provider keeps waiting (the slot test): one discovery under its own client ID, then out
	phoromatic_oidc::$total_timeout = 8;
	try
	{
		phoromatic_oidc::discovery(settings('B', array('client_id' => $args[2])));
	}
	catch(Throwable $e)
	{
	}
	exit(0);
}

// ---- keys and tokens, made now ----
function make_key($bits = 2048)
{
	$k = openssl_pkey_new(array('private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
	$d = openssl_pkey_get_details($k);
	return array('key' => $k, 'pub' => $d['key'], 'n' => phoromatic_oidc::b64u_encode($d['rsa']['n']), 'e' => phoromatic_oidc::b64u_encode($d['rsa']['e']));
}
function jwk($k, $kid, $extra = array())
{
	return array_merge(array('kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256', 'n' => $k['n'], 'e' => $k['e']), $extra);
}
function enc($a)
{
	return phoromatic_oidc::b64u_encode(is_string($a) ? $a : json_encode($a));
}
function base_claims($over = array(), $drop = array())
{
	$c = array_merge(array('iss' => ISSUER, 'aud' => 'benchy-client', 'sub' => 'user-1', 'nonce' => NONCE, 'exp' => time() + 300, 'iat' => time() - 5, 'email' => 'dana@example.test', 'email_verified' => true), $over);
	foreach($drop as $d)
	{
		unset($c[$d]);
	}
	return $c;
}
function token($claims, $signer, $header = array(), $alg = 'RS256')
{
	$h = array_merge(array('alg' => $alg, 'typ' => 'JWT', 'kid' => 'k1'), $header);
	foreach($header as $k => $v)
	{
		if($v === null)
		{
			unset($h[$k]);
		}
	}
	$input = enc($h) . '.' . enc($claims);
	if($alg === 'none')
	{
		return $input . '.';
	}
	if($signer === 'hs-secret')
	{
		return $input . '.' . phoromatic_oidc::b64u_encode(hash_hmac('sha256', $input, $GLOBALS['SECRET'], true));
	}
	if(is_string($signer))
	{
		return $input . '.' . phoromatic_oidc::b64u_encode(hash_hmac('sha256', $input, $signer, true));
	}
	openssl_sign($input, $sig, $signer['key'], OPENSSL_ALGO_SHA256);
	return $input . '.' . phoromatic_oidc::b64u_encode($sig);
}
define('ISSUER', 'https://login.example.test/realm');
define('NONCE', bin2hex(random_bytes(16)));
$K1 = make_key();
$K2 = make_key();
$KS = make_key(1024);
$keys = phoromatic_oidc::usable_keys(array(jwk($K1, 'k1')));
$S0 = array('client_id' => 'benchy-client', 'client_secret' => $SECRET);
function verify($tok, $keys_ = null, $nonce = NONCE)
{
	global $keys, $S0;
	return reason_of(function() use ($tok, $keys_, $nonce, $keys, $S0)
	{
		phoromatic_oidc::verify_id_token($tok, $keys_ === null ? $keys : $keys_, $S0, ISSUER, $nonce);
	});
}

echo '-- the PHP this runs on: ' . PHP_VERSION . ', curl ' . curl_version()['version'] . ' with ' . curl_version()['ssl_version'] . ', ' . OPENSSL_VERSION_TEXT . PHP_EOL;
foreach(array('curl', 'openssl', 'json', 'hash') as $ext)
{
	check('the extension ' . $ext . ' is there', extension_loaded($ext));
}
check('CURLOPT_CAINFO_BLOB exists in this PHP', defined('CURLOPT_CAINFO_BLOB') && defined('CURLOPT_PROTOCOLS_STR'));
echo '-- the ID token' . PHP_EOL;
check('a correct token is accepted (so the refusals below are about the one thing changed)', verify(token(base_claims(), $K1)) === 'ok');
check('claims come back as sent', phoromatic_oidc::verify_id_token(token(base_claims(), $K1), $keys, $S0, ISSUER, NONCE)['email'] === 'dana@example.test');
$bad = array(
	'alg none' => token(base_claims(), null, array(), 'none'),
	'alg none, signature left on' => (function() { $t = token(base_claims(), $GLOBALS['K1'], array('alg' => 'none')); return $t; })(),
	'HS256 signed with the client secret' => token(base_claims(), 'hs-secret', array(), 'HS256'),
	'HS256 signed with the public key text' => token(base_claims(), $K1['pub'], array(), 'HS256'),
	'HS256 signed with the modulus' => token(base_claims(), $K1['n'], array(), 'HS256'),
	'RS384' => token(base_claims(), $K1, array(), 'RS384'),
	'alg in lower case' => token(base_claims(), $K1, array(), 'rs256'),
	'alg missing' => token(base_claims(), $K1, array('alg' => null)),
	'signed by another key under the right kid' => token(base_claims(), $K2),
	'payload changed after signing' => (function() { $t = explode('.', token(base_claims(), $GLOBALS['K1'])); $t[1] = enc(base_claims(array('sub' => 'admin'))); return implode('.', $t); })(),
	'unknown kid' => token(base_claims(), $K1, array('kid' => 'nope')),
	'kid is not a string' => token(base_claims(), $K1, array('kid' => 7)),
	'crit header' => token(base_claims(), $K1, array('crit' => array('exp'))),
	'a key embedded in the header, token signed with it' => token(base_claims(), $K2, array('jwk' => jwk($K2, 'k1'))),
	'jku and x5c in the header, signed by another key' => token(base_claims(), $K2, array('jku' => 'https://evil.example.test/k', 'x5c' => array('AAAA'))),
	'two parts' => 'aaa.bbb',
	'four parts' => token(base_claims(), $K1) . '.x',
	'padding in a part' => token(base_claims(), $K1) . '=',
	'a part not in the url-safe alphabet' => str_replace('.', '+.', token(base_claims(), $K1)),
	'empty' => '',
	'over 64 KiB' => token(base_claims(array('pad' => str_repeat('a', 70000))), $K1),
	'payload is a JSON list' => (function() { $h = enc(array('alg' => 'RS256', 'kid' => 'k1')); $p = enc('[1]'); openssl_sign("$h.$p", $s, $GLOBALS['K1']['key'], OPENSSL_ALGO_SHA256); return "$h.$p." . phoromatic_oidc::b64u_encode($s); })(),
	'iss wrong' => token(base_claims(array('iss' => ISSUER . '/')), $K1),
	'iss missing' => token(base_claims(array(), array('iss')), $K1),
	'iss a number' => token(base_claims(array('iss' => 5)), $K1),
	'iss an array' => token(base_claims(array('iss' => array(ISSUER))), $K1),
	'aud wrong' => token(base_claims(array('aud' => 'someone-else')), $K1),
	'aud missing' => token(base_claims(array(), array('aud')), $K1),
	'aud a number' => token(base_claims(array('aud' => 5)), $K1),
	'aud a list without us' => token(base_claims(array('aud' => array('a', 'b'))), $K1),
	'aud an object holding us' => token(base_claims(array('aud' => array('x' => 'benchy-client'))), $K1),
	'two audiences and no azp' => token(base_claims(array('aud' => array('benchy-client', 'other'))), $K1),
	'azp wrong' => token(base_claims(array('azp' => 'other')), $K1),
	'azp a number' => token(base_claims(array('azp' => 5)), $K1),
	'azp null' => token(base_claims(array('azp' => null)), $K1),
	'nonce wrong' => token(base_claims(array('nonce' => 'abc')), $K1),
	'nonce missing' => token(base_claims(array(), array('nonce')), $K1),
	'nonce a number' => token(base_claims(array('nonce' => 12)), $K1),
	'nonce an array' => token(base_claims(array('nonce' => array(NONCE))), $K1),
	'sub missing' => token(base_claims(array(), array('sub')), $K1),
	'sub a number' => token(base_claims(array('sub' => 12)), $K1),
	'sub empty' => token(base_claims(array('sub' => '')), $K1),
	'sub 256 bytes' => token(base_claims(array('sub' => str_repeat('a', 256))), $K1),
	'exp missing' => token(base_claims(array(), array('exp')), $K1),
	'exp a string' => token(base_claims(array('exp' => (string)(time() + 300))), $K1),
	'exp true' => token(base_claims(array('exp' => true)), $K1),
	'iat missing' => token(base_claims(array(), array('iat')), $K1),
	'iat a string' => token(base_claims(array('iat' => (string)(time() - 5))), $K1),
	'nbf a string' => token(base_claims(array('nbf' => '1')), $K1),
	'expired 121 seconds ago' => token(base_claims(array('exp' => time() - 121)), $K1),
	'issued 121 seconds ahead' => token(base_claims(array('iat' => time() + 121)), $K1),
	'not valid for 121 seconds' => token(base_claims(array('nbf' => time() + 121)), $K1),
);
foreach($bad as $name => $tok)
{
	$r = verify($tok);
	check('refused: ' . $name, in_array($r, array('bad_token', 'clock'), true), $r);
}
function clock_seconds($tok)
{
	global $keys, $S0;
	try
	{
		phoromatic_oidc::verify_id_token($tok, $keys, $S0, ISSUER, NONCE);
	}
	catch(phoromatic_oidc_refusal $e)
	{
		return $e->reason === 'clock' ? $e->seconds : -1;
	}
	return -1;
}
foreach(array('expired 121 seconds ago', 'issued 121 seconds ahead', 'not valid for 121 seconds') as $name)
{
	$sec = clock_seconds($bad[$name]);
	check('the reason is the clock, and the seconds are reported: ' . $name, $sec >= 121 && $sec <= 124, $sec);
}
check('the nonce the caller expects must match', verify(token(base_claims(), $K1), null, 'another') === 'bad_token');
check('an empty expected nonce is refused', verify(token(base_claims(array('nonce' => '')), $K1), null, '') === 'bad_token');
check('expired 119 seconds ago is inside the skew', verify(token(base_claims(array('exp' => time() - 119)), $K1)) === 'ok');
check('a sub of 255 bytes is fine', verify(token(base_claims(array('sub' => str_repeat('a', 255))), $K1)) === 'ok');
check('two audiences with the right azp are fine', verify(token(base_claims(array('aud' => array('other', 'benchy-client'), 'azp' => 'benchy-client')), $K1)) === 'ok');
check('a token with no kid works when there is exactly one key', verify(token(base_claims(), $K1, array('kid' => null))) === 'ok');
$two = phoromatic_oidc::usable_keys(array(jwk($K1, 'k1'), jwk($K2, 'k2')));
check('a token with no kid is refused when there are two keys', verify(token(base_claims(), $K1, array('kid' => null)), $two) === 'bad_token');
check('with two keys the kid picks', verify(token(base_claims(), $K2, array('kid' => 'k2')), $two) === 'ok' && verify(token(base_claims(), $K2, array('kid' => 'k1')), $two) === 'bad_token');
check('an unexpected exception inside the check is a refusal, not a crash', verify(token(base_claims(), $K1), 'not-a-list') === 'bad_token');

echo '-- the signing keys' . PHP_EOL;
check('two keys with one kid are refused', reason_of(function() use ($K1, $K2) { phoromatic_oidc::usable_keys(array(jwk($K1, 'same'), jwk($K2, 'same'))); }) === 'bad_keys');
check('the same kid on an unusable key still counts as a duplicate', reason_of(function() use ($K1, $K2) { phoromatic_oidc::usable_keys(array(jwk($K1, 'same'), jwk($K2, 'same', array('use' => 'enc')))); }) === 'bad_keys');
check('only a 1024-bit key: no usable key', reason_of(function() use ($KS) { phoromatic_oidc::usable_keys(array(jwk($KS, 'small'))); }) === 'no_keys');
$mixed = phoromatic_oidc::usable_keys(array(jwk($KS, 'small'), jwk($K1, 'k1')));
check('a 1024-bit key beside a good one is dropped', count($mixed) === 1 && $mixed[0]['kid'] === 'k1' && $mixed[0]['bits'] === 2048);
check('a token signed by the 1024-bit key is refused', verify(token(base_claims(), $KS, array('kid' => 'small')), $mixed) === 'bad_token');
foreach(array('use enc' => array('use' => 'enc'), 'alg RS512' => array('alg' => 'RS512'), 'kty EC' => array('kty' => 'EC'), 'n missing' => array('n' => null), 'e padded' => array('e' => 'AQAB='), 'n not base64url' => array('n' => '@@@')) as $name => $x)
{
	$j = jwk($K1, 'kx', $x);
	foreach($x as $k => $v)
	{
		if($v === null)
		{
			unset($j[$k]);
		}
	}
	check('a key is skipped: ' . $name, reason_of(function() use ($j) { phoromatic_oidc::usable_keys(array($j)); }) === 'no_keys');
}
check('a key without use or alg is usable', count(phoromatic_oidc::usable_keys(array(jwk($K1, 'k1', array('use' => null, 'alg' => null))))) === 1);
check('a list with no RSA key at all', reason_of(function() { phoromatic_oidc::usable_keys(array(array('kty' => 'EC', 'kid' => 'a'), 'junk', 5)); }) === 'no_keys');

echo '-- the pasted CA certificate, on save' . PHP_EOL;
$caB = prov('B')['ca'];
$r = phoromatic_oidc::check_ca_pem($caB);
check('a CA certificate is accepted, with subject, expiry and fingerprint', count($r['certs']) === 1 && preg_match('/\A[0-9a-f]{64}\z/', $r['certs'][0]['sha256']) === 1 && preg_match('/\A\d{4}-\d\d-\d\d\z/', $r['certs'][0]['not_after']) === 1 && strpos($r['certs'][0]['subject'], 'Benchy test CA') !== false, $r);
check('a bundle of two CAs is accepted', count(phoromatic_oidc::check_ca_pem($caB . "\n" . prov('A')['ca'])['certs']) === 2);
check('the stored text is the parsed certificate again, no extra text', phoromatic_oidc::check_ca_pem("  \n" . $caB . "\n\n")['pem'] === phoromatic_oidc::check_ca_pem($caB)['pem']);
$privkey = file_get_contents(prov('B')['dir'] . '/server.key');
$e = null;
try { phoromatic_oidc::check_ca_pem($caB . "\n" . $privkey); } catch(phoromatic_oidc_refusal $e) {}
check('a private key beside the certificate is refused, and the message does not repeat it', $e !== null && $e->reason === 'ca_bad' && strpos($e->getMessage(), 'BEGIN') === false && strpos($e->getMessage(), substr($privkey, 40, 30)) === false);
check('a private key alone is refused', reason_of(function() use ($privkey) { phoromatic_oidc::check_ca_pem($privkey); }) === 'ca_bad');
check('a server certificate that is not a CA is refused', reason_of(function() { phoromatic_oidc::check_ca_pem(prov('B')['leaf']); }) === 'ca_bad');
check('an expired CA is refused', reason_of(function() use ($caB) { phoromatic_oidc::check_ca_pem($caB, time() + 86400 * 400); }) === 'ca_bad');
check('a CA that is still valid is accepted at that time', reason_of(function() use ($caB) { phoromatic_oidc::check_ca_pem($caB, time() + 3600); }) === 'ok');
check('over 64 KiB is refused', reason_of(function() use ($caB) { phoromatic_oidc::check_ca_pem($caB . str_repeat("\n", 70000)); }) === 'ca_bad');
check('text around the certificate is refused', reason_of(function() use ($caB) { phoromatic_oidc::check_ca_pem("my ca\n" . $caB); }) === 'ca_bad');
check('a damaged certificate is refused', reason_of(function() { phoromatic_oidc::check_ca_pem("-----BEGIN CERTIFICATE-----\nAAAAAAAAAAAA\n-----END CERTIFICATE-----\n"); }) === 'ca_bad');
check('empty, spaces and words are refused', reason_of(function() { phoromatic_oidc::check_ca_pem(''); }) === 'ca_bad' && reason_of(function() { phoromatic_oidc::check_ca_pem("  \n"); }) === 'ca_bad' && reason_of(function() { phoromatic_oidc::check_ca_pem('hello'); }) === 'ca_bad');
check('nine certificates are refused', reason_of(function() use ($caB) { phoromatic_oidc::check_ca_pem(str_repeat($caB, 9)); }) === 'ca_bad');

echo '-- the settings and the addresses' . PHP_EOL;
$bu = array('http://x.example.test/' => false, 'https://user:pw@x.example.test/' => false, 'https://x.example.test/a#f' => false, "https://x.example.test/a b" => false, 'https:///x' => false, 'ftp://x.example.test/' => false, '' => false,
	'https://x.example.test:8443/a?b=c' => true, 'https://198.51.100.5/' => true);
foreach($bu as $u => $want)
{
	check('good_url(' . json_encode($u) . ') is ' . json_encode($want), phoromatic_oidc::good_url($u) === $want);
}
check('good_url refuses a 3000 character address', !phoromatic_oidc::good_url('https://x.example.test/' . str_repeat('a', 3000)));
check('settings: a missing client ID is refused', reason_of(function() { $s = settings(); $s['client_id'] = ''; phoromatic_oidc::discovery($s); }) === 'settings');
check('settings: an http issuer is refused', reason_of(function() { phoromatic_oidc::discovery(settings('B', array('issuer' => 'http://x.example.test'))); }) === 'settings');
check('the fingerprint changes with the issuer, client, address and CA, not with the secret', (function() {
	$a = phoromatic_oidc::fingerprint(settings());
	return $a !== phoromatic_oidc::fingerprint(settings('B', array('client_id' => 'x'))) && $a !== phoromatic_oidc::fingerprint(settings('B', array('issuer' => 'https://other.example.test')))
		&& $a !== phoromatic_oidc::fingerprint(settings('B', array('redirect_uri' => 'https://other.example.test/sso.php'))) && $a !== phoromatic_oidc::fingerprint(settings('B', array('ca_pem' => ''))) && $a === phoromatic_oidc::fingerprint(settings('B', array('client_secret' => 'new')));
})());

echo '-- the authorize address' . PHP_EOL;
$flow = phoromatic_oidc::new_flow();
check('state, nonce and verifier are random and the right shape', preg_match('/\A[0-9a-f]{64}\z/', $flow['state']) === 1 && preg_match('/\A[0-9a-f]{64}\z/', $flow['nonce']) === 1 && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $flow['verifier']) === 1 && $flow !== phoromatic_oidc::new_flow());
check('the PKCE challenge is the unpadded SHA-256 of the verifier (RFC 7636 appendix B)', phoromatic_oidc::pkce_challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk') === 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
$doc = array('issuer' => 'https://p.example.test', 'authorization_endpoint' => 'https://p.example.test/auth', 'token_endpoint' => 'https://p.example.test/t', 'jwks_uri' => 'https://p.example.test/k', 'auth_post' => false);
$u = phoromatic_oidc::authorize_url(settings(), $doc, $flow['state'], $flow['nonce'], $flow['verifier']);
parse_str(parse_url($u, PHP_URL_QUERY), $q);
check('the authorize address carries code flow, scope, state, nonce, S256 and no prompt', strpos($u, 'https://p.example.test/auth?') === 0 && $q['response_type'] === 'code' && $q['scope'] === 'openid email profile' && $q['state'] === $flow['state'] && $q['nonce'] === $flow['nonce']
	&& $q['code_challenge'] === phoromatic_oidc::pkce_challenge($flow['verifier']) && $q['code_challenge_method'] === 'S256' && $q['client_id'] === 'benchy-client' && $q['redirect_uri'] === 'https://bench.example.test:39443/sso.php' && !isset($q['prompt']) && $q['response_mode'] === 'query', $q);
check('it never carries the secret or the verifier', strpos($u, $SECRET) === false && strpos(urldecode($u), $SECRET) === false && strpos($u, $flow['verifier']) === false);
$u2 = phoromatic_oidc::authorize_url(settings(), $doc, 's', 'n', 'v', true);
parse_str(parse_url($u2, PHP_URL_QUERY), $q2);
check('Connect and Try again ask for prompt=login', $q2['prompt'] === 'login');
$doc2 = $doc;
$doc2['authorization_endpoint'] = 'https://p.example.test/auth?tenant=1';
check('an endpoint that already has a query gets the rest with &', strpos(phoromatic_oidc::authorize_url(settings(), $doc2, 's', 'n', 'v'), 'https://p.example.test/auth?tenant=1&response_type=code') === 0);

echo '-- discovery' . PHP_EOL;
reset_provider('B');
$B = prov('B');
$S = settings();
$d = phoromatic_oidc::discovery($S);
check('discovery returns the endpoints of the provider', $d['issuer'] === $B['base'] && $d['token_endpoint'] === $B['base'] . '/token' && $d['jwks_uri'] === $B['base'] . '/jwks' && $d['auth_post'] === true, $d);
phoromatic_oidc::discovery($S);
phoromatic_oidc::discovery($S);
check('three calls made one request (cached for 10 minutes)', count(plog('B')) === 1, paths('B'));
phoromatic_oidc::discovery(settings('B', array('client_id' => 'other-client')));
check('other settings (a fingerprint that differs) ask again', count(plog('B')) === 2);
$files = glob(WORK . 'disc-*.json');
check('only the current settings keep a cache file, and it is private (0600) and holds no secret or CA', count($files) === 1 && (fileperms($files[0]) & 0777) === 0600 && strpos(file_get_contents($files[0]), $SECRET) === false && strpos(file_get_contents($files[0]), 'BEGIN CERTIFICATE') === false, $files);
check('the work folder is private (0700)', (fileperms(rtrim(WORK, '/')) & 0777) === 0700);
$t = time();
phoromatic_oidc::$now = $t + 599;
phoromatic_oidc::discovery(settings('B', array('client_id' => 'other-client')));
$n1 = count(plog('B'));
phoromatic_oidc::$now = $t + 601;
phoromatic_oidc::discovery(settings('B', array('client_id' => 'other-client')));
check('the cache holds for 599 seconds and ends by 601', $n1 === 2 && count(plog('B')) === 3, array($n1, count(plog('B'))));
phoromatic_oidc::$now = null;
reset_provider('B');
ctl('B', '/set', array('/.well-known/openid-configuration' => array('status' => 500, 'body' => 'SECRET-PROVIDER-TEXT')));
$r1 = reason_of(function() use ($S) { phoromatic_oidc::discovery($S); });
$r2 = reason_of(function() use ($S) { phoromatic_oidc::discovery($S); });
check('a failing provider is asked once, then the failure is remembered for 30 seconds', $r1 === 'unreachable' && $r2 === 'unreachable' && count(plog('B')) === 1, array($r1, $r2, count(plog('B'))));
phoromatic_oidc::$now = time() + 31;
reason_of(function() use ($S) { phoromatic_oidc::discovery($S); });
check('after 30 seconds it asks again', count(plog('B')) === 2);
phoromatic_oidc::$now = null;
check('the provider\'s own text is in no message', strpos(implode("\n", $messages), 'SECRET-PROVIDER-TEXT') === false);
reset_provider('B');
ctl('B', '/set', array('/.well-known/openid-configuration' => array('status' => 500)));
reason_of(function() use ($S) { phoromatic_oidc::discovery($S); });
ctl('B', '/reset');
check('the failure cache is tied to the settings: other settings ask at once and succeed', reason_of(function() { phoromatic_oidc::discovery(settings('B', array('client_id' => 'fresh'))); }) === 'ok');
$disc = function($over) { reset_provider('B'); $b = prov('B')['base']; $good = array('issuer' => $b, 'authorization_endpoint' => $b . '/authorize', 'token_endpoint' => $b . '/token', 'jwks_uri' => $b . '/jwks'); ctl('B', '/set', array('/.well-known/openid-configuration' => array('json' => array_merge($good, $over)))); return reason_of(function() { phoromatic_oidc::discovery(settings()); }); };
$B_ = $B['base'];
check('a discovery document in the right shape is accepted', $disc(array()) === 'ok');
check('refused: issuer that differs', $disc(array('issuer' => 'https://other.example.test')) === 'issuer_mismatch');
check('refused: issuer missing', $disc(array('issuer' => null)) === 'issuer_mismatch');
check('accepted: the issuer differs only by a trailing slash', $disc(array('issuer' => $B_ . '/')) === 'ok');
check('refused: an http token endpoint', $disc(array('token_endpoint' => 'http://idp-b.test/token')) === 'not_oidc');
check('refused: a token endpoint with user information', $disc(array('token_endpoint' => 'https://u:p@idp-b.test/token')) === 'not_oidc');
check('refused: a jwks address with a fragment', $disc(array('jwks_uri' => $B_ . '/jwks#x')) === 'not_oidc');
check('refused: an authorization endpoint that is not a string', $disc(array('authorization_endpoint' => array($B_))) === 'not_oidc');
check('refused: a missing jwks_uri', $disc(array('jwks_uri' => null)) === 'not_oidc');
check('refused: only HS256 advertised', $disc(array('id_token_signing_alg_values_supported' => array('HS256'))) === 'no_rs256');
check('refused: PKCE advertised without S256', $disc(array('code_challenge_methods_supported' => array('plain'))) === 'no_pkce');
check('refused: no code flow', $disc(array('response_types_supported' => array('token'))) === 'not_oidc');
reset_provider('B');
ctl('B', '/set', array('/.well-known/openid-configuration' => array('body' => 'not json')));
check('refused: not JSON', reason_of(function() { phoromatic_oidc::discovery(settings()); }) === 'not_oidc');
reset_provider('B');
ctl('B', '/set', array('/.well-known/openid-configuration' => array('size' => 300000, 'headers' => array('Content-Type' => 'application/json'))));
check('refused: 300 KiB, counted while reading', reason_of(function() { phoromatic_oidc::discovery(settings()); }) === 'bad_response');
reset_provider('B');
ctl('B', '/set', array('/.well-known/openid-configuration' => array('status' => 302, 'headers' => array('Location' => '/jwks'))));
check('refused: a redirect is not followed', reason_of(function() { phoromatic_oidc::discovery(settings()); }) === 'unreachable' && paths('B') === array('/.well-known/openid-configuration'));
reset_provider('B');

echo '-- TLS and the pasted CA' . PHP_EOL;
check('with the CA pasted, the provider is trusted', reason_of(function() { phoromatic_oidc::discovery(settings()); }) === 'ok');
reset_provider('B');
check('without the CA the same provider is refused (tls)', reason_of(function() { phoromatic_oidc::discovery(settings('B', array('ca_pem' => ''))); }) === 'tls');
reset_provider('B');
check('the wrong CA (the other provider\'s) does not do', reason_of(function() { phoromatic_oidc::discovery(settings('B', array('ca_pem' => prov('A')['ca']))); }) === 'tls');
reset_provider('B');
check('a wrong host name fails even with the CA: the address by number', reason_of(function() use ($B) { phoromatic_oidc::discovery(settings('B', array('issuer' => 'https://127.0.0.1:' . $B['port']))); }) === 'tls');
reset_provider('A');
check('the system CAs stay trusted with a pasted CA (it adds, it does not replace): provider A, whose CA is in the system store, with provider B\'s CA pasted', reason_of(function() { phoromatic_oidc::discovery(settings('A', array('ca_pem' => prov('B')['ca']))); }) === 'ok');
reset_provider('A');
check('and with no CA pasted', reason_of(function() { phoromatic_oidc::discovery(settings('A', array('ca_pem' => ''))); }) === 'ok');
reset_provider('A');
reset_provider('B');
echo '-- what the CA is not trusted for' . PHP_EOL;
phoromatic_oidc::discovery(settings());
$c = curl_init($B['base'] . '/jwks');
curl_setopt_array($c, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3));
curl_exec($c);
check('a later plain PHP curl request to the provider still refuses its CA', curl_errno($c) === 60, curl_errno($c));
unset($c);
exec('curl -sS -m 5 ' . escapeshellarg($B['base'] . '/jwks') . ' 2>&1', $out, $rc);
check('the curl program (as Check GitHub runs it) still refuses it: exit 60', $rc === 60, $rc);
$e = 'ok';
try
{
	phoromatic_server_update::curl($B['base'] . '/jwks', 1000);
}
catch(phoromatic_catalog_refusal $x)
{
	$e = $x->reason;
}
check('Check GitHub\'s fetcher (phoromatic_server_update::curl) still refuses it', $e === 'unreachable', $e);
check('a PHP https stream still refuses it', @file_get_contents($B['base'] . '/jwks', false, stream_context_create(array('ssl' => array('verify_peer' => true), 'http' => array('timeout' => 3)))) === false);
check('curl.cainfo and openssl.cafile are unchanged and no CA environment was set', ini_get('curl.cainfo') === '' && ini_get('openssl.cafile') === '' && getenv('CURL_CA_BUNDLE') === false && getenv('SSL_CERT_FILE') === false);
$leak = false;
foreach((array)glob(WORK . '*') as $f)
{
	if(is_file($f) && strpos((string)file_get_contents($f), 'BEGIN CERTIFICATE') !== false)
	{
		$leak = true;
	}
}
check('no file in the work folder holds the CA', !$leak);
reset_provider('B');

echo '-- the two provider slots' . PHP_EOL;
$s1 = phoromatic_oidc::acquire_slot();
$s2 = phoromatic_oidc::acquire_slot();
$t0 = microtime(true);
$s3 = phoromatic_oidc::acquire_slot();
check('two slots, the third is refused at once (null, no wait)', $s1 !== null && $s2 !== null && $s3 === null && microtime(true) - $t0 < 0.5);
phoromatic_oidc::release_slot($s1);
$s3 = phoromatic_oidc::acquire_slot();
check('a released slot can be taken again', $s3 !== null);
phoromatic_oidc::release_slot($s2);
phoromatic_oidc::release_slot($s3);
check('the lock files are private', (fileperms(WORK . 'slot-0.lock') & 0777) === 0600 && (fileperms(WORK . 'slot-1.lock') & 0777) === 0600);
// a provider that hangs: two requests hold both slots, the third is told "busy" within a fraction of a second
reset_provider('B');
ctl('B', '/set', array('/.well-known/openid-configuration' => array('delay' => 6)));
$kids = array();
foreach(array('hang-1', 'hang-2') as $cid)
{
	$kids[] = proc_open(array(PHP_BINARY, __FILE__, 'child', $cid), array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pp);
}
for($i = 0; $i < 50 && count(plog('B')) < 2; $i++)
{
	usleep(100000);
}
$t0 = microtime(true);
$r = reason_of(function() { phoromatic_oidc::discovery(settings('B', array('client_id' => 'third'))); });
$took = microtime(true) - $t0;
check('with the provider hanging and both slots held, a third request gets busy at once', $r === 'busy' && $took < 0.5 && count(plog('B')) === 2, array($r, $took, count(plog('B'))));
$t0 = microtime(true);
$r = reason_of(function() { phoromatic_oidc::complete(settings('B', array('client_id' => 'third')), array('issuer' => 'https://x.example.test', 'authorization_endpoint' => 'https://x.example.test/a', 'token_endpoint' => 'https://x.example.test/t', 'jwks_uri' => 'https://x.example.test/k', 'auth_post' => false), 'code', 'verifier', 'nonce'); });
check('the callback work is refused as busy at once too, with no request made', $r === 'busy' && microtime(true) - $t0 < 0.5 && count(plog('B')) === 2, $r);
foreach($kids as $k)
{
	proc_close($k);
}
reset_provider('B');
check('when they finish the next request goes through', reason_of(function() { phoromatic_oidc::discovery(settings('B', array('client_id' => 'third'))); }) === 'ok');

echo '-- the code exchange, the keys and the token, end to end' . PHP_EOL;
$S = settings();
$Bs = prov('B');
define('ISSUER_B', $Bs['base']);
$complete = function($claims_over = array(), $signer = null, $jwks = null, $hdr = array(), $drop = array()) use (&$S, $K1, $Bs)
{
	reset_provider('B');
	$claims = array_merge(array('iss' => $Bs['base'], 'aud' => 'benchy-client', 'sub' => 'user-9', 'nonce' => 'the-nonce', 'exp' => time() + 300, 'iat' => time() - 5, 'email' => 'dana@example.test', 'email_verified' => true), $claims_over);
	foreach($drop as $d)
	{
		unset($claims[$d]);
	}
	$tok = token($claims, $signer === null ? $K1 : $signer, $hdr);
	ctl('B', '/set', array('/token' => array('json' => array('id_token' => $tok, 'access_token' => 'at', 'token_type' => 'Bearer')), '/jwks' => array('json' => array('keys' => $jwks === null ? array(jwk($K1, 'k1')) : $jwks))));
	return $tok;
};
$tok = $complete();
$doc = phoromatic_oidc::discovery($S);
$got = null;
$r = reason_of(function() use ($S, $doc, &$got) { $got = phoromatic_oidc::complete($S, $doc, 'the-code', 'the-verifier', 'the-nonce'); });
check('a correct sign-in returns the claims', $r === 'ok' && $got['sub'] === 'user-9' && $got['email'] === 'dana@example.test' && $got['email_verified'] === true, $r);
$log = plog('B');
$tokreq = null;
foreach($log as $l)
{
	if($l['path'] === '/token')
	{
		$tokreq = $l;
	}
}
parse_str((string)$tokreq['body'], $form);
check('the token request carries the code, verifier and redirect address, and the secret in the body when the provider lists client_secret_post', $form['grant_type'] === 'authorization_code' && $form['code'] === 'the-code' && $form['code_verifier'] === 'the-verifier' && $form['redirect_uri'] === 'https://bench.example.test:39443/sso.php' && $form['client_id'] === 'benchy-client' && $form['client_secret'] === $SECRET && $tokreq['auth'] === null, $form);
check('exchange first, keys second: one of each, in that order', array_values(array_filter(paths('B'), function($p) { return $p !== '/.well-known/openid-configuration'; })) === array('/token', '/jwks'), paths('B'));
// basic
$complete();
ctl('B', '/set', array('/.well-known/openid-configuration' => array('json' => array('issuer' => $Bs['base'], 'authorization_endpoint' => $Bs['base'] . '/authorize', 'token_endpoint' => $Bs['base'] . '/token', 'jwks_uri' => $Bs['base'] . '/jwks', 'token_endpoint_auth_methods_supported' => array('client_secret_basic')))));
foreach((array)glob(WORK . 'disc-*.json') as $f) { unlink($f); }
$doc = phoromatic_oidc::discovery($S);
$r = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c2', 'v2', 'the-nonce'); });
$tokreq = null;
foreach(plog('B') as $l)
{
	if($l['path'] === '/token')
	{
		$tokreq = $l;
	}
}
check('with only client_secret_basic the secret goes in HTTP Basic, form-encoded first (a secret with symbols works)', $r === 'ok' && $tokreq['auth'] === 'Basic ' . base64_encode('benchy-client:' . urlencode($SECRET)) && strpos($tokreq['body'], 'client_secret') === false && strpos($tokreq['body'], 'client_id') === false, $tokreq);
check('the secret is not in the body in that case, and the Basic header does not hold it raw', strpos((string)$tokreq['body'], urlencode($SECRET)) === false);
// refused exchanges make no key request
foreach(array('invalid_grant' => array(400, 'code_refused'), 'invalid_client' => array(401, 'client_refused'), 'server_error' => array(500, 'token_error'), 'access_denied' => array(400, 'token_error')) as $err => $x)
{
	reset_provider('B');
	ctl('B', '/set', array('/token' => array('status' => $x[0], 'json' => array('error' => $err, 'error_description' => 'SECRET-PROVIDER-TEXT')), '/jwks' => array('json' => array('keys' => array(jwk($K1, 'k1'))))));
	$doc = phoromatic_oidc::discovery($S);
	$r = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'n'); });
	check('the token endpoint says ' . $err . ': ' . $x[1] . ', and no key request is made', $r === $x[1] && !in_array('/jwks', paths('B'), true), array($r, paths('B')));
}
foreach(array('not json' => array('status' => 200, 'body' => 'nope'), 'json without id_token' => array('status' => 200, 'json' => array('access_token' => 'x')), 'id_token not a string' => array('status' => 200, 'json' => array('id_token' => 5)), 'a redirect' => array('status' => 302, 'headers' => array('Location' => '/jwks')), '300 KiB' => array('status' => 200, 'size' => 300000)) as $name => $o)
{
	reset_provider('B');
	ctl('B', '/set', array('/token' => $o));
	$doc = phoromatic_oidc::discovery($S);
	$r = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'n'); });
	check('a broken token endpoint (' . $name . ') is refused with no key request', in_array($r, array('token_error', 'bad_response'), true) && !in_array('/jwks', paths('B'), true), array($r, paths('B')));
}
// a token that is wrong after a good exchange: keys were fetched, nobody signed in
$complete(array('nonce' => 'other'));
$doc = phoromatic_oidc::discovery($S);
check('a good exchange with a wrong nonce is refused (after one key request)', reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); }) === 'bad_token' && count(array_keys(paths('B'), '/jwks')) === 1);
// rotation
$complete(array(), $K1, array(jwk($K1, 'k1')));
$doc = phoromatic_oidc::discovery($S);
$ok1 = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); });
$tk2 = token(base_claims_b($Bs), $K2, array('kid' => 'k2'));
function base_claims_b($Bs) { return array('iss' => $Bs['base'], 'aud' => 'benchy-client', 'sub' => 'user-9', 'nonce' => 'the-nonce', 'exp' => time() + 300, 'iat' => time() - 5); }
ctl('B', '/set', array('/token' => array('json' => array('id_token' => $tk2)), '/jwks' => array('json' => array('keys' => array(jwk($K1, 'k1'), jwk($K2, 'k2'))))));
$ok2 = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); });
ctl('B', '/set', array('/jwks' => array('json' => array('keys' => array(jwk($K2, 'k2'))))));
$tk1 = token(base_claims_b($Bs), $K1, array('kid' => 'k1'));
ctl('B', '/set', array('/token' => array('json' => array('id_token' => $tk1))));
$old = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); });
ctl('B', '/set', array('/token' => array('json' => array('id_token' => $tk2))));
$new = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); });
check('key rotation: the old key signs, the new key appears, the old key leaves: each sign-in follows the list as it is now', $ok1 === 'ok' && $ok2 === 'ok' && $old === 'bad_token' && $new === 'ok', array($ok1, $ok2, $old, $new));
check('the key list was fetched at every sign-in (4 successful exchanges, 4 key requests)', count(array_keys(paths('B'), '/jwks')) === 4, count(array_keys(paths('B'), '/jwks')));
// keys broken
foreach(array('a duplicate kid' => array('json' => array('keys' => array(jwk($K1, 'k1'), jwk($K2, 'k1')))), 'only an EC key' => array('json' => array('keys' => array(array('kty' => 'EC', 'kid' => 'e')))), 'not JSON' => array('body' => 'nope'), 'a redirect' => array('status' => 302, 'headers' => array('Location' => '/token')), '300 KiB' => array('size' => 300000), 'an error status' => array('status' => 503)) as $name => $o)
{
	$complete();
	ctl('B', '/set', array('/jwks' => $o));
	$doc = phoromatic_oidc::discovery($S);
	$r = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); });
	check('a broken key list (' . $name . ') signs nobody in', in_array($r, array('bad_keys', 'no_keys', 'bad_response', 'unreachable'), true), $r);
}
// a token signed by the wrong key at the provider
$complete(array(), $K2);
$doc = phoromatic_oidc::discovery($S);
check('a token signed by a key not on the provider\'s list is refused', reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); }) === 'bad_token');
// HS256 from the provider (Authentik without a signing key)
$complete(array(), 'hs-secret', null, array(), array());
reset_provider('B');
$hs = token(base_claims_b($Bs), 'hs-secret', array(), 'HS256');
ctl('B', '/set', array('/token' => array('json' => array('id_token' => $hs)), '/jwks' => array('json' => array('keys' => array(jwk($K1, 'k1'))))));
$doc = phoromatic_oidc::discovery($S);
check('an HS256 token from the provider is refused', reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); }) === 'bad_token');

echo '-- slow and broken providers' . PHP_EOL;
phoromatic_oidc::$total_timeout = 2;
$complete();
$doc = phoromatic_oidc::discovery($S);
ctl('B', '/set', array('/token' => array('delay' => 6, 'json' => array('id_token' => 'x'))));
$t0 = microtime(true);
$r = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'n'); });
$took = microtime(true) - $t0;
check('a token endpoint that hangs is given up on at the total timeout (2 s here)', $r === 'unreachable' && $took > 1.5 && $took < 3.5, array($r, $took));
$complete();
ctl('B', '/set', array('/jwks' => array('delay' => 6, 'json' => array('keys' => array(jwk($K1, 'k1'))))));
$t0 = microtime(true);
$r = reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'c', 'v', 'the-nonce'); });
check('a key list that hangs is given up on too, nobody is signed in', $r === 'unreachable' && microtime(true) - $t0 < 5, array($r, microtime(true) - $t0));
reset_provider('B');
ctl('B', '/set', array('/.well-known/openid-configuration' => array('delay' => 6)));
$t0 = microtime(true);
$r = reason_of(function() { phoromatic_oidc::discovery(settings()); });
check('discovery that hangs is given up on', $r === 'unreachable' && microtime(true) - $t0 < 3.5, array($r, microtime(true) - $t0));
phoromatic_oidc::$total_timeout = 3;
$t0 = microtime(true);
$r = reason_of(function() { phoromatic_oidc::discovery(settings()); });
check('and remembered: the next click does not wait again', $r === 'unreachable' && microtime(true) - $t0 < 0.3);
$s1 = phoromatic_oidc::acquire_slot();
$s2 = phoromatic_oidc::acquire_slot();
check('every request above released its slot, failed or not', $s1 !== null && $s2 !== null);
phoromatic_oidc::release_slot($s1);
phoromatic_oidc::release_slot($s2);
$dead = 'https://127.0.0.1:1';
check('nothing listening: unreachable at once', reason_of(function() use ($dead) { phoromatic_oidc::discovery(settings('B', array('issuer' => $dead))); }) === 'unreachable');

echo '-- no secret in a message or a log' . PHP_EOL;
$logfile = '/tmp/sso-errors.log';
@unlink($logfile);
ini_set('log_errors', '1');
ini_set('error_log', $logfile);
$tok = $complete();
$doc = phoromatic_oidc::discovery($S);
$trace = array();
foreach(array('bad code' => array(400, 'invalid_grant'), 'bad client' => array(401, 'invalid_client')) as $n => $x)
{
	ctl('B', '/set', array('/token' => array('status' => $x[0], 'json' => array('error' => $x[1], 'error_description' => 'the code the-code-9 and secret ' . $SECRET))));
	reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'the-code-9', 'the-verifier-9', 'n'); });
}
$tok = $complete(array('nonce' => 'wrong'));
reason_of(function() use ($S, $doc) { phoromatic_oidc::complete($S, $doc, 'the-code-9', 'the-verifier-9', 'the-nonce'); });
$all = implode("\n", $messages) . "\n" . (string)@file_get_contents($logfile);
foreach(array('the client secret' => $SECRET, 'the urlencoded secret' => urlencode($SECRET), 'a code' => 'the-code-9', 'the verifier' => 'the-verifier-9', 'an ID token' => explode('.', $tok)[1], 'the CA text' => explode("\n", prov('B')['ca'])[2]) as $name => $needle)
{
	check('no message or log line holds ' . $name, strpos($all, $needle) === false);
}
check('nothing at all was written to the error log by the class', trim((string)@file_get_contents($logfile)) === '');

echo 'RESULT ' . $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail === 0 ? 0 : 1);
