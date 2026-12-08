<?php

/*
	Benchy
	phoromatic_sso.php: single sign-on for the web login (B6): the saved settings, the pending sign-ins, the linking rules and the audit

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

// The protocol is phoromatic_oidc (no database, no session). This class is everything around it: sso.php calls start() and callback(), each of which
// returns the address to redirect to and never prints anything. The password log-in never loads this class except to draw the button, inside try/catch.
//
// Order of work in a callback (the review's M1): the address limit first, then a slot at the provider (never waited for: busy at once, with the state not
// used up so a reload works), then the pending entry is removed and the session file released, and only then the code is exchanged. Keys are fetched only
// after a successful exchange (phoromatic_oidc::complete). The session is opened again afterwards and checked to be the same one.
//
// Identity is (issuer, sub). The issuer is stored without a trailing slash (issuer_key): the provider's own spelling is what the ID token must carry, but one
// provider can't end up as two links by adding or dropping the slash. Email is used once at most, when a user has no link yet (link_by_email).
//
// The pending entries carry a mode: 'signin' (the login page), 'connect' (a signed-in user links their own provider account; the callback keeps the checked
// identity for five minutes and the Password page asks "Connect X to your Benchy user?" before anything is written: M2) and 'try' (a server administrator's
// test: the whole round trip, nobody is signed in and nothing is linked). Connect and Try arrive as POSTs (post()), with the CSRF token taken from the POST
// body only (B3), and answer with a redirect back to the page they came from, leaving a fixed message in the session (flash).
//
// The setting is one JSON string under the key `sso`: on (true/false), button, issuer, client_id, client_secret, address ("https://host[:port]", the address
// people use), ca_pem (optional). save() writes it (the settings page); the Turn off button does not come through this class (phoromatic_server_policy).

class phoromatic_sso
{
	const SCHEMA_STEP = 69;         // (the number phoromatic_server::migrate_sso_schema() writes as a plain value; tests/server-update checks the highest step against DB_SCHEMA)
	const PENDING_MAX = 5;          // two tabs work; more are not kept
	const PENDING_TTL = 600;
	const FAIL_MAX = 10;            // failed code exchanges and bad tokens from one address ...
	const FAIL_WINDOW = 300;        // ... within this many seconds block SSO for that address (password log-in is not touched)
	const CONFIRM_TTL = 300;        // a checked identity waits this long for "Connect X to your Benchy user?" to be answered
	const COUNTED = array('code_refused', 'bad_token');   // only what a stranger can cause with a valid state: not our own setup errors, not 'cancelled'
	const CODES = array('expired', 'cancelled', 'unreachable', 'busy', 'blocked', 'setup', 'no_match', 'user_off', 'off');

	public static function ready()
	{
		return phoromatic_server::$db != null && phoromatic_server::read_database_version() >= self::SCHEMA_STEP;
	}

	// ---- the saved settings ----

	public static function settings()
	{
		// The saved settings as an array (on, button, issuer, client_id, client_secret, address, ca_pem), or null when there are none or they are unreadable. Never throws.
		try
		{
			$raw = phoromatic_server::read_setting('sso');
			$s = is_string($raw) ? json_decode($raw, true) : null;
		}
		catch(Throwable $e)
		{
			return null;
		}
		if(!is_array($s))
		{
			return null;
		}
		$out = array('on' => isset($s['on']) && $s['on'] === true);
		foreach(array('button', 'issuer', 'client_id', 'client_secret', 'address', 'ca_pem') as $k)
		{
			$out[$k] = isset($s[$k]) && is_string($s[$k]) ? $s[$k] : '';
		}
		return $out;
	}
	public static function address_ok($address)
	{
		return is_string($address) && preg_match('~\Ahttps://[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(:[0-9]{1,5})?\z~', $address) === 1;
	}
	public static function active_settings()
	{
		// The settings when single sign-on is on and complete and the database is at the step; else null. (Whether this request came over HTTPS is checked by the caller.)
		$s = self::settings();
		if($s === null || !$s['on'] || !self::ready() || $s['issuer'] === '' || $s['client_id'] === '' || $s['client_secret'] === '' || !self::address_ok($s['address']))
		{
			return null;
		}
		return $s;
	}
	public static function complete_settings()
	{
		// The saved settings when they are complete, on or off (Check and Try use them as saved); else null
		$s = self::settings();
		if($s === null || !self::ready() || $s['issuer'] === '' || $s['client_id'] === '' || $s['client_secret'] === '' || !self::address_ok($s['address']))
		{
			return null;
		}
		return $s;
	}
	public static function button_name($s)
	{
		$n = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)$s['button']));
		return $n === '' ? 'your company account' : self::cut($n, 40);
	}
	protected static function cut($text, $n)
	{
		// (mbstring may be missing on a host; a cut inside a UTF-8 character is trimmed back)
		if(strlen($text) <= $n)
		{
			return $text;
		}
		$cut = substr($text, 0, $n);
		return preg_match('//u', $cut) === 1 ? $cut : (string)preg_replace('/[\x80-\xbf]*[\xc0-\xff]?\z/', '', $cut);
	}
	public static function oidc_settings($s)
	{
		// What phoromatic_oidc takes. The redirect address comes from the saved address, never from the Host header.
		$o = array('issuer' => $s['issuer'], 'client_id' => $s['client_id'], 'client_secret' => $s['client_secret'], 'redirect_uri' => $s['address'] . '/sso.php');
		if($s['ca_pem'] !== '')
		{
			$o['ca_pem'] = $s['ca_pem'];
		}
		return $o;
	}
	protected static function oidc_ready()
	{
		phoromatic_oidc::set_work_dir(phoromatic_server::phoromatic_path() . 'sso-work/');
	}
	public static function https()
	{
		return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on';
	}
	public static function issuer_key($issuer)
	{
		return rtrim((string)$issuer, '/');
	}
	public static function wait_seconds()
	{
		// 0, or how long until this address may use single sign-on again. Its own rows (the server audit), so password log-in never counts these.
		$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
		return phoromatic_auth_lockout::seconds_remaining('phoromatic_server_audit', 'sso_sign_in_failed', $ip, self::COUNTED, self::FAIL_MAX, self::FAIL_WINDOW);
	}
	protected static function authority($address)
	{
		$a = strtolower((string)preg_replace('~\Ahttps://~', '', (string)$address));
		return substr($a, -4) === ':443' ? substr($a, 0, -4) : $a;
	}

	// ---- small helpers ----

	public static function to($code)
	{
		return '/?login/sso/' . (in_array($code, self::CODES, true) ? $code : 'setup');
	}
	protected static function code_for($reason)
	{
		switch($reason)
		{
			case phoromatic_oidc_refusal::BUSY:
				return 'busy';
			case phoromatic_oidc_refusal::UNREACHABLE:
				return 'unreachable';
			case phoromatic_oidc_refusal::CODE_REFUSED:
				return 'expired';
			default:
				return 'setup';
		}
	}
	protected static function log($text)
	{
		// the ordinary log: never a code, a token or a secret (the refusals' messages hold none)
		pts_logger::add_to_log((isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '?') . ' single sign-on: ' . $text);
	}
	protected static function audit_failure($reason, $detail = array(), $subject_id = null, $subject_label = null)
	{
		$fields = array('detail' => array_merge(array('reason' => $reason), $detail));
		if($subject_id !== null)
		{
			$fields['subject_type'] = 'user';
			$fields['subject_id'] = (string)$subject_id;
			$fields['subject_label'] = (string)$subject_label;
		}
		phoromatic_server_audit::record(null, 'system', 'sso', 'sso_sign_in_failed', $fields);
		phoromatic_server_audit::flush();
	}
	protected static function release_session()
	{
		if(session_status() === PHP_SESSION_ACTIVE)
		{
			session_write_close();
		}
	}
	protected static function reopen_session($sid)
	{
		// The same id again (strict mode only takes an id the server issued). It may send the cookie a second time with the same value; that does no harm, and
		// session.use_cookies can't be changed while a session is open, so a later regenerate_id still sends the new id.
		session_id($sid);
		return @session_start() && session_id() === $sid;
	}
	protected static function signed_in()
	{
		return isset($_SESSION['UserID']) && isset($_SESSION['AccountID']);
	}
	protected static function pending_get($key)
	{
		return isset($_SESSION['SsoPending']) && is_array($_SESSION['SsoPending']) && isset($_SESSION['SsoPending'][$key]) && is_array($_SESSION['SsoPending'][$key]) ? $_SESSION['SsoPending'][$key] : null;
	}

	// ---- the start of a flow ----

	public static function start($again = false)
	{
		// The address to send the browser to: the provider's, or a fixed message page. $again: "Try again" after a refusal, which asks the provider for a fresh login.
		$s = self::active_settings();
		if($s === null || !self::https())
		{
			return self::to('off');
		}
		if(self::signed_in())
		{
			return '/?main';
		}
		if(self::host_differs($s))
		{
			// Browsed by another name or an IP address: the cookie and the callback must be on the saved address, so the sign-in starts there
			return $s['address'] . '/sso.php?start' . ($again ? '&again' : '');
		}
		list($ok, $to) = self::begin($s, 'signin', $again, array());
		return $ok ? $to : self::to($to);
	}
	protected static function host_differs($s)
	{
		$host = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
		return $host !== self::authority($s['address']);
	}
	protected static function begin($s, $mode, $prompt_login, $extra)
	{
		// Discovery (cached; at most two requests talk to the provider at once, never waited for), then a pending entry in the session and the provider's address.
		// Returns array(true, address) or array(false, one of CODES).
		$o = self::oidc_settings($s);
		$sid = session_id();
		self::release_session();
		try
		{
			self::oidc_ready();
			$doc = phoromatic_oidc::discovery($o);
		}
		catch(phoromatic_oidc_refusal $e)
		{
			self::log('start refused: ' . $e->reason);
			if($mode !== 'signin')
			{
				// (Connect and Try keep the person's session and say why on the page they came from; an anonymous sign-in has nothing to keep)
				if(!self::reopen_session($sid))
				{
					return array(false, 'setup');
				}
				$_SESSION['SsoLastRefusal'] = $e->reason;
			}
			return array(false, self::code_for($e->reason));
		}
		if(!self::reopen_session($sid))
		{
			return array(false, 'setup');
		}
		$flow = phoromatic_oidc::new_flow();
		$now = time();
		$pending = isset($_SESSION['SsoPending']) && is_array($_SESSION['SsoPending']) ? $_SESSION['SsoPending'] : array();
		foreach($pending as $k => $p)
		{
			if(!is_array($p) || !isset($p['at']) || !is_int($p['at']) || $p['at'] + self::PENDING_TTL < $now)
			{
				unset($pending[$k]);
			}
		}
		while(count($pending) >= self::PENDING_MAX)
		{
			reset($pending);
			unset($pending[key($pending)]);   // the oldest (entries are added at the end)
		}
		if(!isset($_SESSION['SsoBind']) || !is_string($_SESSION['SsoBind']))
		{
			$_SESSION['SsoBind'] = bin2hex(random_bytes(16));
		}
		$pending[hash('sha256', $flow['state'])] = array_merge($extra, array('mode' => $mode, 'nonce' => $flow['nonce'], 'verifier' => $flow['verifier'], 'doc' => $doc, 'fp' => phoromatic_oidc::fingerprint($o), 'at' => $now));
		$_SESSION['SsoPending'] = $pending;
		return array(true, phoromatic_oidc::authorize_url($o, $doc, $flow['state'], $flow['nonce'], $flow['verifier'], $prompt_login));
	}

	// ---- Connect, Try and the answer to "Connect X to your Benchy user?" (POST /sso.php) ----

	public static function flash($for, $code, $data = array())
	{
		// A fixed message for the next page that draws one (the Password page for 'connect', the settings section for 'try'). $code is from a fixed list in
		// phoromatic_sso_web; $data holds only our own text, never anything the provider sent unless it is escaped where it is shown.
		$_SESSION['SsoFlash'] = array('for' => $for, 'code' => $code, 'data' => $data);
	}
	public static function take_flash($for)
	{
		$f = isset($_SESSION['SsoFlash']) && is_array($_SESSION['SsoFlash']) ? $_SESSION['SsoFlash'] : null;
		if($f === null || !isset($f['for'], $f['code']) || $f['for'] !== $for)
		{
			return null;
		}
		unset($_SESSION['SsoFlash']);
		return $f;
	}
	protected static function is_root()
	{
		return isset($_SESSION['AdminLevel']) && $_SESSION['AdminLevel'] == -40;
	}
	protected static function try_page()
	{
		return self::is_root() ? 'admin_config' : 'server_settings';   // (root can't open ?server_settings)
	}
	protected static function back($for, $page = null)
	{
		return $for === 'try' ? '/?' . ($page !== null && in_array($page, array('admin_config', 'server_settings'), true) ? $page : self::try_page()) : '/?password';
	}
	protected static function post_field($name)
	{
		return isset($_POST[$name]) && is_string($_POST[$name]) ? $_POST[$name] : '';
	}
	public static function post()
	{
		// POST /sso.php: connect, connect_confirm, connect_cancel, try. The address to redirect to. The caller has checked that this is a POST; the CSRF token must be
		// in the POST body (verify_submission_token() would take it from the address too: B3) and the request must come from this site.
		$action = self::post_field('action');
		if(!in_array($action, array('connect', 'connect_confirm', 'connect_cancel', 'try'), true))
		{
			return '/?main';
		}
		$for = $action === 'try' ? 'try' : 'connect';
		if(!isset($_SESSION['UserID']) || !isset($_SESSION['AccountID']))
		{
			return self::to('expired');
		}
		if($for === 'try' ? !phoromatic_auth::is_server_admin() : self::is_root())
		{
			// Connect for the root login is refused (B1): it has UserID 0 and no user row, and root's way in is its password only. Try is for server administrators.
			if($for === 'connect')
			{
				self::flash('connect', 'root');
				return '/?password';
			}
			return '/?main';
		}
		if(!isset($_POST['token_submit']) || !verify_submission_token())
		{
			self::flash($for, 'form_expired');
			return self::back($for);
		}
		if($action === 'connect_cancel')
		{
			unset($_SESSION['SsoConfirm']);
			self::flash('connect', 'cancelled_here');
			return '/?password';
		}
		if($action === 'connect_confirm')
		{
			return self::confirm();
		}
		$s = $action === 'try' ? self::complete_settings() : self::active_settings();
		if($s === null || !self::https())
		{
			self::flash($for, 'off');
			return self::back($for);
		}
		if(self::host_differs($s))
		{
			self::flash($for, 'elsewhere', array('address' => $s['address']));
			return self::back($for);
		}
		if($action === 'connect')
		{
			if(($why = phoromatic_auth::confirm_password(self::post_field('password'))) !== null)
			{
				self::flash('connect', 'password', array('text' => $why));
				return '/?password';
			}
			unset($_SESSION['SsoConfirm']);
			// (the provider is asked for a fresh login: it only SHOULD honor that, so the confirmation is the real control)
			list($ok, $to) = self::begin($s, 'connect', true, array('user' => (string)$_SESSION['UserID']));
		}
		else
		{
			list($ok, $to) = self::begin($s, 'try', false, array('user' => (string)$_SESSION['UserID'], 'page' => self::try_page()));
		}
		if(!$ok)
		{
			$reason = isset($_SESSION['SsoLastRefusal']) && is_string($_SESSION['SsoLastRefusal']) ? $_SESSION['SsoLastRefusal'] : null;
			unset($_SESSION['SsoLastRefusal']);
			self::flash($for, 'failed', array('code' => $to, 'reason' => $reason));
			return self::back($for);
		}
		return $to;
	}
	protected static function session_is($p)
	{
		// The session that started a Connect or Try is still the same signed-in user (and for Try still a server administrator, for Connect still not root)
		if(!self::signed_in() || !isset($p['user']) || !is_string($p['user']) || (string)$_SESSION['UserID'] !== $p['user'])
		{
			return false;
		}
		return $p['mode'] === 'try' ? phoromatic_auth::is_server_admin() : !self::is_root();
	}
	protected static function ended($mode, $p, $code, $reason = null)
	{
		// How a flow that stops before an identity is known ends: the login page's message for a sign-in, a flash on the page it came from for the others
		if($mode === 'signin')
		{
			return self::to($code);
		}
		self::flash($mode === 'try' ? 'try' : 'connect', 'failed', array('code' => $code, 'reason' => $reason));
		return self::back($mode === 'try' ? 'try' : 'connect', isset($p['page']) && is_string($p['page']) ? $p['page'] : null);
	}

	// ---- the callback ----

	public static function callback($q)
	{
		$state = isset($q['state']) && is_string($q['state']) && preg_match('/\A[0-9a-f]{64}\z/', $q['state']) === 1 ? $q['state'] : null;
		$code = isset($q['code']) && is_string($q['code']) ? $q['code'] : null;
		$error = isset($q['error']) && is_string($q['error']);
		$key = $state === null ? null : hash('sha256', $state);
		$p = $key === null ? null : self::pending_get($key);
		if($p === null || (!$error && $code === null))
		{
			// (no valid state: the ordinary log only, never the audit and never counted)
			if(self::active_settings() === null || !self::https())
			{
				return self::to('off');
			}
			self::log('a callback with no state of this session');
			return self::signed_in() ? '/?main' : self::to('expired');
		}
		$mode = isset($p['mode']) && is_string($p['mode']) && in_array($p['mode'], array('signin', 'connect', 'try'), true) ? $p['mode'] : null;
		if($mode === null)
		{
			unset($_SESSION['SsoPending'][$key]);
			return self::to('setup');
		}
		$s = $mode === 'try' ? self::complete_settings() : self::active_settings();
		if($s === null || !self::https())
		{
			unset($_SESSION['SsoPending'][$key]);
			return self::ended($mode, $p, 'off');
		}
		$o = self::oidc_settings($s);
		if($mode === 'signin')
		{
			if(self::signed_in())
			{
				unset($_SESSION['SsoPending'][$key]);
				return '/?main';
			}
		}
		else if(!self::session_is($p))
		{
			// (B4: the "already signed in" shortcut is for sign-in only. A Connect or Try must come back to the same user's session)
			unset($_SESSION['SsoPending'][$key]);
			return self::to('expired');
		}
		if(!isset($p['at'], $p['fp'], $p['nonce'], $p['verifier'], $p['doc']) || !is_int($p['at']) || $p['at'] + self::PENDING_TTL < time() || !hash_equals((string)$p['fp'], phoromatic_oidc::fingerprint($o)))
		{
			unset($_SESSION['SsoPending'][$key]);
			return self::ended($mode, $p, 'expired');
		}
		if($error)
		{
			unset($_SESSION['SsoPending'][$key]);
			self::log('the provider reported that the sign-in was cancelled or refused');
			return self::ended($mode, $p, 'cancelled');
		}
		if(self::wait_seconds() > 0)
		{
			self::log('blocked after repeated failures');
			return self::ended($mode, $p, 'blocked');
		}
		try
		{
			self::oidc_ready();
			$slot = phoromatic_oidc::acquire_slot();   // before the state is used up, so a reload works
		}
		catch(phoromatic_oidc_refusal $e)
		{
			self::log('callback refused: ' . $e->reason);
			return self::ended($mode, $p, 'setup', $e->reason);
		}
		if($slot === null)
		{
			return self::ended($mode, $p, 'busy');
		}
		$doc = $p['doc'];
		$bind = isset($_SESSION['SsoBind']) ? $_SESSION['SsoBind'] : null;
		$sid = session_id();
		unset($_SESSION['SsoPending'][$key]);
		self::release_session();   // the pending entry is gone and saved; nothing waits for the provider with the session file locked
		$claims = null;
		$failure = null;
		$reason = null;
		try
		{
			if(isset($q['iss']) && (!is_string($q['iss']) || $q['iss'] !== $doc['issuer']))
			{
				self::log('the callback named another issuer');
				$failure = 'expired';
			}
			else
			{
				$claims = phoromatic_oidc::complete($o, $doc, $code, $p['verifier'], $p['nonce'], $slot);
			}
		}
		catch(phoromatic_oidc_refusal $e)
		{
			$failure = self::code_for($e->reason);
			$reason = $e->reason;
			$detail = $e->seconds !== null ? array('seconds' => $e->seconds) : array();
			self::log('callback refused: ' . $e->reason . ($e->seconds !== null ? ' (' . $e->seconds . ' seconds)' : ''));
			self::audit_failure($e->reason, $detail);
		}
		catch(Throwable $e)
		{
			$failure = 'setup';
			self::log('callback stopped: ' . get_class($e));
		}
		finally
		{
			phoromatic_oidc::release_slot($slot);
		}
		$reopened = self::reopen_session($sid) && isset($_SESSION['SsoBind']) && $bind !== null && hash_equals($bind, (string)$_SESSION['SsoBind']);
		if(!$reopened || ($mode === 'signin' ? self::signed_in() : !self::session_is($p)))
		{
			return $reopened && self::signed_in() && $mode === 'signin' ? '/?main' : self::to('expired');   // the session was ended or replaced meanwhile
		}
		if($failure !== null)
		{
			return self::ended($mode, $p, $failure, $reason);
		}
		if($mode === 'connect')
		{
			return self::connect_arrived($claims, $doc, $o);
		}
		if($mode === 'try')
		{
			return self::try_arrived($claims, $doc, $p);
		}
		return self::sign_in($claims, $doc);
	}

	// ---- Connect: the identity arrives, the person confirms, the link is written ----

	protected static function clean_text($v, $max)
	{
		// Text from the provider that is shown to the person who is connecting (always escaped where it is drawn): no control characters, cut to $max bytes
		if(!is_string($v))
		{
			return null;
		}
		$v = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', $v));
		return $v === '' ? null : self::cut($v, $max);
	}
	protected static function claim_email($claims)
	{
		return isset($claims['email']) && is_string($claims['email']) && $claims['email'] !== '' && strlen($claims['email']) <= 254 && preg_match('/[\x00-\x1f\x7f]/', $claims['email']) !== 1 ? $claims['email'] : null;
	}
	protected static function connect_arrived($claims, $doc, $o)
	{
		$issuer = self::issuer_key($doc['issuer']);
		$sub = $claims['sub'];
		$uid = (string)$_SESSION['UserID'];
		$email = self::claim_email($claims);
		try
		{
			$other = self::link_for($issuer, $sub);
		}
		catch(Throwable $e)
		{
			self::log('connect stopped: ' . get_class($e));
			self::flash('connect', 'failed', array('code' => 'setup', 'reason' => null));
			return '/?password';
		}
		if($other !== null && (string)$other['UserID'] !== $uid)
		{
			// Never moved from another user (the link is refused here and again where it is written)
			self::audit_failure('already_linked', array('issuer' => $issuer), $uid, isset($_SESSION['UserName']) ? $_SESSION['UserName'] : '');
			self::flash('connect', 'linked_other');
			return '/?password';
		}
		$_SESSION['SsoConfirm'] = array('user' => $uid, 'issuer' => $issuer, 'sub' => $sub, 'email' => $email, 'name' => self::clean_text(isset($claims['name']) ? $claims['name'] : null, 100), 'fp' => phoromatic_oidc::fingerprint($o), 'at' => time());
		return '/?password';
	}
	public static function confirmation()
	{
		// What the Password page asks about: array(email, name, subject) of the identity that arrived in the last five minutes for this user, or null
		$c = isset($_SESSION['SsoConfirm']) && is_array($_SESSION['SsoConfirm']) ? $_SESSION['SsoConfirm'] : null;
		if($c === null || !isset($c['user'], $c['at'], $c['sub']) || !is_int($c['at']) || $c['at'] + self::CONFIRM_TTL < time() || !isset($_SESSION['UserID']) || (string)$_SESSION['UserID'] !== $c['user'])
		{
			return null;
		}
		return array('email' => isset($c['email']) && is_string($c['email']) ? $c['email'] : null, 'name' => isset($c['name']) && is_string($c['name']) ? $c['name'] : null, 'subject' => (string)$c['sub']);
	}
	protected static function confirm()
	{
		// "Connect X to your Benchy user?" answered yes. Single use whatever happens. The link is written only now, after the same user, issuer and settings are checked again.
		$c = isset($_SESSION['SsoConfirm']) && is_array($_SESSION['SsoConfirm']) ? $_SESSION['SsoConfirm'] : null;
		unset($_SESSION['SsoConfirm']);
		if(self::is_root() || $c === null || !isset($c['user'], $c['at'], $c['sub'], $c['issuer'], $c['fp']) || !is_int($c['at']) || $c['at'] + self::CONFIRM_TTL < time() || (string)$_SESSION['UserID'] !== $c['user'])
		{
			self::flash('connect', 'confirm_expired');
			return '/?password';
		}
		$s = self::active_settings();
		if($s === null || !self::https() || !hash_equals((string)$c['fp'], phoromatic_oidc::fingerprint(self::oidc_settings($s))))
		{
			self::flash('connect', 'confirm_expired');
			return '/?password';
		}
		$why = null;
		try
		{
			$done = self::write_connect_link($c['user'], (string)$c['issuer'], (string)$c['sub'], isset($c['email']) && is_string($c['email']) ? $c['email'] : null, $why);
		}
		catch(Throwable $e)
		{
			$done = false;
			$why = 'storage';
		}
		if(!$done)
		{
			self::flash('connect', $why === 'other' ? 'linked_other' : ($why === 'off' ? 'user_off' : 'storage'));
			return '/?password';
		}
		self::flash('connect', 'connected');
		return '/?password';
	}
	protected static function write_connect_link($user_id, $issuer, $sub, $email, &$why)
	{
		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			$why = 'storage';
			return false;
		}
		$ok = false;
		try
		{
			$user = self::user_row($user_id);
			$other = self::link_for($issuer, $sub);
			if($user === null || $user['DisabledOn'] !== null)
			{
				$why = 'off';
			}
			else if($other !== null && (string)$other['UserID'] !== (string)$user['UserID'])
			{
				$why = 'other';
			}
			else
			{
				// Connect replaces the user's old link (an email link of a server administrator included: that is how an administrator gets in)
				$stmt = $db->prepare('SELECT Issuer, Subject, LinkedBy FROM phoromatic_sso_links WHERE UserID = :user_id');
				$stmt->bindValue(':user_id', $user['UserID']);
				$result = $stmt->execute();
				$old = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
				$stmt = $db->prepare('DELETE FROM phoromatic_sso_links WHERE UserID = :user_id');
				$stmt->bindValue(':user_id', $user['UserID']);
				$ok = $stmt->execute() !== false;
				if($ok)
				{
					$stmt = $db->prepare('INSERT INTO phoromatic_sso_links (UserID, Issuer, Subject, Email, LinkedBy, LinkedOn) VALUES (:user_id, :issuer, :subject, :email, \'connect\', :now)');
					$stmt->bindValue(':user_id', $user['UserID']);
					$stmt->bindValue(':issuer', $issuer);
					$stmt->bindValue(':subject', $sub);
					$stmt->bindValue(':email', $email);
					$stmt->bindValue(':now', phoromatic_server::current_time());
					$ok = @$stmt->execute() !== false;
				}
				if($ok)
				{
					list($account, $type, $actor, $detail) = phoromatic_auth::audit_actor();
					$ok = phoromatic_server_audit::record($user['AccountID'], $type, $actor, 'sso_user_linked', array('actor_detail' => $detail, 'subject_type' => 'user', 'subject_id' => $user['UserID'], 'subject_label' => $user['UserName'],
						'detail' => array('by' => 'connect', 'issuer' => $issuer, 'sub' => $sub, 'email' => $email, 'replaced' => $old ? array('issuer' => $old['Issuer'], 'by' => $old['LinkedBy']) : null)));
				}
				if(!$ok)
				{
					$why = 'storage';
				}
			}
		}
		catch(Throwable $e)
		{
			$ok = false;
			$why = 'storage';
		}
		if($ok && @$db->exec('COMMIT') !== false)
		{
			phoromatic_server_audit::flush();
			return true;
		}
		@$db->exec('ROLLBACK');
		phoromatic_server_audit::discard();
		$why = $why === null ? 'storage' : $why;
		return false;
	}
	public static function link_of($user_id)
	{
		// The user's link row (Issuer, Subject, Email, LinkedBy, LinkedOn) or null (also before schema 69)
		if(!self::ready())
		{
			return null;
		}
		$stmt = phoromatic_server::$db->prepare('SELECT UserID, Issuer, Subject, Email, LinkedBy, LinkedOn FROM phoromatic_sso_links WHERE UserID = :user_id');
		$stmt->bindValue(':user_id', (string)$user_id);
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		return $row ? $row : null;
	}
	public static function links()
	{
		// Every link by UserID, for the Users page
		$out = array();
		if(self::ready())
		{
			$result = phoromatic_server::$db->query('SELECT UserID, Issuer, Subject, Email, LinkedBy, LinkedOn FROM phoromatic_sso_links');
			while($result && ($row = $result->fetchArray(SQLITE3_ASSOC)))
			{
				$out[(string)$row['UserID']] = $row;
			}
		}
		return $out;
	}

	// ---- Try: what the provider sent, and what would happen. Nobody is signed in and nothing is written. ----

	protected static function try_arrived($claims, $doc, $p)
	{
		$issuer = self::issuer_key($doc['issuer']);
		$email = self::claim_email($claims);
		$verified = array_key_exists('email_verified', $claims) && $claims['email_verified'] === true;
		$verdict = array('kind' => 'refused', 'why' => 'storage', 'user' => null);
		try
		{
			$verdict = self::evaluate($issuer, $claims['sub'], $email, $verified);
		}
		catch(Throwable $e)
		{
			self::log('try stopped: ' . get_class($e));
		}
		self::flash('try', 'result', array('sub' => self::clean_text($claims['sub'], 255), 'email' => $email === null ? null : self::clean_text($email, 254), 'verified' => $verified, 'verified_claim' => array_key_exists('email_verified', $claims),
			'kind' => $verdict['kind'], 'why' => $verdict['why'], 'user' => $verdict['user']));
		return self::back('try', isset($p['page']) && is_string($p['page']) ? $p['page'] : null);
	}
	protected static function evaluate($issuer, $sub, $email, $verified)
	{
		// What a real sign-in with this identity would do, read only (the same rules as sign_in() and link_by_email(), which write): array(kind, why, user name)
		// kind: 'signin' (linked already), 'link' (the email rule would link and sign in) or 'refused'
		$link = self::link_for($issuer, $sub);
		if($link !== null)
		{
			$user = self::user_row($link['UserID']);
			if($user === null)
			{
				return array('kind' => 'refused', 'why' => 'user_gone', 'user' => null);
			}
			if($link['LinkedBy'] === 'email' && phoromatic_server_roles::has($user['UserID']))
			{
				return array('kind' => 'refused', 'why' => 'admin_needs_connect', 'user' => $user['UserName']);
			}
			if($user['DisabledOn'] !== null)
			{
				return array('kind' => 'refused', 'why' => 'user_off', 'user' => $user['UserName']);
			}
			return array('kind' => 'signin', 'why' => null, 'user' => $user['UserName']);
		}
		if(!$verified)
		{
			return array('kind' => 'refused', 'why' => 'email_unverified', 'user' => null);
		}
		if($email === null)
		{
			return array('kind' => 'refused', 'why' => 'no_email', 'user' => null);
		}
		$stmt = phoromatic_server::$db->prepare('SELECT UserID, DisabledOn FROM phoromatic_users WHERE Email = :email COLLATE NOCASE LIMIT 2');
		$stmt->bindValue(':email', $email);
		$result = $stmt->execute();
		$rows = array();
		while($result && ($r = $result->fetchArray(SQLITE3_ASSOC)))
		{
			$rows[] = $r;
		}
		if(count($rows) !== 1)
		{
			return array('kind' => 'refused', 'why' => count($rows) === 0 ? 'email_none' : 'email_duplicate', 'user' => null);
		}
		$u = $rows[0];
		$named = self::user_row($u['UserID']);
		$u['UserName'] = $named === null ? '' : $named['UserName'];
		if($u['DisabledOn'] !== null)
		{
			return array('kind' => 'refused', 'why' => 'email_user_off', 'user' => $u['UserName']);
		}
		if(phoromatic_server_roles::has($u['UserID']))
		{
			return array('kind' => 'refused', 'why' => 'email_admin', 'user' => $u['UserName']);
		}
		$mine = self::link_of($u['UserID']);
		if($mine !== null && $mine['Issuer'] === $issuer)
		{
			return array('kind' => 'refused', 'why' => 'email_user_linked', 'user' => $u['UserName']);
		}
		return array('kind' => 'link', 'why' => null, 'user' => $u['UserName']);
	}

	// ---- the settings page: the last problem, Check connection, saving ----

	public static function last_problem()
	{
		// array(time, reason) of the newest sso_sign_in_failed row of the server audit, or null. The reason is from our own fixed list.
		if(!self::ready() || !phoromatic_server::tenancy_ready())
		{
			return null;
		}
		$result = @phoromatic_server::$db->query('SELECT EventTime, Detail FROM phoromatic_server_audit WHERE Action = \'sso_sign_in_failed\' ORDER BY AuditID DESC LIMIT 1');
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		if(!$row)
		{
			return null;
		}
		$d = json_decode((string)$row['Detail'], true);
		return array('time' => (string)$row['EventTime'], 'reason' => is_array($d) && isset($d['reason']) && is_string($d['reason']) ? $d['reason'] : '');
	}
	public static function check($s)
	{
		// Check connection with these settings (the saved ones, or the ones about to be saved): array(true, number of signing keys, the provider's own spelling
		// of the issuer) or array(false, reason). A fresh request, whatever the cache holds.
		try
		{
			self::oidc_ready();
			list($doc, $n) = phoromatic_oidc::check_connection(self::oidc_settings($s));
			return array(true, $n, $doc['issuer']);
		}
		catch(phoromatic_oidc_refusal $e)
		{
			self::log('check refused: ' . $e->reason);
			return array(false, $e->reason);
		}
		catch(Throwable $e)
		{
			self::log('check stopped: ' . get_class($e));
			return array(false, 'settings');
		}
	}
	public static function ca_info($pem)
	{
		// array of array(subject, not_after, sha256) for a saved CA text, or an empty array when it can't be read now (it expired, say)
		try
		{
			$r = phoromatic_oidc::check_ca_pem($pem);
			return $r['certs'];
		}
		catch(Throwable $e)
		{
			return array();
		}
	}
	public static function save($new, $changed, $account, $type, $actor, $detail)
	{
		// The settings page's save: null on success, else why nothing was changed. The setting lives in the settings file, not the database, so the audit row is
		// written first inside a transaction and the change is refused if it can't be: no unaudited change. The audit row lists the names of the fields that
		// changed and never their values.
		$before = phoromatic_server::read_setting('sso');
		if(@phoromatic_server::$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was changed.';
		}
		if(!phoromatic_admin_audit::record($account, $type, $actor, 'sso_settings_set', array('actor_detail' => $detail, 'subject_type' => 'server_setting', 'subject_id' => 'sso', 'subject_label' => 'Company sign-in',
			'detail' => array('changed' => array_values($changed), 'on' => $new['on'] === true))))
		{
			$why = phoromatic_admin_audit::last_error();
			@phoromatic_server::$db->exec('ROLLBACK');
			phoromatic_admin_audit::mirror_note('sso_settings_set rolled back, nothing changed: ' . $why);
			return 'The change could not be recorded in the audit log (' . $why . '); nothing was changed.';
		}
		$text = json_encode($new);
		phoromatic_server::save_setting('sso', $text);
		if(phoromatic_server::read_setting('sso') !== $text)
		{
			@phoromatic_server::$db->exec('ROLLBACK');
			phoromatic_admin_audit::mirror_note('sso_settings_set rolled back, nothing changed: the settings file could not be written');
			return 'The settings could not be saved (the server could not write its settings file); nothing was changed.';
		}
		if(@phoromatic_server::$db->exec('COMMIT') === false)
		{
			phoromatic_server::save_setting('sso', is_string($before) ? $before : json_encode(array('on' => false)));
			@phoromatic_server::$db->exec('ROLLBACK');
			phoromatic_admin_audit::mirror_note('sso_settings_set rolled back, the settings put back: the audit row could not be committed');
			return 'The change could not be recorded in the audit log; the settings were left as they were.';
		}
		return null;
	}

	// ---- who the identity is ----

	public static function link_for($issuer, $subject)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT UserID, Issuer, Subject, Email, LinkedBy FROM phoromatic_sso_links WHERE Issuer = :issuer AND Subject = :subject');
		$stmt->bindValue(':issuer', $issuer);
		$stmt->bindValue(':subject', $subject);
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		return $row ? $row : null;
	}
	protected static function user_row($user_id)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT UserID, UserName, AccountID, CreatedOn, DisabledOn FROM phoromatic_users WHERE UserID = :user_id');
		$stmt->bindValue(':user_id', (string)$user_id);
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		return $row ? $row : null;
	}
	protected static function sign_in($claims, $doc)
	{
		$issuer = self::issuer_key($doc['issuer']);
		$sub = $claims['sub'];
		$email = isset($claims['email']) && is_string($claims['email']) && $claims['email'] !== '' && strlen($claims['email']) <= 254 && preg_match('/[\x00-\x1f\x7f]/', $claims['email']) !== 1 ? $claims['email'] : null;
		// email_verified arrives as the raw JSON type: only the boolean true counts ("true", 1, and a missing claim do not)
		$verified = array_key_exists('email_verified', $claims) && $claims['email_verified'] === true;
		$label = $email !== null ? $email : $sub;
		try
		{
			$link = self::link_for($issuer, $sub);
			if($link === null)
			{
				$why = null;
				$link = self::link_by_email($issuer, $sub, $email, $verified, $why);
				if($link === null)
				{
					self::audit_failure('no_match', array('why' => $why, 'issuer' => $issuer), $sub, $label);
					return self::to('no_match');
				}
			}
			$user = self::user_row($link['UserID']);
			if($user === null)
			{
				self::audit_failure('no_match', array('why' => 'user_gone', 'issuer' => $issuer), $sub, $label);
				return self::to('no_match');
			}
			if($link['LinkedBy'] === 'email' && phoromatic_server_roles::has($user['UserID']))
			{
				// M3: a link made by email never signs in a server administrator, whatever the user became after it was made. Connect replaces the link.
				self::audit_failure('admin_needs_connect', array('issuer' => $issuer), $user['UserID'], $user['UserName']);
				return self::to('no_match');
			}
			if($user['DisabledOn'] !== null)
			{
				self::audit_failure('user_off', array('issuer' => $issuer), $user['UserID'], $user['UserName']);
				return self::to('user_off');
			}
			list($open_account, $open_level, $note) = phoromatic_auth::resolve_session($user);
			if($open_account === null)
			{
				self::audit_failure('user_off', array('issuer' => $issuer, 'why' => $open_level === 'Account Suspended' ? 'suspended' : 'no_account'), $user['UserID'], $user['UserName']);
				return self::to('user_off');
			}
			$stmt = phoromatic_server::$db->prepare('SELECT Salt FROM phoromatic_accounts WHERE AccountID = :account_id');
			$stmt->bindValue(':account_id', (string)$user['AccountID']);
			$result = $stmt->execute();
			$salt = $result && ($r = $result->fetchArray(SQLITE3_NUM)) ? $r[0] : null;
			$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_sso_links SET LastUsedOn = :now WHERE UserID = :user_id');
			$stmt->bindValue(':now', phoromatic_server::current_time());
			$stmt->bindValue(':user_id', $user['UserID']);
			@$stmt->execute();
			phoromatic_auth::open_session($user, $open_account, $open_level, $salt, true);
			phoromatic_auth::finish_login($user['UserID'], $open_account);
			self::log('signed in as user: ' . $user['UserName']);
			return '/?main';
		}
		catch(Throwable $e)
		{
			self::log('sign-in stopped: ' . get_class($e));
			return self::to('setup');
		}
	}
	protected static function link_by_email($issuer, $sub, $email, $verified, &$why)
	{
		// The email rule, once, for an identity with no link: the claim is verified (the JSON true), exactly one Benchy user has that address (ASCII case
		// ignored, turned-off users counted), that user is on, has no link under this issuer, and is not a server administrator. Everything is checked again
		// inside the transaction that writes the link (B10). Returns the new link row, or null with $why set.
		if(!$verified)
		{
			$why = 'email_unverified';
			return null;
		}
		if($email === null)
		{
			$why = 'no_email';
			return null;
		}
		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			$why = 'busy';
			return null;
		}
		$done = false;
		try
		{
			if(($raced = self::link_for($issuer, $sub)) !== null)
			{
				$done = true;
				@$db->exec('COMMIT');
				return $raced;   // another request made the same link a moment ago
			}
			// (= with NOCASE: ASCII case only, and _ and % mean themselves; never LIKE)
			$stmt = $db->prepare('SELECT UserID, DisabledOn FROM phoromatic_users WHERE Email = :email COLLATE NOCASE LIMIT 2');
			$stmt->bindValue(':email', $email);
			$result = $stmt->execute();
			$rows = array();
			while($result && ($r = $result->fetchArray(SQLITE3_ASSOC)))
			{
				$rows[] = $r;
			}
			if(count($rows) !== 1)
			{
				$why = count($rows) === 0 ? 'email_none' : 'email_duplicate';
			}
			else if($rows[0]['DisabledOn'] !== null)
			{
				$why = 'email_user_off';
			}
			else if(phoromatic_server_roles::has($rows[0]['UserID']))
			{
				$why = 'email_admin';
			}
			else
			{
				$user_id = $rows[0]['UserID'];
				$stmt = $db->prepare('SELECT Issuer FROM phoromatic_sso_links WHERE UserID = :user_id');
				$stmt->bindValue(':user_id', $user_id);
				$result = $stmt->execute();
				$old = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
				if($old && $old['Issuer'] === $issuer)
				{
					$why = 'email_user_linked';   // already linked to another identity of this provider: Connect replaces that, the email rule does not
				}
				else
				{
					$ok = true;
					if($old)
					{
						// a link under an old issuer counts as no link and is replaced
						$stmt = $db->prepare('DELETE FROM phoromatic_sso_links WHERE UserID = :user_id');
						$stmt->bindValue(':user_id', $user_id);
						$ok = $stmt->execute() !== false;
					}
					$stmt = $ok ? $db->prepare('INSERT INTO phoromatic_sso_links (UserID, Issuer, Subject, Email, LinkedBy, LinkedOn) VALUES (:user_id, :issuer, :subject, :email, \'email\', :now)') : false;
					if($stmt !== false)
					{
						$stmt->bindValue(':user_id', $user_id);
						$stmt->bindValue(':issuer', $issuer);
						$stmt->bindValue(':subject', $sub);
						$stmt->bindValue(':email', $email);
						$stmt->bindValue(':now', phoromatic_server::current_time());
						$ok = @$stmt->execute() !== false;   // (a second identity for the same user and issuer can't get here; the unique pair stops a double)
					}
					else
					{
						$ok = false;
					}
					$u = $ok ? self::user_row($user_id) : null;
					$ok = $ok && $u !== null && phoromatic_server_audit::record(null, 'system', 'sso', 'sso_user_linked', array('subject_type' => 'user', 'subject_id' => $user_id, 'subject_label' => $u['UserName'],
						'detail' => array('by' => 'email', 'issuer' => $issuer, 'sub' => $sub, 'email' => $email, 'replaced_old_issuer' => $old ? true : false)));
					if($ok && @$db->exec('COMMIT') !== false)
					{
						$done = true;
						phoromatic_server_audit::flush();
						return self::link_for($issuer, $sub);
					}
					$why = 'storage';
				}
			}
		}
		catch(Throwable $e)
		{
			$why = 'storage';
		}
		if(!$done)
		{
			@$db->exec('ROLLBACK');
			phoromatic_server_audit::discard();
		}
		return null;
	}
}

?>
