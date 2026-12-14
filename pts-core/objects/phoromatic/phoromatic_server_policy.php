<?php

/*
	Benchy
	phoromatic_server_policy.php: the server-wide sections of ?server_settings (server administrators) and ?admin_config (root): the auto-approve and phone-home policy forms, the shared download cache link and the commands that are set on the server only. (Named ...policy because phoromatic_server_settings is the page.)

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

class phoromatic_server_policy
{
	public static function process_post()
	{
		// HTML for the form's message line. A change needs a server administrator (read from the database now), POST, the CSRF token and a
		// same-origin request; it is applied before the page is drawn, so the account settings below already follow it.
		if(!phoromatic_auth::is_server_admin() || $_SERVER['REQUEST_METHOD'] != 'POST')
		{
			return '';
		}
		if(isset($_POST['sso_action']))
		{
			return self::sso_post();
		}
		if(isset($_POST['tenant_auto_approve']))
		{
			if(!is_string($_POST['tenant_auto_approve']) || !phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
			{
				return phoromatic_ui::message('warn', 'The form expired or was not submitted from this site; the auto-approve policy was not changed. Please try again.', 'Warning:', null, true);
			}
			list($actor_account, $actor_type, $actor, $actor_detail) = phoromatic_auth::audit_actor();
			if(($error = phoromatic_server::set_tenant_auto_approve_policy($_POST['tenant_auto_approve'], $actor_account, $actor_type, $actor, $actor_detail)) !== null)
			{
				return phoromatic_ui::message('error', htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'Error:', null, true);
			}
			phoromatic_add_activity_stream_event('settings', null, 'modified');
			return phoromatic_ui::message('ok', '<strong>Saved. The new auto-approve policy applies to the next system that registers.</strong>', '', null, true);
		}
		if(phoromatic_discovery::is_post())
		{
			return phoromatic_discovery::process_post();
		}
		if(isset($_POST['pts_engine']))
		{
			if(!is_string($_POST['pts_engine']) || !phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
			{
				return phoromatic_ui::message('warn', 'The form expired or was not submitted from this site; the Phoronix engine setting was not changed. Please try again.', 'Warning:', null, true);
			}
			list($actor_account, $actor_type, $actor, $actor_detail) = phoromatic_auth::audit_actor();
			if(($error = phoromatic_server::set_pts_engine_policy($_POST['pts_engine'], $actor_account, $actor_type, $actor, $actor_detail)) !== null)
			{
				return phoromatic_ui::message('error', htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'Error:', null, true);
			}
			phoromatic_add_activity_stream_event('settings', null, 'modified');
			return phoromatic_ui::message('ok', '<strong>Saved.</strong>', '', null, true);
		}
		if(!isset($_POST['client_phone_home']))
		{
			return '';
		}
		if(!is_string($_POST['client_phone_home']) || !phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
		{
			return phoromatic_ui::message('warn', 'The form expired or was not submitted from this site; the phone-home policy was not changed. Please try again.', 'Warning:', null, true);
		}
		list($actor_account, $actor_type, $actor, $actor_detail) = phoromatic_auth::audit_actor();
		if(($error = phoromatic_server::set_client_phone_home_policy($_POST['client_phone_home'], $actor_account, $actor_type, $actor, $actor_detail)) !== null)
		{
			return phoromatic_ui::message('error', htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'Error:', null, true);
		}
		phoromatic_add_activity_stream_event('settings', null, 'modified');
		return phoromatic_ui::message('ok', '<strong>Saved. Clients pick up the new policy at their next check-in.</strong>', '', null, true);
	}
	public static function render_all($page, $policy_message, $https_message)
	{
		// The six server-wide sections, in this order, for ?server_settings and (above its root-only part) ?admin_config. Each renderer keeps the
		// checks of its own form; none of them needs the page to have checked the role first, and a user who is no server administrator gets ''.
		if(!phoromatic_auth::is_server_admin())
		{
			return '';
		}
		// The line a POST left goes under the form that was posted: the announce form's, or else the two policy forms'
		$sso_posted = isset($_POST['sso_action']);
		$discovery_posted = phoromatic_discovery::is_post();
		return self::render($page, $discovery_posted || $sso_posted ? '' : $policy_message) . phoromatic_tls_web::render_section($page, $https_message) . self::sso_section($page, $sso_posted ? $policy_message : '') . phoromatic_discovery::render_section($page, $discovery_posted ? $policy_message : '') . phoromatic_native_admin::settings_section($page) . self::render_cache_link() . self::render_server_only() . phoromatic_server_update_web::render_section($page);
	}
	// ---- company sign-in (B6) ----
	// The section and its posts sit in try/catch(Throwable): a fault in the SSO classes must never stop the page, and Turn off (the one thing root needs when the
	// provider or the classes are broken) is done here with plain settings and audit calls and no SSO class at all.

	protected static function sso_post()
	{
		if(!is_string($_POST['sso_action']) || !phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
		{
			return phoromatic_ui::message('warn', 'The form expired or was not submitted from this site; the company sign-in settings were not changed. Please try again.', 'Warning:', null, true);
		}
		list($actor_account, $actor_type, $actor, $actor_detail) = phoromatic_auth::audit_actor();
		if($_POST['sso_action'] === 'off')
		{
			$error = self::sso_turn_off($actor_account, $actor_type, $actor, $actor_detail);
			return $error === null ? phoromatic_ui::message('ok', '<strong>Company sign-in is off. Passwords keep working.</strong>', '', null, true) : phoromatic_ui::message('error', phoromatic_ui::h($error), 'Error:', null, true);
		}
		try
		{
			return phoromatic_sso_web::process_post($_POST['sso_action'], $actor_account, $actor_type, $actor, $actor_detail);
		}
		catch(Throwable $e)
		{
			pts_logger::add_to_log('company sign-in settings stopped: ' . get_class($e));
			return phoromatic_ui::message('error', 'The company sign-in code failed, so nothing was changed. You can still turn company sign-in off below.', 'Error:', null, true);
		}
	}
	public static function sso_turn_off($account_id, $actor_type, $actor, $actor_detail)
	{
		// null on success, else why nothing was changed. Needs no password and no provider. Reads and writes the one `sso` setting as plain JSON; a setting that is
		// unreadable already means "off", and is replaced by a plain off. The audit row comes first in the same transaction, as every setting change does.
		$raw = phoromatic_server::read_setting('sso');
		$s = is_string($raw) ? json_decode($raw, true) : null;
		if(is_array($s) && (!isset($s['on']) || $s['on'] !== true))
		{
			return null;   // already off
		}
		$s = is_array($s) ? $s : array();
		$s['on'] = false;
		if(@phoromatic_server::$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was changed.';
		}
		if(!phoromatic_admin_audit::record($account_id, $actor_type, $actor, 'sso_settings_set', array('actor_detail' => $actor_detail, 'subject_type' => 'server_setting', 'subject_id' => 'sso', 'subject_label' => 'Company sign-in',
			'detail' => array('changed' => array('on'), 'on' => false))))
		{
			$why = phoromatic_admin_audit::last_error();
			@phoromatic_server::$db->exec('ROLLBACK');
			phoromatic_admin_audit::mirror_note('sso_settings_set rolled back, nothing changed: ' . $why);
			return 'The change could not be recorded in the audit log (' . $why . '); nothing was changed.';
		}
		$text = json_encode($s);
		phoromatic_server::save_setting('sso', $text);
		if(phoromatic_server::read_setting('sso') !== $text)
		{
			@phoromatic_server::$db->exec('ROLLBACK');
			phoromatic_admin_audit::mirror_note('sso_settings_set rolled back, nothing changed: the settings file could not be written');
			return 'The setting could not be saved (the server could not write its settings file); nothing was changed.';
		}
		if(@phoromatic_server::$db->exec('COMMIT') === false)
		{
			phoromatic_server::save_setting('sso', is_string($raw) ? $raw : json_encode(array('on' => false)));
			@phoromatic_server::$db->exec('ROLLBACK');
			return 'The change could not be recorded in the audit log; the setting was left as it was.';
		}
		return null;
	}
	protected static function sso_section($page, $message)
	{
		try
		{
			return phoromatic_sso_web::render_section($page, $message);
		}
		catch(Throwable $e)
		{
			pts_logger::add_to_log('company sign-in section stopped: ' . get_class($e));
			return '<section class="bx-card" aria-labelledby="sv-sso"><h2 id="sv-sso">Company sign-in (SSO)</h2>' . $message .
				'<p>This section can\'t be shown right now. Passwords keep working. If company sign-in is on and causing trouble, turn it off here.</p>' .
				'<form action="?' . htmlspecialchars($page, ENT_QUOTES) . '" method="post">' . write_token_in_form() . '<input type="hidden" name="sso_action" value="off" /><p><input type="submit" value="Turn off company sign-in" class="bx-btn" /></p></form></section>';
		}
	}
	public static function render($page, $message)
	{
		if(!phoromatic_auth::is_server_admin())
		{
			return '';
		}
		$forbidden = phoromatic_server::client_phone_home_forbidden();
		$auto_forbidden = phoromatic_server::tenant_auto_approve_forbidden();
		// The line a POST left goes under the form that was posted
		$message_auto = isset($_POST['tenant_auto_approve']) ? $message : '';
		$message = isset($_POST['tenant_auto_approve']) ? '' : $message;
		$message_pts = isset($_POST['pts_engine']) ? $message : '';
		$message = isset($_POST['pts_engine']) ? '' : $message;
		$pts = phoromatic_server::pts_engine_offered();
		$action = htmlspecialchars($page, ENT_QUOTES);
		return '<form name="tenant_auto_approve_form" id="tenant_auto_approve_form" action="?' . $action . '" method="post">' . write_token_in_form() . '
<section class="bx-card" aria-labelledby="sv-auto"><h2 id="sv-auto">New systems, all accounts</h2>' . $message_auto . '
				<p class="bx-opt"><label class="bx-check"><input type="radio" name="tenant_auto_approve" value="forbidden"' . ($auto_forbidden ? ' checked="checked"' : '') . ' /> Every new system waits for approval (default)</label></p>
				<p class="bx-opt"><label class="bx-check"><input type="radio" name="tenant_auto_approve" value="allowed"' . ($auto_forbidden ? '' : ' checked="checked"') . ' /> Each account decides</label></p>
				<p>Choosing &quot;waits for approval&quot; also switches off every account\'s own auto-approve. Systems enrolled with a code are always approved.</p>
				<p><input type="submit" value="Save" class="bx-btn bx-btn--primary" /></p>
				</section></form>
				<section class="bx-card" aria-labelledby="sv-oab"><form name="client_phone_home_form" id="client_phone_home_form" action="?' . $action . '" method="post">' . write_token_in_form() . '
<h2 id="sv-oab">Contact with OpenBenchmarking.org</h2>' . $message . '
				<p class="bx-opt"><label class="bx-check"><input type="radio" name="client_phone_home" value="forbidden"' . ($forbidden ? ' checked="checked"' : '') . ' /> Clients never contact OpenBenchmarking.org (default)</label></p>
				<p class="bx-opt"><label class="bx-check"><input type="radio" name="client_phone_home" value="client_choice"' . ($forbidden ? '' : ' checked="checked"') . ' /> Each client decides</label></p>
				<p>Covers usage reports, OpenBenchmarking system IDs, automatic comparisons and automatic uploads, for local runs too. With &quot;each client decides&quot; a client follows its own NoPhoneHome setting, which is on unless set to FALSE. Clients pick up a change at their next check-in.</p>
				<p><input type="submit" value="Save" class="bx-btn bx-btn--primary" /></p>
				</form></section>
				<section class="bx-card" aria-labelledby="sv-pts"><form name="pts_engine_form" id="pts_engine_form" action="?' . $action . '" method="post">' . write_token_in_form() . '
<h2 id="sv-pts">Phoronix (PHP) engine</h2>' . $message_pts . '
				<p class="bx-opt"><label class="bx-check"><input type="radio" name="pts_engine" value="hidden"' . ($pts ? '' : ' checked="checked"') . ' /> Only where it is already in use (default)</label></p>
				<p class="bx-opt"><label class="bx-check"><input type="radio" name="pts_engine" value="offered"' . ($pts ? ' checked="checked"' : '') . ' /> Offer it for new work too</label></p>
				<p>By default, Phoronix tests and suites are offered only for schedules and suites that already hold them, and a system can be switched back to the Phoronix engine only if the Phoronix client has run on it. Nothing that already runs is changed.</p>
				<p><input type="submit" value="Save" class="bx-btn bx-btn--primary" /></p>
				</form></section>';
	}
	public static function render_cache_link()
	{
		return '<section class="bx-card" aria-labelledby="sv-cache"><h2 id="sv-cache">Shared download cache</h2><p>Add files on the <a href="?caches">Download cache</a> page.</p></section>';
	}
	public static function render_server_only()
	{
		return '<section class="bx-card" aria-labelledby="sv-only"><h2 id="sv-only">Set on the server only</h2><p>Run these on the server as the service user.</p>
<p>Accounts: <code>benchy server-account-create --user NAME</code><br />
Welcome message: <code>benchy server-registration closed --message TEXT</code><br />
Server administrators: <code>benchy server-admin-list</code>, <code>server-admin-grant</code>, <code>server-admin-revoke</code><br />
Server audit: entries go to <code>phoromatic-server-audit.log</code></p></section>';
	}
}

?>
