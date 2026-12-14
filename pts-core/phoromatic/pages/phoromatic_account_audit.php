<?php

/*
	Benchy
	phoromatic_account_audit.php: the account audit page (?account_audit). Read-only: account administrators (levels 1-2) see what was
	changed in their own account, newest first, 50 a page. The account is always the session's; nothing from the request picks rows.
	Audit fields can carry text a client or user supplied, so every column is escaped, and a link is built only from a row looked up
	in this account (never from the audit text).

	This program is free software; you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation; either version 3 of the License, or
	(at your option) any later version.
*/

class phoromatic_account_audit implements pts_webui_interface
{
	const PER_PAGE = 50;

	public static function page_title()
	{
		return 'Audit log';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	protected static function labels()
	{
		// Plain-English names for the recorded actions; an action that isn't here shows as it is recorded
		return array(
			'system_delete' => 'System deleted', 'system_delete_cleanup_failed' => 'System deleted, cleanup incomplete', 'system_restore' => 'System restored', 'system_adopt' => 'System adopted',
			'system_register_new' => 'System registered', 'system_adopt_refused' => 'System adoption refused', 'client_phone_home_set' => 'Phone-home policy changed (server)', 'pts_engine_set' => 'Phoronix engine setting changed (server)',
			'https_cert_upload' => 'HTTPS certificate uploaded (server)', 'https_mode_change' => 'HTTPS mode changed (server)', 'discovery_announce_change' => 'Discovery announcement changed (server)',
			'bench_create' => 'Bench created', 'bench_retire' => 'Bench retired', 'bench_demote' => 'Bench demoted', 'bench_member_add' => 'System added to a bench',
			'bench_token_create' => 'Bench token created', 'bench_token_revoke' => 'Bench token revoked', 'bench_cli_auth_failed' => 'Bench sign-in failed',
			'result_reassign' => 'Result moved to another bench', 'ticket_rerun_request' => 'Benchmark re-run requested', 'component_create' => 'Component added', 'component_edit' => 'Component changed',
			'component_retire' => 'Component retired', 'session_start' => 'Bench session started', 'session_end' => 'Bench session ended', 'bench_drift_ack' => 'Hardware change acknowledged',
			'bench_drift_detected' => 'Hardware change detected', 'bench_drift_cleared' => 'Hardware change cleared', 'bench_constant_changed' => 'Bench constant changed',
			'bench_constant_restored' => 'Bench constant restored', 'bench_part_double_booked' => 'Bench part double-booked',
			'agent_code_create' => 'Enrollment code created', 'agent_code_revoke' => 'Enrollment code revoked', 'agent_enrolled' => 'Native agent enrolled', 'agent_enroll_failed' => 'Native agent enrollment failed',
			'agent_enrol_failed' => 'Native agent enrollment failed', 'agent_auth_failed' => 'Native agent sign-in failed', 'agent_failures_capped' => 'Failed agent attempts capped',
			'join_codes_paused' => 'Enrollment codes paused', 'agent_token_revoke' => 'Native agent token revoked', 'agent_machine_mismatch' => 'Native agent on a different machine',
			'v2_allow_http_set' => 'Plain-HTTP agent setting changed (server)', 'agent_policy_set' => 'Agent policy changed', 'v2_mirrors_set' => 'Agent mirrors changed (server)',
			'native_test_add' => 'Native test added', 'native_test_remove' => 'Native test removed', 'native_test_version_set' => 'Native test version pinned', 'native_suite_created' => 'Native suite created',
			'native_suite_changed' => 'Native suite changed', 'native_suite_deleted' => 'Native suite deleted', 'native_suite_elevation_confirmed' => 'Suite\'s administrator tests confirmed',
			'admin_schedule_changed' => 'Schedule changed (administrator tests)', 'web_login_failed' => 'Sign-in failed', 'tenant_auto_approve_set' => 'Auto-approve policy changed (server)',
			'v1_account_unknown' => 'Unknown account used by a client', 'claim_refused' => 'System claim refused', 'feed_denied' => 'Results feed refused',
			'account_setting_set' => 'Account setting changed', 'account_env_set' => 'Test options for every run changed', 'client_script_set' => 'Client update script changed',
			'member_level_changed' => 'Member\'s level changed', 'user_created' => 'User created', 'member_added' => 'Member added', 'member_removed' => 'Member removed',
			'server_admin_joined_tenant' => 'Server administrator joined', 'server_admin_left_tenant' => 'Server administrator left', 'user_disabled' => 'User turned off',
			'user_enabled' => 'User turned on', 'user_password_reset' => 'Password reset', 'sso_settings_set' => 'Company sign-in settings changed (server)', 'loop_marked' => 'Loop marked Without or With', 'loop_cancelled' => 'Loop canceled'
		);
	}
	protected static function subject_href($row, &$cache)
	{
		// A link only for a system, bench or schedule that exists in THIS account; the id comes from the row but the row must match
		$type = isset($row['SubjectType']) ? $row['SubjectType'] : '';
		$id = isset($row['SubjectID']) ? (string)$row['SubjectID'] : '';
		if($id === '' || !in_array($type, array('system', 'bench', 'schedule'), true))
		{
			return null;
		}
		$key = $type . "\n" . $id;
		if(!array_key_exists($key, $cache))
		{
			$href = null;
			if($type == 'system')
			{
				$sql = 'SELECT SystemID AS id FROM phoromatic_systems WHERE AccountID = :a AND SystemID = :id AND DeletedOn IS NULL';
			}
			else if($type == 'bench' && ctype_digit($id))
			{
				$sql = 'SELECT BenchID AS id FROM phoromatic_benches WHERE AccountID = :a AND BenchID = :id';
			}
			else if($type == 'schedule' && ctype_digit($id))
			{
				$sql = 'SELECT ScheduleID AS id FROM phoromatic_schedules WHERE AccountID = :a AND ScheduleID = :id';
			}
			else
			{
				$sql = null;
			}
			if($sql !== null && ($stmt = @phoromatic_server::$db->prepare($sql)) !== false)
			{
				$stmt->bindValue(':a', $_SESSION['AccountID']);
				if($type == 'system')
				{
					$stmt->bindValue(':id', $id);
				}
				else
				{
					$stmt->bindValue(':id', (int)$id, SQLITE3_INTEGER);
				}
				$result = $stmt->execute();
				$found = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
				if($found)
				{
					$href = $type == 'system' ? '?systems/' . urlencode($id) : ($type == 'bench' ? '?benches/' . (int)$id : '?schedules/' . (int)$id);
				}
			}
			$cache[$key] = $href;
		}
		return $cache[$key];
	}
	public static function render_page_process($PATH)
	{
		$h = function($t) { return phoromatic_ui::h($t); };
		echo phoromatic_webui_header_logged_in();

		if(!phoromatic_system_admin::admin_allowed())
		{
			echo phoromatic_webui_bare('<div class="bx-pagehead"><div><h1 class="bx-title">Audit log</h1></div></div><div class="bx-empty"><p class="bx-empty__title">This page is for account administrators.</p><p>Group Administrators and Administrators can see what was changed in this account.</p></div>');
			echo phoromatic_webui_footer();
			return;
		}

		$account = $_SESSION['AccountID'];
		$total = phoromatic_admin_audit::count_for_account($account);
		$pages = max(1, (int)ceil($total / self::PER_PAGE));
		$page = isset($PATH[0]) && is_string($PATH[0]) && ctype_digit($PATH[0]) ? min($pages, max(1, (int)substr($PATH[0], 0, 9))) : 1;
		$labels = self::labels();
		$cache = array();

		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Audit log</h1><p class="bx-lede">What was changed in this account, newest first. Rows cannot be changed or removed. ' . (int)$total . ' row' . ($total == 1 ? '' : 's') . '.</p></div></div>';

		if($total == 0)
		{
			$main .= '<div class="bx-empty"><p class="bx-empty__title">Nothing recorded yet</p><p>Changes to systems, benches, suites, schedules, members and account settings appear here.</p></div>';
		}
		else
		{
			$main .= '<section class="bx-card bx-card--flush" aria-labelledby="al-h"><h2 class="bx-vh" id="al-h">Audit log, page ' . $page . '</h2><div class="bx-table-wrap" role="region" aria-labelledby="al-h" tabindex="0"><table class="bx-table"><thead><tr><th>When</th><th>Who</th><th>What</th><th>About</th><th>Detail</th><th>Source IP</th></tr></thead><tbody>';
			foreach(phoromatic_admin_audit::page_for_account($account, ($page - 1) * self::PER_PAGE, self::PER_PAGE) as $row)
			{
				$ts = strtotime((string)$row['EventTime']);
				$when = $ts === false ? $h($row['EventTime']) : '<time class="bx-age" datetime="' . date('Y-m-d\TH:i:s', $ts) . '" title="' . $h($row['EventTime']) . '">' . ($ts > time() - 60 ? 'just now' : $h(phoromatic_status::age_text(time() - $ts)) . ' ago') . '</time>';
				$who = $h(trim($row['ActorType'] . ' ' . $row['Actor'])) . (trim((string)$row['ActorDetail']) !== '' ? '<br /><span class="bx-muted">' . $h($row['ActorDetail']) . '</span>' : '');
				$action = (string)$row['Action'];
				$what = (isset($labels[$action]) ? $h($labels[$action]) . '<br /><span class="bx-mono bx-muted">' . $h($action) . '</span>' : '<span class="bx-mono">' . $h($action) . '</span>');
				$about_text = trim($h($row['SubjectType']) . ' ' . $h($row['SubjectLabel']));
				$href = self::subject_href($row, $cache);
				if($href !== null && trim((string)$row['SubjectLabel']) !== '')
				{
					$about_text = $h($row['SubjectType']) . ' <a href="' . $h($href) . '">' . $h($row['SubjectLabel']) . '</a>';
				}
				else if($href !== null)
				{
					$about_text = $h($row['SubjectType']) . ' <a href="' . $h($href) . '">' . $h($row['SubjectID']) . '</a>';
				}
				$about = $about_text . ((string)$row['SubjectID'] !== '' ? '<br /><span class="bx-mono bx-muted">' . $h($row['SubjectID']) . '</span>' : '');
				$lines = phoromatic_admin_audit::detail_lines((string)$row['Detail'], 300);
				$detail = '';
				if(!empty($lines))
				{
					$detail = '<details class="bx-audit-detail"><summary>' . count($lines) . ' field' . (count($lines) == 1 ? '' : 's') . '</summary><dl>';
					foreach($lines as $line)
					{
						list($k, $full, $short, $was_cut) = $line;
						$detail .= ($k !== '' ? '<dt>' . $h($k) . '</dt>' : '') . '<dd>' . $h($short) . ($was_cut ? '&hellip; <details><summary>Show all</summary>' . $h($full) . '</details>' : '') . '</dd>';
					}
					$detail .= '</dl></details>';
				}
				if(!phoromatic_admin_audit::ip_visible_on_account_page($row))
				{
					$ip = '<span class="bx-muted">not shown here</span>';
				}
				else
				{
					$ip = trim((string)$row['SourceIP']) !== '' ? '<span class="bx-mono">' . $h($row['SourceIP']) . '</span>' : '<span class="bx-muted">&mdash;</span>';
				}
				$main .= '<tr><td>' . $when . '</td><td>' . $who . '</td><td>' . $what . '</td><td>' . $about . '</td><td>' . $detail . '</td><td>' . $ip . '</td></tr>';
			}
			$main .= '</tbody></table></div></section>';
			$main .= '<nav class="bx-pager" aria-label="Pages">' . ($page > 1 ? '<a href="?account_audit/' . ($page - 1) . '" rel="prev">Newer</a> ' : '') . '<span>Page ' . $page . ' of ' . $pages . '</span>' . ($page < $pages ? ' <a href="?account_audit/' . ($page + 1) . '" rel="next">Older</a>' : '') . '</nav>';
		}

		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
}

?>
