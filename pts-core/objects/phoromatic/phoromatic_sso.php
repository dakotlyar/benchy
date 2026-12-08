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
// Left for the settings page, Check, Try and Connect (S3): they add the modes 'connect' and 'try' to the pending entries (callback() refuses those for now),
// phoromatic_sso::unlink(), and the writing of the 'sso' setting. Until then the setting is one JSON string under the key `sso`: on (true/false), button,
// issuer, client_id, client_secret, address ("https://host[:port]", the address people use), ca_pem (optional).

class phoromatic_sso
{
	const SCHEMA_STEP = 69;         // (the number phoromatic_server::migrate_sso_schema() writes as a plain value; tests/server-update checks the highest step against DB_SCHEMA)
	const PENDING_MAX = 5;          // two tabs work; more are not kept
	const PENDING_TTL = 600;
	const FAIL_MAX = 10;            // failed code exchanges and bad tokens from one address ...
	const FAIL_WINDOW = 300;        // ... within this many seconds block SSO for that address (password log-in is not touched)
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

	// ---- the start of a sign-in ----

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
		$host = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
		if($host !== self::authority($s['address']))
		{
			// Browsed by another name or an IP address: the cookie and the callback must be on the saved address, so the sign-in starts there
			return $s['address'] . '/sso.php?start' . ($again ? '&again' : '');
		}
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
			return self::to(self::code_for($e->reason));
		}
		if(!self::reopen_session($sid))
		{
			return self::to('setup');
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
		$pending[hash('sha256', $flow['state'])] = array('mode' => 'signin', 'nonce' => $flow['nonce'], 'verifier' => $flow['verifier'], 'doc' => $doc, 'fp' => phoromatic_oidc::fingerprint($o), 'at' => $now);
		$_SESSION['SsoPending'] = $pending;
		return phoromatic_oidc::authorize_url($o, $doc, $flow['state'], $flow['nonce'], $flow['verifier'], $again);
	}

	// ---- the callback ----

	public static function callback($q)
	{
		$s = self::active_settings();
		if($s === null || !self::https())
		{
			return self::to('off');
		}
		$state = isset($q['state']) && is_string($q['state']) && preg_match('/\A[0-9a-f]{64}\z/', $q['state']) === 1 ? $q['state'] : null;
		$code = isset($q['code']) && is_string($q['code']) ? $q['code'] : null;
		$error = isset($q['error']) && is_string($q['error']);
		$key = $state === null ? null : hash('sha256', $state);
		$p = $key === null ? null : self::pending_get($key);
		if($p === null || (!$error && $code === null))
		{
			// (no valid state: the ordinary log only, never the audit and never counted)
			self::log('a callback with no state of this session');
			return self::signed_in() ? '/?main' : self::to('expired');
		}
		$o = self::oidc_settings($s);
		if(!isset($p['mode']) || $p['mode'] !== 'signin')
		{
			// (the Connect and Try modes arrive with the settings page)
			unset($_SESSION['SsoPending'][$key]);
			return self::to('setup');
		}
		if(self::signed_in())
		{
			unset($_SESSION['SsoPending'][$key]);
			return '/?main';
		}
		if(!isset($p['at'], $p['fp'], $p['nonce'], $p['verifier'], $p['doc']) || !is_int($p['at']) || $p['at'] + self::PENDING_TTL < time() || !hash_equals((string)$p['fp'], phoromatic_oidc::fingerprint($o)))
		{
			unset($_SESSION['SsoPending'][$key]);
			return self::to('expired');
		}
		if($error)
		{
			unset($_SESSION['SsoPending'][$key]);
			self::log('the provider reported that the sign-in was cancelled or refused');
			return self::to('cancelled');
		}
		if(self::wait_seconds() > 0)
		{
			self::log('blocked after repeated failures');
			return self::to('blocked');
		}
		try
		{
			self::oidc_ready();
			$slot = phoromatic_oidc::acquire_slot();   // before the state is used up, so a reload works
		}
		catch(phoromatic_oidc_refusal $e)
		{
			self::log('callback refused: ' . $e->reason);
			return self::to('setup');
		}
		if($slot === null)
		{
			return self::to('busy');
		}
		$doc = $p['doc'];
		$bind = isset($_SESSION['SsoBind']) ? $_SESSION['SsoBind'] : null;
		$sid = session_id();
		unset($_SESSION['SsoPending'][$key]);
		self::release_session();   // the pending entry is gone and saved; nothing waits for the provider with the session file locked
		$claims = null;
		$failure = null;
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
		if($failure !== null)
		{
			return self::to($failure);
		}
		if(!self::reopen_session($sid) || !isset($_SESSION['SsoBind']) || $bind === null || !hash_equals($bind, (string)$_SESSION['SsoBind']) || self::signed_in())
		{
			return self::signed_in() ? '/?main' : self::to('expired');   // the session was ended or replaced meanwhile
		}
		return self::sign_in($claims, $doc);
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
