<?php

/*
	Benchy
	phoromatic_sso_web.php: what people see of single sign-on on the log-in page (the button and the fixed refusal texts)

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

// The log-in page calls login_block() inside try/catch(Throwable): whatever goes wrong here, the password form below it is drawn. Nothing from the provider
// or from the address is ever printed: a refusal is one of phoromatic_sso::CODES and its text is fixed here. The settings section (with Check and Try), the Connect
// section of the Password page and the Users page cell live here too; their callers keep them in try/catch(Throwable) as well. What the provider sent (a subject,
// an email, a name) is shown only to the signed-in person it concerns or to a server administrator, always escaped, and cut short.

class phoromatic_sso_web
{
	public static function text($code, $name)
	{
		$texts = array(
			'expired' => 'That sign-in expired or was started in another window.',
			'cancelled' => 'Sign-in at ' . $name . ' was cancelled or refused.',
			'unreachable' => $name . ' can\'t be reached right now. Use your Benchy password, or try again later.',
			'busy' => 'Too many sign-ins at once. Try again in a moment.',
			'blocked' => 'Too many failed sign-ins from this address. Try again in a few minutes, or use your Benchy password.',
			'setup' => 'Sign-in with ' . $name . ' isn\'t working. Ask your Benchy administrator; the server log has the reason.',
			'no_match' => 'Your ' . $name . ' account isn\'t linked to a Benchy user. If you have a Benchy password, sign in with it and choose Connect on the Password page. Otherwise ask your Benchy administrator.',
			'user_off' => 'This Benchy user can\'t sign in. Ask your Benchy administrator.',
			'off' => 'Company sign-in is off. Use your Benchy password.');
		return isset($texts[$code]) ? $texts[$code] : null;
	}
	public static function login_block($path, $logged_out = false)
	{
		// HTML for the top of the log-in form: a refusal if the address says so, the button, and the sign-out reminder after a logout. '' when single sign-on is off.
		$s = phoromatic_sso::active_settings();
		if($s === null || !phoromatic_sso::https())
		{
			// (Turned off: no button, but whoever followed an old link or bookmark to sign-in is told why, in the fixed text)
			$saved = phoromatic_sso::settings();
			if(($saved === null || !$saved['on']) && is_array($path) && count($path) >= 2 && $path[0] === 'sso' && $path[1] === 'off')
			{
				return '<p role="alert"><strong>' . self::text('off', '') . '</strong></p>';
			}
			return '';
		}
		$name = phoromatic_ui::h(phoromatic_sso::button_name($s));
		$html = '';
		$again = false;
		if(is_array($path) && count($path) >= 2 && $path[0] === 'sso' && is_string($path[1]) && in_array($path[1], phoromatic_sso::CODES, true) && ($text = self::text($path[1], $name)) !== null)
		{
			$html .= '<p role="alert"><strong>' . $text . '</strong></p>';
			$again = !in_array($path[1], array('off', 'blocked', 'busy'), true);
		}
		if($logged_out)
		{
			$html .= '<p>You may still be signed in at ' . $name . '. On a shared computer, sign out there too.</p>';
		}
		// (an absolute address: browsed by another name, the sign-in still starts on the saved address, where the callback will arrive)
		$html .= '<p><a class="bx-btn bx-btn--primary" href="' . phoromatic_ui::h($s['address'] . '/sso.php?start' . ($again ? '&again' : '')) . '">' . ($again ? 'Try again with ' : 'Sign in with ') . $name . '</a></p><p>or use your Benchy password</p>';
		return $html;
	}
	// ---- fixed texts for Connect, Try, Check and the last problem ----

	protected static function h($text)
	{
		return phoromatic_ui::h($text);
	}
	public static function problem_text($reason)
	{
		// Plain words for a reason of the server audit or of a refused request (a fixed list: anything else is "refused")
		$texts = array('client_refused' => 'the provider refused the client ID or secret (the secret may be wrong or expired)', 'code_refused' => 'the provider refused the sign-in code',
			'token_error' => 'the provider\'s token address answered with an error', 'bad_token' => 'the provider\'s ID token failed a check', 'clock' => 'the clocks of this server and the provider differ too much',
			'unreachable' => 'the provider could not be reached', 'tls' => 'the provider\'s certificate isn\'t trusted by this server', 'bad_response' => 'the provider\'s answer could not be read',
			'not_oidc' => 'that address has no OpenID Connect configuration', 'issuer_mismatch' => 'the provider calls itself something else than the issuer URL says', 'no_rs256' => 'the provider has no RS256 signing key',
			'no_keys' => 'the provider has no usable signing key', 'bad_keys' => 'the provider\'s signing keys can\'t be used', 'no_pkce' => 'the provider doesn\'t support PKCE', 'busy' => 'too many sign-ins at once',
			'settings' => 'the settings are not complete', 'storage' => 'this server could not write its work files', 'no_match' => 'no Benchy user matched the account', 'user_off' => 'the Benchy user is turned off',
			'admin_needs_connect' => 'a server administrator linked by email must use Connect', 'already_linked' => 'the account is linked to another Benchy user');
		return isset($texts[$reason]) ? $texts[$reason] : 'the sign-in was refused';
	}
	protected static $ca_box_open = false;
	protected static function check_text($reason, $issuer)
	{
		$host = self::h((string)parse_url((string)$issuer, PHP_URL_HOST));
		$host = $host === '' ? 'the provider' : $host;
		switch($reason)
		{
			case 'unreachable':
				return 'Could not reach ' . $host . ' within 5 seconds. Check the address, and that this server may connect to it.';
			case 'tls':
				self::$ca_box_open = true;   // the page opens the private-CA box this request, since that is what the message points at
				return $host . '\'s certificate isn\'t trusted by this server. If it comes from a private CA, paste that CA\'s certificate below.';
			case 'not_oidc':
			case 'bad_response':
				return 'That address has no OpenID Connect configuration. Check the issuer URL.';
			case 'issuer_mismatch':
				return 'The provider calls itself something else. For Entra ID use your tenant\'s own address, not "common".';
			case 'no_rs256':
			case 'no_keys':
			case 'bad_keys':
				return 'The provider has no RS256 signing key. In Authentik, choose a signing key on the provider.';
			case 'no_pkce':
				return 'The provider doesn\'t offer PKCE (S256), which Benchy needs for every sign-in.';
			case 'busy':
				return 'Too many sign-ins are talking to the provider. Try again in a moment.';
			case 'storage':
				return 'This server couldn\'t write its work files for sign-in. Check the storage folder\'s permissions.';
			default:
				return 'The sign-in settings are not complete or not usable.';
		}
	}
	protected static function connect_text($f, $name)
	{
		// array(tone, html) for a Connect message (every part is ours, or escaped)
		$d = isset($f['data']) && is_array($f['data']) ? $f['data'] : array();
		switch($f['code'])
		{
			case 'connected':
				return array('ok', 'Connected. Signing in with ' . $name . ' now opens this Benchy user.');
			case 'cancelled_here':
				return array('info', 'Nothing was connected.');
			case 'form_expired':
				return array('warn', 'The form expired or was not submitted from this site; nothing was changed. Please try again.');
			case 'root':
				return array('warn', 'The root login can\'t be connected. Sign in as a user to connect.');
			case 'off':
				return array('warn', 'Company sign-in is off.');
			case 'elsewhere':
				return array('warn', 'Open this page at ' . self::h(isset($d['address']) ? $d['address'] : '') . ' first, then try again.');
			case 'password':
				return array('error', self::h(isset($d['text']) ? $d['text'] : 'The password was not right. Nothing was changed.'));
			case 'linked_other':
				return array('error', 'That ' . $name . ' account is already linked to another Benchy user. Nothing was changed.');
			case 'confirm_expired':
				return array('warn', 'That confirmation expired or doesn\'t match this sign-in. Nothing was connected. Press Connect to start again.');
			case 'user_off':
				return array('error', 'This Benchy user is turned off. Nothing was connected.');
			case 'storage':
				return array('error', 'The link could not be saved. Nothing was connected. Please try again.');
			case 'failed':
				$text = isset($d['code']) && is_string($d['code']) ? phoromatic_sso_web::text($d['code'], $name) : null;
				return array('error', $text === null ? 'Connecting didn\'t finish. Nothing was connected.' : $text . ' Nothing was connected.');
		}
		return array('info', 'Done.');
	}
	protected static function try_text($f, $name)
	{
		$d = isset($f['data']) && is_array($f['data']) ? $f['data'] : array();
		switch($f['code'])
		{
			case 'form_expired':
				return phoromatic_ui::message('warn', 'The form expired or was not submitted from this site; nothing was changed. Please try again.', '', null, true);
			case 'off':
				return phoromatic_ui::message('warn', 'Save complete settings first: Check connection and Try a sign-in use what is saved.', '', null, true);
			case 'elsewhere':
				return phoromatic_ui::message('warn', 'Open this page at ' . self::h(isset($d['address']) ? $d['address'] : '') . ' first, then try again.', '', null, true);
			case 'failed':
				$why = isset($d['reason']) && is_string($d['reason']) ? self::problem_text($d['reason']) : null;
				$code = isset($d['code']) && is_string($d['code']) ? $d['code'] : 'setup';
				$text = $why !== null && $d['reason'] !== null ? ucfirst($why) . '.' : phoromatic_sso_web::text($code, $name);
				return phoromatic_ui::message('error', '<strong>The test sign-in did not finish.</strong> ' . self::h($text === null ? '' : $text), '', null, true);
			case 'result':
				$sub = isset($d['sub']) && is_string($d['sub']) ? $d['sub'] : '(none)';
				$email = isset($d['email']) && is_string($d['email']) ? $d['email'] : '(none)';
				$ver = !empty($d['verified']) ? 'yes' : (!empty($d['verified_claim']) ? 'no' : 'not sent');
				$user = isset($d['user']) && is_string($d['user']) ? self::h($d['user']) : '';
				$verdicts = array('signin' => 'Signing in with this account would open the Benchy user <strong>' . $user . '</strong>.',
					'link' => 'The first sign-in would link this account to the Benchy user <strong>' . $user . '</strong> by email, and sign them in.');
				$why = isset($d['why']) && is_string($d['why']) ? $d['why'] : '';
				$refusals = array('email_unverified' => 'the email isn\'t verified. The person can use Connect on the Password page.', 'no_email' => 'the provider sent no email address. The person can use Connect on the Password page.',
					'email_none' => 'no Benchy user has that email. The person can sign in with a Benchy password and use Connect on the Password page.', 'email_duplicate' => 'more than one Benchy user has that email.',
					'email_user_off' => 'the Benchy user <strong>' . $user . '</strong> is turned off.', 'user_off' => 'the Benchy user <strong>' . $user . '</strong> is turned off.',
					'email_admin' => '<strong>' . $user . '</strong> is a server administrator. Server administrators link through Connect only.', 'admin_needs_connect' => '<strong>' . $user . '</strong> is a server administrator linked by email. Use Connect.',
					'email_user_linked' => '<strong>' . $user . '</strong> is already linked to another account at this provider.', 'user_gone' => 'the linked Benchy user no longer exists.');
				$kind = isset($d['kind']) && is_string($d['kind']) ? $d['kind'] : 'refused';
				$good = isset($verdicts[$kind]);
				$verdict = $good ? $verdicts[$kind] : 'This would be refused' . (isset($refusals[$why]) ? ': ' . $refusals[$why] : '.');
				return phoromatic_ui::message($good ? 'ok' : 'warn', '<strong>It works.</strong> The provider sent:<ul><li>Subject: <code>' . self::h($sub) . '</code></li><li>Email: ' . self::h($email) . '</li><li>Email verified: ' . $ver . '</li></ul><p>' . $verdict . '</p>', '', null, true);
		}
		return '';
	}

	// ---- the settings section (server settings; the root login's admin_config) ----

	public static function process_post($action, $account, $type, $actor, $detail)
	{
		// HTML for the section's message line. A change needs a server administrator, POST, the CSRF token and a same-origin request: the caller has checked all of it.
		if($action === 'check')
		{
			return self::do_check();
		}
		if($action === 'save')
		{
			return self::do_save($account, $type, $actor, $detail);
		}
		return phoromatic_ui::message('warn', 'That form isn\'t known; nothing was changed.', 'Warning:', null, true);
	}
	protected static function field($name)
	{
		return isset($_POST[$name]) && is_string($_POST[$name]) ? $_POST[$name] : '';
	}
	protected static function do_check()
	{
		$s = phoromatic_sso::complete_settings();
		if($s === null)
		{
			return phoromatic_ui::message('warn', 'Save the issuer, client ID, client secret and address first: Check connection uses what is saved.', '', null, true);
		}
		list($ok, $n, $issuer) = array_pad(phoromatic_sso::check($s), 3, null);
		if($ok)
		{
			return phoromatic_ui::message('ok', '<strong>Connected.</strong> Found the provider\'s sign-in address and ' . (int)$n . ' signing key' . ($n == 1 ? '' : 's') . '. Now try a sign-in.', '', null, true);
		}
		return phoromatic_ui::message('error', '<strong>' . self::check_text($n, $s['issuer']) . '</strong>', '', null, true);
	}
	protected static function bad($text)
	{
		return phoromatic_ui::message('error', self::h($text) . ' Nothing was changed.', 'Error:', null, true);
	}
	protected static function do_save($account, $type, $actor, $detail)
	{
		if(!phoromatic_sso::ready())
		{
			return self::bad('The server database hasn\'t been upgraded for company sign-in yet.');
		}
		if(($refused = phoromatic_auth::confirm_password(self::field('sso_password'))) !== null)
		{
			return phoromatic_ui::message('error', self::h($refused), 'Error:', null, true);
		}
		$old = phoromatic_sso::settings();
		$old = $old === null ? array('on' => false, 'button' => '', 'issuer' => '', 'client_id' => '', 'client_secret' => '', 'address' => '', 'ca_pem' => '') : $old;
		$new = $old;
		$new['address'] = rtrim(trim(self::field('sso_address')), '/');
		$new['button'] = trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', self::field('sso_button')));
		$new['issuer'] = trim(self::field('sso_issuer'));
		$new['client_id'] = trim(self::field('sso_client_id'));
		$typed_secret = self::field('sso_client_secret');
		$want_on = self::field('sso_on') === '1';
		if($new['address'] !== '' && !phoromatic_sso::address_ok($new['address']))
		{
			return self::bad('The address people use must look like https://bench.example.com or https://bench.example.com:39443.');
		}
		if(strlen($new['button']) > 40)
		{
			return self::bad('The button name is longer than 40 characters.');
		}
		if($new['issuer'] !== '' && (!phoromatic_oidc::good_url($new['issuer']) || strpos($new['issuer'], '?') !== false))
		{
			return self::bad('The issuer URL must be an https address with no user name, query or fragment.');
		}
		if(strlen($new['client_id']) > 1024 || strlen($typed_secret) > 1024)
		{
			return self::bad('The client ID or secret is too long.');
		}
		$ca_changed = false;
		if(self::field('sso_ca_remove') === '1')
		{
			$ca_changed = $new['ca_pem'] !== '';
			$new['ca_pem'] = '';
		}
		else if(trim(self::field('sso_ca_pem')) !== '')
		{
			try
			{
				$r = phoromatic_oidc::check_ca_pem(self::field('sso_ca_pem'));
			}
			catch(phoromatic_oidc_refusal $e)
			{
				return self::bad($e->getMessage());
			}
			$ca_changed = $r['pem'] !== $old['ca_pem'];
			$new['ca_pem'] = $r['pem'];
		}
		$issuer_changed = phoromatic_sso::issuer_key($new['issuer']) !== phoromatic_sso::issuer_key($old['issuer']);
		if($typed_secret !== '')
		{
			$new['client_secret'] = $typed_secret;
		}
		else if($old['client_secret'] !== '' && ($issuer_changed || $ca_changed))
		{
			// A stolen administrator session must not be able to send the saved secret to another address
			return self::bad('Type the client secret again: the issuer URL or the CA certificate changed.');
		}
		$notice = null;
		$new['on'] = false;
		if($want_on)
		{
			if(!phoromatic_sso::https())
			{
				return self::bad('Company sign-in needs HTTPS. Turn on HTTPS first and open this page over it.');
			}
			if($new['issuer'] === '' || $new['client_id'] === '' || $new['client_secret'] === '' || $new['address'] === '')
			{
				return self::bad('Fill in the address, issuer URL, client ID and client secret before turning company sign-in on.');
			}
			list($ok, $n, $spelling) = array_pad(phoromatic_sso::check($new), 3, null);
			if($ok)
			{
				$new['on'] = true;
				if(is_string($spelling) && $spelling !== $new['issuer'] && phoromatic_sso::issuer_key($spelling) === phoromatic_sso::issuer_key($new['issuer']))
				{
					$new['issuer'] = $spelling;   // the provider's own spelling (a trailing slash)
				}
			}
			else
			{
				$notice = self::check_text($n, $new['issuer']);
				if($old['on'])
				{
					// Company sign-in is on for everyone: a save that fails its check changes nothing, so people can keep signing in with what works now
					return phoromatic_ui::message('warn', '<strong>Not saved.</strong> ' . $notice . ' Company sign-in is still on with the settings it had; nothing was changed. To stop people signing in with it, use Turn off company sign-in.', '', null, true);
				}
			}
		}
		$changed = array();
		foreach(array('on', 'button', 'issuer', 'client_id', 'client_secret', 'address', 'ca_pem') as $k)
		{
			if($new[$k] !== $old[$k])
			{
				$changed[] = $k;
			}
		}
		if(($error = phoromatic_sso::save($new, $changed, $account, $type, $actor, $detail)) !== null)
		{
			return phoromatic_ui::message('error', self::h($error), 'Error:', null, true);
		}
		phoromatic_add_activity_stream_event('settings', null, 'modified');
		if($notice !== null)
		{
			return phoromatic_ui::message('warn', '<strong>Saved, but company sign-in stays off.</strong> ' . $notice, '', null, true);
		}
		return phoromatic_ui::message('ok', '<strong>Saved.</strong> ' . ($new['on'] ? 'Company sign-in is on.' : 'Company sign-in is off. Use Check connection and Try a sign-in, then tick the box to turn it on.'), '', null, true);
	}
	public static function render_section($page, $message = '')
	{
		// The caller (server_policy) puts this in try/catch(Throwable) and draws a plain Turn off form if it throws
		if(!phoromatic_auth::is_server_admin())
		{
			return '';
		}
		$action = '?' . self::h($page);
		$s = phoromatic_sso::settings();
		$saved = $s !== null;
		$s = $saved ? $s : array('on' => false, 'button' => '', 'issuer' => '', 'client_id' => '', 'client_secret' => '', 'address' => '', 'ca_pem' => '');
		$ready = phoromatic_sso::ready();
		$tls = phoromatic_tls::settings();
		$address = $s['address'];
		if($address === '' && $tls['mode'] != 'off' && !empty($tls['names']))
		{
			$address = 'https://' . phoromatic_tls::sni_name($tls) . ((int)$tls['https_port'] === 443 ? '' : ':' . (int)$tls['https_port']);
		}
		$h = '<section class="bx-card" aria-labelledby="sv-sso"><h2 id="sv-sso">Company sign-in (SSO) ' . phoromatic_ui::pill($s['on'] ? 'good' : 'neutral', $s['on'] ? 'On' : 'Off', true) . '</h2>' . $message;
		$flash = phoromatic_sso::take_flash('try');
		$name = self::h(phoromatic_sso::button_name($s));
		if($flash !== null)
		{
			$h .= self::try_text($flash, $name);
		}
		$h .= '<p>People sign in with your identity provider (OpenID Connect). Passwords keep working. Benchy contacts the provider only to check it or when someone signs in.</p>';
		if(!$ready)
		{
			return $h . phoromatic_ui::message('info', 'The server database needs its upgrade before company sign-in can be set up.', '', null, false) . '</section>';
		}
		if(!extension_loaded('curl') || !extension_loaded('openssl'))
		{
			return $h . phoromatic_ui::message('warn', 'Company sign-in needs the PHP ' . (!extension_loaded('curl') ? 'curl' : 'openssl') . ' extension, which this server doesn\'t have.', '', null, false) . '</section>';
		}
		if(($problem = phoromatic_tls::host_problem($address === '' ? null : preg_replace('~\Ahttps://~', '', $address))) !== null && $address !== '' && $s['address'] !== '')
		{
			$h .= phoromatic_ui::message('warn', 'The HTTPS names (' . self::h(implode(', ', $problem['names'])) . ') don\'t cover ' . self::h($problem['host']) . '. Update both Benchy and the provider, or people will see a certificate warning.', '', null, false);
		}
		$h .= '<form action="' . $action . '" method="post">' . write_token_in_form() . '<input type="hidden" name="sso_action" value="save" />';
		$h .= '<p>1. Register Benchy at your provider as a web app with this redirect URI:<br /><code>' . self::h($address === '' ? 'https://HOST' : $address) . '/sso.php</code></p><p>2. Fill this in:</p>';
		$h .= '<div class="bx-field"><label class="bx-label" for="sso-address">Address people use</label><input type="text" name="sso_address" id="sso-address" value="' . self::h($address) . '" size="40" aria-describedby="sso-address-help" /><p class="bx-help" id="sso-address-help">https://host or https://host:port, the same name people type in the browser.</p></div>';
		$h .= '<div class="bx-field"><label class="bx-label" for="sso-button">Button name</label><input type="text" name="sso_button" id="sso-button" value="' . self::h($s['button']) . '" size="30" maxlength="40" /></div>';
		$h .= '<div class="bx-field"><label class="bx-label" for="sso-issuer">Issuer URL</label><input type="text" name="sso_issuer" id="sso-issuer" value="' . self::h($s['issuer']) . '" size="50" /></div>';
		$h .= '<div class="bx-field"><label class="bx-label" for="sso-client">Client ID</label><input type="text" name="sso_client_id" id="sso-client" value="' . self::h($s['client_id']) . '" size="40" autocomplete="off" /></div>';
		$h .= '<div class="bx-field"><label class="bx-label" for="sso-secret">Client secret</label><input type="password" name="sso_client_secret" id="sso-secret" value="" size="40" autocomplete="new-password" aria-describedby="sso-secret-help" /><p class="bx-help" id="sso-secret-help">' .
			($s['client_secret'] !== '' ? 'Saved. Leave empty to keep it. Type it again if you change the issuer URL or the CA certificate.' : 'Not saved yet.') . '</p></div>';
		$ca = $s['ca_pem'] !== '' ? phoromatic_sso::ca_info($s['ca_pem']) : array();
		$h .= '<details class="bx-details"' . ($s['ca_pem'] !== '' || self::$ca_box_open ? ' open="open"' : '') . '><summary>Provider uses a private CA: paste its certificate (PEM)</summary><p class="bx-help">The certificate is added to the ones this server already trusts, and is used only for requests to the provider. It isn\'t used for updates, GitHub or anything else. Paste certificates only, never a private key.</p>';
		if($s['ca_pem'] !== '')
		{
			$h .= '<p>Saved:' . (empty($ca) ? ' a certificate this server can no longer read (it may have expired).' : '') . '</p>';
			foreach($ca as $c)
			{
				$h .= '<p class="bx-mono bx-wrap">' . self::h($c['subject']) . ', expires ' . self::h($c['not_after']) . ' UTC<br />SHA-256 ' . self::h(phoromatic_tls::fingerprint_display($c['sha256'])) . '</p>';
			}
			$h .= '<p class="bx-opt"><label class="bx-check"><input type="checkbox" name="sso_ca_remove" value="1" /> Remove the saved certificate</label></p>';
		}
		$h .= '<div class="bx-field"><label class="bx-label" for="sso-ca">' . ($s['ca_pem'] !== '' ? 'Replace it with' : 'Certificate') . '</label><textarea name="sso_ca_pem" id="sso-ca" rows="6" cols="64" spellcheck="false"></textarea></div></details>';
		$h .= '<p class="bx-opt"><label class="bx-check"><input type="checkbox" name="sso_on" value="1"' . ($s['on'] ? ' checked="checked"' : '') . ' /> Show the button on the login page</label></p>';
		$h .= '<div class="bx-field"><label class="bx-label" for="sso-pw">Your Benchy password</label><input type="password" name="sso_password" id="sso-pw" autocomplete="current-password" aria-describedby="sso-pw-help" /><p class="bx-help" id="sso-pw-help">Needed to save. Turning company sign-in off needs no password. Saving with the box ticked checks the connection first; if that fails, nothing is saved while company sign-in is on, and when it is off the settings are saved and it stays off.</p></div>';
		$h .= '<p><input type="submit" value="Save" class="bx-btn bx-btn--primary" /></p></form>';
		$h .= '<p>3. Check it works:</p><div class="bx-actions">';
		$h .= '<form action="' . $action . '" method="post" style="display:inline">' . write_token_in_form() . '<input type="hidden" name="sso_action" value="check" /><input type="submit" value="Check connection" class="bx-btn" /></form> ';
		$h .= '<form action="/sso.php" method="post" style="display:inline">' . write_token_in_form() . '<input type="hidden" name="action" value="try" /><input type="submit" value="Try a sign-in" class="bx-btn" /></form></div>';
		$h .= '<p class="bx-help">Both use the saved settings, whether company sign-in is on or off. Try a sign-in goes through the provider\'s whole sign-in, so it also proves the client secret and the redirect URI, but it signs nobody in and links nothing.</p>';
		if(($last = phoromatic_sso::last_problem()) !== null)
		{
			$h .= '<p>Last problem: ' . self::h(phoromatic_server::user_friendly_timedate($last['time'])) . ', ' . self::h(self::problem_text($last['reason'])) . '.</p>';
		}
		$h .= '<p><strong>Turning someone off at the provider doesn\'t turn off their Benchy password.</strong> Turn them off under Server &gt; Users too.</p>';
		if($s['on'])
		{
			$h .= '<form action="' . $action . '" method="post">' . write_token_in_form() . '<input type="hidden" name="sso_action" value="off" /><p><input type="submit" value="Turn off company sign-in" class="bx-btn" /></p></form>';
		}
		return $h . '</section>';
	}

	// ---- the Password page (Connect) and the Users page ----

	public static function connect_block()
	{
		// HTML for the Password page; '' when company sign-in is off, and for the root login. Inside try/catch(Throwable) at the caller.
		$s = phoromatic_sso::active_settings();
		if($s === null || !phoromatic_sso::https() || !isset($_SESSION['UserID']) || (isset($_SESSION['AdminLevel']) && $_SESSION['AdminLevel'] == -40))
		{
			return '';
		}
		$name = self::h(phoromatic_sso::button_name($s));
		$h = '<section class="bx-card bx-narrow" aria-labelledby="pw-sso"><h2 id="pw-sso">Company sign-in</h2>';
		if(($f = phoromatic_sso::take_flash('connect')) !== null)
		{
			list($tone, $html) = self::connect_text($f, $name);
			$h .= phoromatic_ui::message($tone, $html, '', null, true);
		}
		if(($c = phoromatic_sso::confirmation()) !== null)
		{
			// no email and no name: the provider's own identifier for the account, cut short, so the page still says who it is
			$subject = strlen($c['subject']) > 60 ? substr($c['subject'], 0, 60) . '...' : $c['subject'];
			$who = ($c['email'] !== null ? self::h($c['email']) : ($c['name'] === null ? 'account ' . self::h($subject) : 'this account')) . ($c['name'] !== null ? ' (' . self::h($c['name']) . ')' : '');
			$user = self::h(isset($_SESSION['UserName']) ? $_SESSION['UserName'] : '');
			return $h . '<p>Connect <strong>' . $who . '</strong> at ' . $name . ' to your Benchy user <strong>' . $user . '</strong>?</p><p>After this, signing in with ' . $name . ' as that account opens this Benchy user. Check that it is your account.</p>' .
				'<form action="/sso.php" method="post" style="display:inline">' . write_token_in_form() . '<input type="hidden" name="action" value="connect_confirm" /><input type="submit" value="Connect" class="bx-btn bx-btn--primary" /></form> ' .
				'<form action="/sso.php" method="post" style="display:inline">' . write_token_in_form() . '<input type="hidden" name="action" value="connect_cancel" /><input type="submit" value="Cancel" class="bx-btn" /></form></section>';
		}
		$link = phoromatic_sso::link_of($_SESSION['UserID']);
		if($link !== null && $link['Issuer'] === phoromatic_sso::issuer_key($s['issuer']))
		{
			$h .= '<p>Connected to ' . $name . ($link['Email'] !== null && $link['Email'] !== '' ? ' as ' . self::h($link['Email']) : '') . ', by ' . ($link['LinkedBy'] === 'connect' ? 'Connect' : 'email') . ', ' . self::h(substr((string)$link['LinkedOn'], 0, 10)) . '.</p>';
		}
		else
		{
			$h .= '<p>Not connected.</p>';
		}
		$host = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
		if($host !== strtolower(preg_replace('~:443\z~', '', preg_replace('~\Ahttps://~', '', $s['address']))))
		{
			return $h . '<p>To connect, open this page at <a href="' . self::h($s['address']) . '/?password">' . self::h($s['address']) . '</a> first.</p></section>';
		}
		return $h . '<p>Pressing Connect takes you to ' . $name . ' to sign in there, then shows which account it is before anything is saved.</p><form action="/sso.php" method="post">' . write_token_in_form() .
			'<input type="hidden" name="action" value="connect" /><div class="bx-field"><label class="bx-label" for="sso-pw">Your Benchy password</label><input type="password" name="password" id="sso-pw" autocomplete="current-password" /></div>' .
			'<p><input type="submit" value="Connect ' . $name . '" class="bx-btn bx-btn--primary" /></p></form></section>';
	}
	public static function users_column_wanted($links)
	{
		$s = phoromatic_sso::settings();
		return ($s !== null && $s['on']) || !empty($links);
	}
	public static function users_cell($link, $hidden)
	{
		if($link === null)
		{
			return 'Not connected';
		}
		return self::h(($link['Email'] !== null && $link['Email'] !== '' ? $link['Email'] : 'linked') . ', by ' . ($link['LinkedBy'] === 'connect' ? 'Connect' : 'email') . ', ' . substr((string)$link['LinkedOn'], 0, 10)) . '<br />' . phoromatic_server_console::form('user_sso_unlink', $hidden, 'Unlink');
	}
}

?>
