<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2008 - 2022, Phoronix Media
	Copyright (C) 2008 - 2022, Michael Larabel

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


class phoromatic_systems implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Systems';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	protected static function delete_allowed()
	{
		// AdminLevel 1 or 2, read from the database now (also what adopting a system needs)
		return phoromatic_system_admin::admin_allowed();
	}
	// Text that was stored already escaped (pts_strings::sanitize) shown as text or inside a textarea: entities are kept, anything raw is
	// escaped. Quotes stay as typed (they only matter inside an attribute).
	protected static function text($value)
	{
		return htmlspecialchars((string)$value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
	}
	protected static function h($value)
	{
		return phoromatic_ui::h($value);
	}
	// The Engine column of the systems list (engine self-update, U1): the engine a native agent reported, what the server holds if it is
	// newer, and a word when the server has withdrawn that version; a PTS client shows its client version. Escaped HTML.
	protected static function engine_html($row)
	{
		static $held = false;
		$v = phoromatic_catalog_sched::engine_version($row);
		if($v === null)
		{
			return '<span class="bx-mono">' . self::h(isset($row['ClientVersion']) ? $row['ClientVersion'] : '') . '</span>';
		}
		if($held === false)
		{
			$held = phoromatic_engine_store::current();
		}
		$html = '<span class="bx-mono">' . self::h($v) . '</span>';
		if($held !== null && phoromatic_engine_store::compare($v, $held['version']) < 0)
		{
			$html .= '<br /><span class="bx-muted">' . self::h($held['version']) . ' available</span>';
		}
		if($held !== null && in_array($v, array_column($held['revoked'], 'version'), true))
		{
			$html .= ' ' . phoromatic_ui::pill('bad', 'withdrawn', true);
		}
		return $html;
	}
	protected static function bench_badge($system_id, $bench_id)
	{
		// The bench of a bench system in the systems lists: the bench, the component under test and its hold state ('' for other systems)
		if($bench_id === null || !($bench = phoromatic_bench::bench($_SESSION['AccountID'], $bench_id)))
		{
			return '';
		}
		$open = phoromatic_bench::open_session($_SESSION['AccountID'], $bench_id);
		$state = '';
		$sys = phoromatic_server::get_system_details($_SESSION['AccountID'], $system_id);
		$drift = $sys ? phoromatic_bench::drift_state($sys['BenchDrift']) : null;
		if(!$open)
		{
			$state = phoromatic_ui::pill('warn', 'on hold: needs a component', true);
		}
		else if($drift && $drift['kind'] == 'awaiting')
		{
			$state = phoromatic_ui::pill('warn', 'on hold: awaiting swap', true);
		}
		else if($drift && $drift['kind'] == 'drift')
		{
			$state = phoromatic_ui::pill('bad', 'on hold: ' . phoromatic_bench::h(phoromatic_bench::class_names_text($open['Classes'])) . ' changed', true);
		}
		else if($drift && $drift['kind'] == 'notice')
		{
			$state = phoromatic_ui::pill('info', 'notice: constant part changed', true);
		}
		return '<br /><span class="bx-muted">Bench</span> <a href="?benches/' . (int)$bench['BenchID'] . '">' . phoromatic_bench::h($bench['Title']) . '</a>' . ($open ? ' <span class="bx-muted">&middot; ' . phoromatic_bench::h($open['Label']) . ' (S' . (int)$open['SessionID'] . ')</span>' : '') . ($state !== '' ? '<br />' . $state : '');
	}
	protected static function bench_card($row, $can_promote)
	{
		// Top of a system page: the compact component card of a bench system, or "Promote to bench" / "Add to bench" for administrators
		if($row['BenchID'] !== null && ($bench = phoromatic_bench::bench($_SESSION['AccountID'], $row['BenchID'])))
		{
			$open = phoromatic_bench::open_session($_SESSION['AccountID'], $bench['BenchID']);
			$drift = phoromatic_bench::drift_state($row['BenchDrift']);
			$html = '<section class="bx-card" aria-labelledby="bench-h"><div class="bx-card__head"><h2 class="bx-h2" id="bench-h">Bench <a href="?benches/' . (int)$bench['BenchID'] . '">' . phoromatic_bench::h($bench['Title']) . '</a> <small class="bx-sub">B' . (int)$bench['BenchID'] . '</small></h2></div><p>' .
				($open ? 'Component under test: <strong>' . phoromatic_bench::h($open['Label']) . '</strong> (' . phoromatic_bench::h(implode(' + ', $open['Classes'])) . ') &middot; session S' . (int)$open['SessionID'] . ' since ' . phoromatic_bench::h($open['StartedOn']) : phoromatic_ui::pill('warn', 'On hold', true) . ' <strong>No component declared: tests are on hold.</strong>') . '</p>';
			if($drift && $drift['kind'] == 'awaiting')
			{
				$html .= '<p>' . phoromatic_ui::pill('warn', 'On hold', true) . ' <strong>Waiting for the swap: tests are on hold until the new part is detected.</strong></p>';
			}
			else if($drift && $drift['kind'] == 'drift')
			{
				$html .= '<p>' . phoromatic_ui::pill('bad', 'Drift hold', true) . ' <strong>Hardware changed since the baseline: tests are on hold.</strong> <a href="?benches/' . (int)$bench['BenchID'] . '/ack/' . phoromatic_bench::h($row['SystemID']) . '">Review&hellip;</a></p>';
			}
			else if($drift && $drift['kind'] == 'notice')
			{
				$html .= '<p>' . phoromatic_ui::pill('info', 'Notice', true) . ' Notice: a constant part changed since the baseline; tests keep running and results are marked. <a href="?benches/' . (int)$bench['BenchID'] . '">Open the bench</a></p>';
			}
			return $html . '</section>';
		}
		if($can_promote && in_array((int)$row['State'], array(0, 1), true) && ($row['AdoptionCandidate'] === null || $row['AdoptionCandidate'] === ''))
		{
			return '<p class="bx-muted-line"><a href="?benches/promote/' . phoromatic_bench::h($row['SystemID']) . '">Promote to bench&hellip;</a>' . ((int)$row['State'] === 1 ? ' &middot; <a href="?benches/add/' . phoromatic_bench::h($row['SystemID']) . '">Add to bench&hellip;</a>' : '') . '</p>';
		}
		return '';
	}
	// A system property value as safe text. The properties of a native system are nested more deeply than a PTS client's, so anything
	// that is not a plain value is shown as its JSON (cut short) rather than handed to htmlspecialchars as an array.
	protected static function property_text($value)
	{
		if(is_array($value))
		{
			$value = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
			$value = is_string($value) && strlen($value) > 300 ? substr($value, 0, 300) . '...' : $value;
		}
		return htmlspecialchars(is_scalar($value) ? (string)$value : '', ENT_QUOTES | ENT_SUBSTITUTE);
	}
	protected static function escape_array($array)
	{
		// Values reported by the client (hardware, software) are untrusted
		$ret = array();
		foreach((array)$array as $k => $v)
		{
			$ret[is_string($k) ? htmlspecialchars($k) : $k] = is_array($v) ? self::escape_array($v) : htmlspecialchars((string)$v);
		}
		return $ret;
	}
	protected static function tombstone_page($row, $can_restore)
	{
		// A deleted system: read-only summary, its results (they keep the old name) and, for AdminLevel 1-2, Restore
		$h_id = self::h($row['SystemID']);
		$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?systems">Systems</a><span aria-current="page">' . self::h($row['Title']) . '</span></nav>';
		$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">' . self::h($row['Title']) . ' <small>(deleted)</small></h1><p class="bx-lede">System ID <strong>' . $h_id . '</strong> was deleted on ' . self::h($row['DeletedOn']) . ' by ' . self::h($row['DeletedBy']) . '. Its test results are kept.</p></div>';
		if($can_restore)
		{
			$main .= '<div class="bx-actions"><form action="?systems/' . $h_id . '" method="post"><input type="hidden" name="restore_system" value="1" />' . write_token_in_form() . '<input type="submit" value="Restore this system (as Disabled)" class="bx-btn bx-btn--primary" /></form></div>';
		}
		$main .= '</div>';
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, PPRID, UploadTime FROM phoromatic_results WHERE AccountID = :account_id AND SystemID = :system_id ORDER BY UploadTime DESC LIMIT 21');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$stmt->bindValue(':system_id', $row['SystemID']);
		$result = $stmt->execute();
		$items = '';
		while($result && $r = $result->fetchArray(SQLITE3_ASSOC))
		{
			$items .= self::result_row($r);
		}
		if($items != '')
		{
			$main .= '<section class="bx-card bx-card--flush" aria-labelledby="res-h"><div class="bx-card__head"><h2 class="bx-h2" id="res-h">Recent test results</h2></div>' . self::results_table($items) . '</section>';
		}
		return $main;
	}
	protected static function results_table($rows_html)
	{
		return '<div class="bx-table-wrap" role="region" aria-labelledby="res-h" tabindex="0"><table class="bx-table"><thead><tr><th>Result</th><th>System</th><th>Uploaded</th></tr></thead><tbody>' . $rows_html . '</tbody></table></div>';
	}
	protected static function result_row($r)
	{
		$t = strtotime((string)$r['UploadTime']);
		return '<tr><td class="bx-trunc"><a href="?result/' . self::h($r['PPRID']) . '">' . phoromatic_task_html($r['Title']) . '</a></td><td>' . self::h(phoromatic_server::system_id_to_name($r['SystemID'])) . '</td><td>' . phoromatic_ui::age($t === false ? null : max(0, time() - $t)) . '</td></tr>';
	}
	// A system's page: head with its status, then cards (doing now, bench, results, schedules, warnings, controls, native engine, variables,
	// components, sensors, client log, installs) and the System facts beside them. $row is the system's own row of this account.
	protected static function detail_page($row, $PATH, $can_admin)
	{
		$a = $_SESSION['AccountID'];
		$now = time();
		$sid = $row['SystemID'];
		$h_id = self::h($sid);
		$viewer = PHOROMATIC_USER_IS_VIEWER;
		$cand = false;
		if($row['AdoptionCandidate'] !== null && $row['AdoptionCandidate'] !== '')
		{
			$stmt = phoromatic_server::$db->prepare('SELECT Title, LastCommunication FROM phoromatic_systems WHERE AccountID = :account_id AND SystemID = :system_id AND DeletedOn IS NULL AND AdoptionCandidate IS NULL');
			$stmt->bindValue(':account_id', $a);
			$stmt->bindValue(':system_id', $row['AdoptionCandidate']);
			$cand_result = $stmt->execute();
			$cand = $cand_result ? $cand_result->fetchArray(SQLITE3_ASSOC) : false;
			$row['CandidateTitle'] = $cand ? $cand['Title'] : null;
		}
		$st = (int)$row['State'] >= 0 ? phoromatic_status::system($a, $row, $now) : null;
		$pills = '';
		if($st !== null)
		{
			$pills = phoromatic_ui::pill($st['tone'], $st['state'] === 'other' ? phoromatic_task_html($st['label']) : self::h($st['label']), false, $st['state'] === 'other');
			foreach($st['flags'] as $f)
			{
				$pills .= ' ' . phoromatic_ui::pill($f['tone'], self::h($f['label']), true);
			}
		}
		else
		{
			$pills = phoromatic_ui::pill('na', 'Disabled');
		}
		$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?systems">Systems</a><span aria-current="page">' . self::h($row['Title']) . '</span></nav>';
		$actions = '';
		if(!$viewer)
		{
			$actions .= '<a class="bx-btn" href="?systems/' . $h_id . '/edit">Edit Task &amp; Enable/Disable System</a>';
			if($can_admin)
			{
				$actions .= (int)$row['State'] == -1 ? ' <a class="bx-btn" href="?systems/' . $h_id . '/delete">Delete System</a>' : ' <span class="bx-help">To delete this system, disable it first.</span>';
			}
		}
		$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">' . self::h($row['Title']) . ' ' . $pills . ($st !== null ? ' ' . phoromatic_ui::age($st['age_seconds'], $st['late'], $now) : '') . '</h1><p class="bx-lede"><em>' . ($row['Description'] != null ? self::text($row['Description']) : 'No system description.') . '</em></p></div>' . ($actions !== '' ? '<div class="bx-actions">' . $actions . '</div>' : '') . '</div>';

		if(phoromatic_server::system_check_if_down($a, $sid, $row['LastCommunication'], $row['CurrentTask']))
		{
			$main .= phoromatic_ui::message('warn', 'This system appears to be offline or inactive and there are pending tests scheduled to be run on this system that have yet to be completed. This system has not communicated with the Phoromatic Server in ' . pts_strings::format_time(($now - strtotime($row['LastCommunication'])), 'SECONDS', true, 60) . '.', '', null, false);
		}
		if(!$viewer && $row['AdoptionCandidate'] !== null && $row['AdoptionCandidate'] !== '')
		{
			// Still waiting for the adoption decision (also reachable for a disabled row)
			$main .= phoromatic_ui::message('warn', '<strong>This system reports the same MAC address as ' . ($cand ? self::h($cand['Title']) . ' (' . self::h($row['AdoptionCandidate']) . ')' : 'a system that no longer exists') . '.</strong> Is it the same machine reinstalled, or a different one? ' .
				phoromatic_system_admin::adoption_buttons($row['SystemID'], $row['NetworkMAC'], $cand ? $cand['Title'] : null, $cand ? $cand['LastCommunication'] : null), '', null, false);
		}

		// ---- main column
		$col = self::bench_card($row, $can_admin);

		$col .= '<section class="bx-card" aria-labelledby="now-h"><div class="bx-card__head"><h2 class="bx-h2" id="now-h">Doing now</h2></div>';
		$link = '';
		if(!empty($row['CurrentProcessSchedule']))
		{
			$link = '<p class="bx-muted-line">Schedule: <a href="/?schedules/' . (int)$row['CurrentProcessSchedule'] . '">' . phoromatic_task_html(phoromatic_server::schedule_id_to_name((int)$row['CurrentProcessSchedule'])) . '</a></p>';
		}
		else if(!empty($row['CurrentProcessTicket']))
		{
			$link = '<p class="bx-muted-line">Benchmark: <a href="/?benchmark/' . (int)$row['CurrentProcessTicket'] . '">' . phoromatic_task_html(phoromatic_server::ticket_id_to_name((int)$row['CurrentProcessTicket'])) . '</a></p>';
		}
		$col .= '<p><strong>' . phoromatic_task_html($row['CurrentTask']) . '</strong></p>';
		if($st !== null && $st['state'] === 'running')
		{
			$pct = phoromatic_status::clamp_percent($row['TaskPercentComplete']);
			$left = phoromatic_server::estimated_time_remaining_string($row['EstimatedTimeForTask'], $row['LastCommunication']);
			$col .= '<div class="bx-progress" role="progressbar" aria-label="Task progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $pct . '"><span style="width: ' . $pct . '%"></span></div><p class="bx-muted-line">' . $pct . '% done' . ($left !== null ? ' &middot; ' . self::h($left) : '') . '</p>';
		}
		$col .= $link . '</section>';

		// recent results
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, ScheduleID, PPRID, UploadTime FROM phoromatic_results WHERE AccountID = :account_id AND SystemID = :system_id ORDER BY UploadTime DESC LIMIT 21');
		$stmt->bindValue(':account_id', $a);
		$stmt->bindValue(':system_id', $sid);
		$rs = $stmt->execute();
		$rows = '';
		while($rs && $r = $rs->fetchArray(SQLITE3_ASSOC))
		{
			$rows .= self::result_row($r);
		}
		if($rows !== '')
		{
			$col .= '<section class="bx-card bx-card--flush" aria-labelledby="res-h"><div class="bx-card__head"><h2 class="bx-h2" id="res-h">Recent test results</h2><a href="?results">All results</a></div>' . self::results_table($rows) . '</section>';
		}

		// schedules and groups
		$groups = array();
		foreach($row['Groups'] != null ? explode('#', $row['Groups']) : array() as $g)
		{
			if($g !== '')
			{
				$groups[] = self::text($g);
			}
		}
		$schedules = phoromatic_server::schedules_that_run_on_system($a, $sid);
		if(!empty($groups) || !empty($schedules))
		{
			$col .= '<section class="bx-card" aria-labelledby="sch-h"><div class="bx-card__head"><h2 class="bx-h2" id="sch-h">Schedules</h2></div>';
			$col .= '<p>' . (!empty($groups) ? 'This system belongs to the following groups: <strong>' . implode(', ', $groups) . '</strong>.' : 'This system does not currently belong to any groups.') . ' Manage groups via the <a href="?systems">systems page</a>.</p>';
			if(!empty($schedules))
			{
				$col .= '<ul class="bx-linklist">';
				foreach($schedules as $sch)
				{
					$group_count = empty($sch['RunTargetGroups']) ? 0 : count(explode(',', $sch['RunTargetGroups']));
					$col .= '<li><a href="?schedules/' . (int)$sch['ScheduleID'] . '">' . phoromatic_task_html($sch['Title']) . '</a><span class="bx-muted">' . pts_strings::plural_handler(count(phoromatic_server::systems_associated_with_schedule($a, $sch['ScheduleID'])), 'System') . ' &middot; ' . pts_strings::plural_handler($group_count, 'Group') . ' &middot; ' . pts_strings::plural_handler(phoromatic_results_for_schedule($sch['ScheduleID']), 'Result') . '</span><span class="bx-list__end">' . phoromatic_schedule_activeon_string($sch['ActiveOn'], $sch['RunAt']) . '</span></li>';
				}
				$col .= '</ul>';
			}
			$col .= '</section>';
		}

		// warnings and errors
		$stmt = phoromatic_server::$db->prepare('SELECT ErrorMessage, UploadTime, SystemID, TestIdentifier FROM phoromatic_system_client_errors WHERE AccountID = :account_id AND SystemID = :system_id AND UploadTime >= date(\'now\', \'-14 day\') ORDER BY UploadTime DESC LIMIT 300');
		$stmt->bindValue(':account_id', $a);
		$stmt->bindValue(':system_id', $sid);
		$er = $stmt->execute();
		$lines = '';
		while($er && $e = $er->fetchArray(SQLITE3_ASSOC))
		{
			$lines .= '[' . phoromatic_task_html($e['UploadTime']) . '] <strong>' . phoromatic_task_html($e['TestIdentifier']) . '</strong>: ' . phoromatic_task_html($e['ErrorMessage']) . '<br />';
		}
		if($lines !== '')
		{
			$col .= '<section class="bx-card" aria-labelledby="err-h"><div class="bx-card__head"><h2 class="bx-h2" id="err-h">Recent System Warnings &amp; Errors</h2></div><div class="bx-scroll">' . $lines . '</div>' .
				($viewer ? '' : '<form action="?systems/' . $h_id . '" method="post"><p>' . write_token_in_form() . '<input type="hidden" name="clear_system_warnings" value="1" /><input type="submit" value="Clear System Warnings/Errors" class="bx-btn" /></p></form>') . '</section>';
		}

		// controls
		if(!$viewer)
		{
			if($row['MaintenanceMode'] == 1)
			{
				$mm_str = 'Disable Maintenance Mode';
				$mm_val = 0;
				$mm_onclick = 'return true;';
			}
			else
			{
				$mm_str = 'Enter Maintenance Mode';
				$mm_val = 1;
				$mm_onclick = 'return confirm(\'Enter maintenance mode now?\');';
			}
			$uri = htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES);
			$col .= '<section class="bx-card" aria-labelledby="ctl-h"><div class="bx-card__head"><h2 class="bx-h2" id="ctl-h">Controls</h2></div>';
			$col .= '<form action="' . $uri . '" name="update_groups" method="post">' . write_token_in_form() . '<input type="hidden" name="maintenance_mode" value="' . $mm_val . '" /><p><input type="submit" value="' . $mm_str . '" onclick="' . $mm_onclick . '" class="bx-btn" /></p><p class="bx-help">Putting the system into maintenance mode will power up the system (if supported and applicable) and cause Benchy Phoromatic client to idle and block all testing until the mode has been disabled. If a test is already running on the system, the maintenance mode will not be entered until after the testing has completed. The maintenance mode can be used if wishing to update the system software or carry out other tasks without interfering with the Phoromatic client process. Once disabled, Benchy will continue to function as normal.</p></form>';
			if($row['CoreVersion'] >= 5730)
			{
				$col .= '<form action="' . $uri . '" name="update_groups" method="post">' . write_token_in_form() . '<input type="hidden" name="tick_thread_reboot" value="1" /><p><input type="submit" value="Reboot System" class="bx-btn" /></p><p class="bx-help">If the system is currently powered up and connected to the Phoromatic Server, this will send a message to the system to issue a reboot -- in case the system is hung on a test or you wish to otherwise manually reboot the server.</p></form>';
				$col .= '<form action="' . $uri . '" name="update_groups" method="post">' . write_token_in_form() . '<input type="hidden" name="tick_thread_halt" value="1" /><p><input type="submit" value="Halt Testing" class="bx-btn" /></p><p class="bx-help">If the system is currently powered up and running a test/benchmark via the Phoromatic Server, this will tell the system to halt the testing prematurely as soon as the currently-active test has finished. The results successfully ran will then be uploaded to the Phoromatic Server.</p></form>';
			}
			$col .= '</section>';
		}

		$col .= '<section class="bx-card" aria-labelledby="eng-h">' . str_replace('<h2>Native Engine</h2>', '<div class="bx-card__head"><h2 class="bx-h2" id="eng-h">Native Engine</h2></div>', phoromatic_native_admin::system_section($row, $can_admin)) . '</section>';

		// system variables
		$col .= '<section class="bx-card" aria-labelledby="var-h"><div class="bx-card__head"><h2 class="bx-h2" id="var-h">System Variables</h2></div><p class="bx-help">System variables allow for providing per-system information in an easy-to-use manner for other parts of the Phoromatic system. Initially these named variables can be used for the results identifier when <a href="/?benchmark">creating a benchmark ticket</a> and in the future the system variables may be used elsewhere. Examples of system variables could include providing a <em>.SERIAL</em> variable to acknowledge the system\'s serial number that may not be presented elsewhere by Benchy, <em>.ADMIN</em> for the system\'s local administrator, etc. Variable names can only be alpha-numeric strings while their values are also alpha-numeric strings but with spaces allowed. System variables are always prefixed by a period. These system variables are also automatically transferred to the Phoromatic clients and set as environment variables prior to running any scheduled tests/process via Phoromatic.</p>';
		$system_variables = $row['SystemVariables'] != null ? explode(';', $row['SystemVariables']) : array();
		$col .= '<form action="' . htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES) . '" name="update_system_variables" method="post">' . write_token_in_form();
		$col .= '<div class="bx-table-wrap" role="region" aria-labelledby="var-h" tabindex="0"><table class="bx-table"><thead><tr><th>Variable Name</th><th>Value</th></tr></thead><tbody>';
		$i = 0;
		foreach($system_variables as $i => $v_string)
		{
			$var = explode('=', $v_string);
			if(count($var) == 2)
			{
				$col .= '<tr id="system_var_' . (int)$i . '"><td><span class="bx-mono">.</span><input name="system_var_names[]" value="' . self::h($var[0]) . '" readonly /></td><td><input name="system_var_values[]" value="' . self::h($var[1]) . '" /></td></tr>';
			}
		}
		$col .= '<tr id="system_var_' . ((int)$i + 1) . '"><td><span class="bx-mono">.</span><input name="system_var_names[]" /></td><td><input name="system_var_values[]" /></td></tr>';
		$col .= '</tbody></table></div>';
		$col .= '<p><input name="submit" value="Update System Variables" type="submit" class="bx-btn" /></p></form></section>';

		// components
		$col .= '<section class="bx-card" aria-labelledby="comp-h"><div class="bx-card__head"><h2 class="bx-h2" id="comp-h">System Components</h2></div><div class="bx-half"><div>';
		$components = self::escape_array(pts_result_file_analyzer::system_component_string_to_array($row['Hardware']));
		$col .= pts_webui::r2d_array_to_table($components) . '</div><div>';
		$components = self::escape_array(pts_result_file_analyzer::system_component_string_to_array($row['Software']));
		$col .= pts_webui::r2d_array_to_table($components) . '</div></div>';
		if(!empty($row['SystemProperties']))
		{
			$properties = json_decode($row['SystemProperties'], true);
			$properties = is_array($properties) ? $properties : array();
			$col .= '<div class="bx-prop">';
			foreach($properties as $component => $component_properties)
			{
				$col .= '<strong>' . self::h(strtoupper((string)$component)) . '</strong><br />';
				foreach(is_array($component_properties) ? $component_properties : array() as $property => $value)
				{
					$col .= '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;' . self::h((string)$property) . ' = ';
					if(is_array($value))
					{
						foreach($value as $si => $sv)
						{
							if(is_array($sv))
							{
								foreach($sv as $ssi => $ssv)
								{
									$col .= '<br />&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;' . self::h((string)$ssi) . ' = ' . self::property_text($ssv);
								}
								$col .= '<br />';
							}
							else
							{
								$col .= '<br />&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;' . self::property_text($sv) . ' = ' . self::property_text($sv) . PHP_EOL;
							}
						}
					}
					else
					{
						$col .= self::property_text($value) . '<br />';
					}
				}
				$col .= '<br />';
			}
			$col .= '</div>';
		}
		$col .= '</section>';

		// sensors and the client log
		$system_path = phoromatic_server::phoromatic_account_system_path($a, $sid);
		$graphs = '';
		if(is_file($system_path . 'sensors-pool.json'))
		{
			$sensors = json_decode(file_get_contents($system_path . 'sensors-pool.json'), true);
			foreach(is_array($sensors) ? $sensors : array() as $title => $s)
			{
				if(!isset($s['values']) || count($s['values']) < 5 || max($s['values']) == min($s['values']))
				{
					continue;
				}
				$graph = new pts_sys_graph(array('title' => $title, 'x_scale' => 'm', 'y_scale' => $s['unit'], 'text_size' => 12, 'reverse_x_direction' => false, 'width' => 920, 'height' => 400));
				$graph->render_base();
				$svg_dom = $graph->render_graph_data($s['values']);
				if($svg_dom === false)
				{
					continue;
				}
				$output_type = 'SVG';
				$graph = $svg_dom->output(null, $output_type);
				$graphs .= '<p class="bx-center">' . substr($graph, strpos($graph, '<svg')) . '</p>';
			}
			if($graphs !== '')
			{
				$col .= '<section class="bx-card" aria-labelledby="sens-h"><div class="bx-card__head"><h2 class="bx-h2" id="sens-h">System Sensors</h2></div><div class="bx-scroll">' . $graphs . '</div></section>';
			}
		}
		else if(is_file($system_path . 'sensors.json'))
		{
			$sensor_file = json_decode(file_get_contents($system_path . 'sensors.json'), true);
			if($sensor_file && isset($sensor_file['sensors']) && !empty($sensor_file['sensors']))
			{
				$col .= '<section class="bx-card" aria-labelledby="sens-h"><div class="bx-card__head"><h2 class="bx-h2" id="sens-h">System Sensors</h2></div><div class="bx-sensors">';
				foreach($sensor_file['sensors'] as $name => $sensor)
				{
					$col .= '<p><strong>' . self::h($name) . ':</strong> ' . self::h(isset($sensor['value']) && is_scalar($sensor['value']) ? $sensor['value'] : '') . ' ' . self::h(isset($sensor['unit']) && is_scalar($sensor['unit']) ? $sensor['unit'] : '') . '</p>';
				}
				$col .= '</div><p class="bx-help"><strong>Last Updated:</strong> ' . date('d F H:i', filemtime($system_path . 'sensors.json')) . ' <strong>System Uptime:</strong> ' . (int)(isset($sensor_file['uptime']) ? $sensor_file['uptime'] : 0) . ' Minutes</p></section>';
			}
		}
		$log_file = $system_path . 'phoronix-test-suite.log';
		if(is_file($log_file))
		{
			$col .= '<section class="bx-card" aria-labelledby="log-h"><div class="bx-card__head"><h2 class="bx-h2" id="log-h">Benchy Client Log</h2></div><textarea class="bx-log" aria-labelledby="log-h" readonly="readonly">' . htmlspecialchars(file_get_contents($log_file)) . '</textarea><p class="bx-help"><strong>Last Updated:</strong> ' . date('d F H:i', filemtime($log_file)) . '</p></section>';
		}

		// test profile installations
		$test_install_json = ($system_folder = phoromatic_tenant_path::uri_segment($sid)) === false ? null : phoromatic_server::phoromatic_account_system_path($a, $system_folder) . 'test-installations.json';
		if($test_install_json !== null && is_file($test_install_json))
		{
			$test_install_json = json_decode(file_get_contents($test_install_json), true);
			if(!empty($test_install_json))
			{
				$col .= '<section class="bx-card" aria-labelledby="ins-h"><div class="bx-card__head"><h2 class="bx-h2" id="ins-h">Test Profile Installations</h2></div>';
				foreach($test_install_json as $test_profile => $ti_data)
				{
					$test_installation = new pts_installed_test($ti_data);
					$status = $test_installation->get_install_status();
					if($status == 'INSTALLED')
					{
						$status = phoromatic_ui::pill('good', 'Installed', true) . ' ' . ($test_installation->get_run_count() > 0 ? '<strong>Times Run:</strong> ' . (int)$test_installation->get_run_count() : '');
					}
					else if($status == 'INSTALL_FAILED')
					{
						$status = phoromatic_ui::pill('bad', 'INSTALL FAILED', true);
					}
					else
					{
						$status = self::h($status);
					}
					$error_output = '';
					foreach((array)$test_installation->get_runtime_errors() as $e)
					{
						$error_output .= '<br />' . trim((empty($e['description']) ? '' : '<em>' . self::h($e['description']) . '</em> - ') . 'Last Attempted: ' . self::h($e['date_time']));
						foreach((array)$e['errors'] as $error)
						{
							$error_output .= '<br /> &nbsp; &nbsp; <strong class="bx-error">' . self::h($error) . '</strong>';
						}
					}
					foreach((array)$test_installation->get_install_errors() as $install_error)
					{
						$error_output .= '<br /><strong class="bx-error">' . self::h($install_error) . '</strong>';
					}
					$col .= '<p><strong>' . self::h($test_profile) . '</strong> ' . $status . ' (Install Date: ' . self::h($test_installation->get_install_date()) . ')' . $error_output . '</p>';
				}
				$col .= '</section>';
			}
		}

		// ---- side column: the System facts
		switch($row['State'])
		{
			case -1:
				$state = 'Disabled';
				break;
			case 0:
				$state = 'Connected; Awaiting Approval';
				break;
			case 1:
				$state = 'Active';
				break;
			default:
				$state = 'Unknown';
				break;
		}
		// the estimate belongs to a task that is running; an idle system keeps its last one, which would read as time left for nothing
		$est = $st !== null && $st['state'] === 'running' ? phoromatic_server::estimated_time_remaining_string($row['EstimatedTimeForTask'], $row['LastCommunication']) : null;
		$facts = array('State' => $state, 'Last communication' => phoromatic_server::user_friendly_timedate($row['LastCommunication']), 'Time left for task' => $est === null ? '&mdash;' : self::h($est));
		// the newest job, when it ended without a result: a scheduled run that failed leaves nothing else to see
		$failure = phoromatic_status::last_failure($_SESSION['AccountID'], $row['SystemID']);
		if($failure !== null)
		{
			$facts['Last job'] = phoromatic_ui::pill_reason('warn', $failure['state'], $failure['reason'], true) . ' ' . phoromatic_ui::age($failure['ended_ts'] === null ? null : max(0, time() - $failure['ended_ts']));
		}
		$facts += array(
			'Benchy client' => '<span class="bx-mono">' . self::h((string)$row['ClientVersion']) . '</span>', 'Initial creation' => phoromatic_server::user_friendly_timedate($row['CreatedOn']), 'System ID' => '<span class="bx-mono">' . $h_id . '</span>',
			'Last IP' => '<span class="bx-mono">' . self::h((string)$row['LastIP']) . '</span>', 'MAC address' => '<span class="bx-mono">' . self::h((string)$row['NetworkMAC']) . '</span>',
			'Wake-on-LAN' => empty($row['NetworkWakeOnLAN']) ? 'N/A' : self::h((string)$row['NetworkWakeOnLAN']), 'Power-off sequence' => $row['BlockPowerOffs'] == 1 ? 'Blocked' : 'Permitted');
		$side = '<section class="bx-card" aria-labelledby="sys-h"><div class="bx-card__head"><h2 class="bx-h2" id="sys-h">System</h2></div><dl class="bx-facts">';
		foreach($facts as $k => $v)
		{
			$side .= '<dt>' . $k . '</dt><dd>' . $v . '</dd>';
		}
		$side .= '</dl></section>';

		return $main . '<div class="bx-cols2"><div class="bx-cols2__main">' . $col . '</div><div class="bx-cols2__side">' . $side . '</div></div>';
	}
	public static function render_page_process($PATH)
	{
		echo phoromatic_webui_header_logged_in();
		echo '<div class="bx-page">';
		$main = null;
		// A deleted system (tombstone) can only be viewed or restored, never edited
		$tomb = !empty($PATH[0]) ? phoromatic_system_admin::tombstone($_SESSION['AccountID'], $PATH[0]) : false;

		if(!$tomb)
		{
			// native agents: engine policy, enrollment codes, revoking a token (administrators only, POST + token, audited)
			echo phoromatic_native_admin::handle_systems_post($_SESSION['AccountID'], !empty($PATH[0]) ? $PATH[0] : null);
		}

		if(!$tomb && !PHOROMATIC_USER_IS_VIEWER && !empty($PATH[0]) && isset($_POST['system_title']) && !empty($_POST['system_title']) && isset($_POST['system_description']) && isset($_POST['system_state']) && verify_submission_token() && (!is_string($_POST['system_state']) || !in_array($_POST['system_state'], array('-1', '0', '1'), true)))
		{
			echo phoromatic_ui::message('error', 'Nothing was changed: the system state must be Enabled or Disabled.');
		}
		else if(!$tomb && !PHOROMATIC_USER_IS_VIEWER && !empty($PATH[0]) && isset($_POST['system_title']) && !empty($_POST['system_title']) && isset($_POST['system_description']) && isset($_POST['system_state']) && verify_submission_token())
		{
			phoromatic_quit_if_invalid_input_found(array('system_title', 'system_description', 'system_state'));
			$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET Title = :title, Description = :description, State = :state, CurrentTask = \'Awaiting Task\', BlockPowerOffs = :block_power_offs WHERE AccountID = :account_id AND SystemID = :system_id AND (AdoptionCandidate IS NULL OR CAST(:state AS INTEGER) < 1)');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':system_id', $PATH[0]);
			$stmt->bindValue(':title', pts_strings::simple($_POST['system_title']));
			$stmt->bindValue(':description', pts_strings::sanitize($_POST['system_description']));
			$stmt->bindValue(':state', (int)$_POST['system_state'], SQLITE3_INTEGER);
			$stmt->bindValue(':block_power_offs', $_POST['block_power_offs']);
			$stmt->execute();
			if(phoromatic_server::$db->changes() > 0 && (int)$_POST['system_state'] == 1)
			{
				phoromatic_native_admin::forget_hello($_SESSION['AccountID'], $PATH[0]);
			}
			if(phoromatic_server::$db->changes() == 0 && phoromatic_server::$db->querySingle('SELECT COUNT(*) FROM phoromatic_systems WHERE AdoptionCandidate IS NOT NULL AND SystemID = \'' . SQLite3::escapeString($PATH[0]) . '\' AND AccountID = \'' . SQLite3::escapeString($_SESSION['AccountID']) . '\'') > 0)
			{
				echo phoromatic_ui::message('error', 'Nothing was changed: this system has the same MAC address as an existing system, so choose &quot;Adopt&quot; or &quot;Register as new&quot; on the systems page before enabling it.');
			}
		}
		if(!$tomb && !PHOROMATIC_USER_IS_VIEWER && !empty($PATH[0]) && isset($_POST['maintenance_mode']) && verify_submission_token())
		{
			$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET MaintenanceMode = :maintenance_mode WHERE AccountID = :account_id AND SystemID = :system_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':system_id', $PATH[0]);
			$stmt->bindValue(':maintenance_mode', pts_strings::simple($_POST['maintenance_mode']));
			$stmt->execute();
		}
		if(!$tomb && !PHOROMATIC_USER_IS_VIEWER && !empty($PATH[0]) && isset($_POST['clear_system_warnings']) && verify_submission_token())
		{
			$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_system_client_errors WHERE AccountID = :account_id AND SystemID = :system_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':system_id', $PATH[0]);
			$stmt->execute();
		}
		if(!$tomb && !PHOROMATIC_USER_IS_VIEWER && !empty($PATH[0]) && isset($_POST['tick_thread_reboot']) && verify_submission_token())
		{
			$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET TickThreadEvent = :event WHERE AccountID = :account_id AND SystemID = :system_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':system_id', $PATH[0]);
			$stmt->bindValue(':event', time() . ':reboot');
			$stmt->execute();
		}
		if(!$tomb && !PHOROMATIC_USER_IS_VIEWER && !empty($PATH[0]) && isset($_POST['tick_thread_halt']) && verify_submission_token())
		{
			$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET TickThreadEvent = :event WHERE AccountID = :account_id AND SystemID = :system_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':system_id', $PATH[0]);
			$stmt->bindValue(':event', time() . ':halt-testing');
			$stmt->execute();
		}
		// Deleting a system: POST only (a GET link, image tag or prefetch must never delete), with the CSRF token, a same-origin
		// check, and AdminLevel 1 or 2 only (the other levels may still edit/disable a system). The confirmation page is
		// ?systems/<id>/delete, which POSTs back here. Only a Disabled system can be deleted, and "delete" writes a tombstone
		// (phoromatic_system_admin) rather than removing the row. The old GET ?systems/<id>&really_delete_system does nothing.
		$system_delete_allowed = self::delete_allowed();
		if($system_delete_allowed && !empty($PATH[0]) && (isset($_POST['really_delete_system']) || isset($_POST['restore_system']) || isset($_POST['adopt_system']) || isset($_POST['register_new_system'])))
		{
			if(!phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
			{
				echo phoromatic_ui::message('error', 'The form expired or was not submitted from this site; nothing was changed. Please try again.');
			}
			else
			{
				$restoring = isset($_POST['restore_system']);
				$actor = isset($_SESSION['UserName']) ? $_SESSION['UserName'] : '?';
				$actor_detail = 'UserID ' . (isset($_SESSION['UserID']) ? $_SESSION['UserID'] : '?');
				if(isset($_POST['adopt_system']))
				{
					$outcome = phoromatic_system_admin::adopt($_SESSION['AccountID'], $PATH[0], $actor, $actor_detail, isset($_POST['confirm_active']));
				}
				else if(isset($_POST['register_new_system']))
				{
					$outcome = phoromatic_system_admin::register_new($_SESSION['AccountID'], $PATH[0], $actor, $actor_detail);
				}
				else
				{
					$outcome = $restoring ? phoromatic_system_admin::restore($_SESSION['AccountID'], $PATH[0], $actor, $actor_detail) : phoromatic_system_admin::delete($_SESSION['AccountID'], $PATH[0], $actor, $actor_detail);
				}
				echo phoromatic_ui::message($outcome['ok'] ? 'ok' : 'error', $outcome['message']);
				if(!empty($outcome['warning']))
				{
					echo phoromatic_ui::message('warn', $outcome['warning']);
				}
				if($restoring && $outcome['ok'])
				{
					$tomb = false;
				}
				else
				{
					$PATH = array();
					$tomb = false;
				}
			}
		}
		if(!$tomb && !PHOROMATIC_USER_IS_VIEWER && !empty($PATH[0]) && isset($_POST['system_var_names']) && isset($_POST['system_var_values']) && phoromatic_private_repo_web::origin_ok() && verify_submission_token())
		{
			phoromatic_quit_if_invalid_input_found(array('system_var_names', 'system_var_values'));
			$vars = array();
			foreach($_POST['system_var_names'] as $i => $name)
			{
				if(isset($_POST['system_var_values'][$i]))
				{
					$name = pts_strings::keep_in_string(strtoupper($name), pts_strings::CHAR_LETTER | pts_strings::CHAR_NUMERIC | pts_strings::CHAR_UNDERSCORE);
					$val = pts_strings::keep_in_string($_POST['system_var_values'][$i], pts_strings::CHAR_LETTER | pts_strings::CHAR_NUMERIC | pts_strings::CHAR_DASH | pts_strings::CHAR_UNDERSCORE | pts_strings::CHAR_COMMA | pts_strings::CHAR_SLASH | pts_strings::CHAR_SPACE | pts_strings::CHAR_DECIMAL | pts_strings::CHAR_PLUS | pts_strings::CHAR_EQUAL);

					if($name != null)
					{
						$vars[$name] = $val;
					}
				}
			}

			$var_string = null;
			foreach($vars as $name => $val)
			{
				$var_string .= $name . '=' . $val . ';';
			}
			$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET SystemVariables = :system_variables WHERE AccountID = :account_id AND SystemID = :system_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':system_id', $PATH[0]);
			$stmt->bindValue(':system_variables', $var_string);
			$stmt->execute();
		}

		if($tomb)
		{
			$main = self::tombstone_page($tomb, $system_delete_allowed);
		}
		if(!empty($PATH[0]) && $main == null)
		{
			$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_systems WHERE AccountID = :account_id AND SystemID = :system_id AND DeletedOn IS NULL ORDER BY LastCommunication DESC');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':system_id', $PATH[0]);
			$result = $stmt->execute();

			if(!empty($result))
			{
				$row = $result->fetchArray();

				if($system_delete_allowed && isset($PATH[1]) && $PATH[1] == 'delete')
				{
					$h_title = $row ? self::h($row['Title']) : '';
					$h_id = self::h($PATH[0]);
					if(!$row)
					{
						$main = '<div class="bx-empty"><h1 class="bx-empty__title">System not found or already deleted.</h1><p><a href="?systems">Back to systems</a></p></div>';
					}
					else if((int)$row['State'] != -1)
					{
						$main = '<section class="bx-confirm" aria-labelledby="c-h"><h1 class="bx-title" id="c-h">Delete ' . $h_title . '?</h1>' . phoromatic_ui::message('info', 'Only a disabled system can be deleted. <a href="?systems/' . $h_id . '/edit">Disable it first</a>.', '', null, false) . '</section>';
					}
					else
					{
						$impact = phoromatic_system_admin::impact($_SESSION['AccountID'], $PATH[0]);
						$seen = strtotime((string)$row['LastCommunication']);
						$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?systems">Systems</a><a href="?systems/' . $h_id . '">' . $h_title . '</a><span aria-current="page">Delete</span></nav>';
						$main .= '<section class="bx-confirm" aria-labelledby="c-h"><h1 class="bx-title" id="c-h">Delete ' . $h_title . '?</h1>';
						$main .= phoromatic_ui::message('warn', 'The system is removed from its schedules, tickets and groups, and its sensor data, client log and recorded errors are purged. The record stays as a deleted system and can be restored.', 'Read this first.', null, false);
						$main .= '<dl class="bx-facts"><dt>System ID</dt><dd><strong>' . $h_id . '</strong></dd>' . ($row['NetworkMAC'] != null ? '<dt>MAC</dt><dd class="bx-mono">' . self::h($row['NetworkMAC']) . '</dd>' : '') . '<dt>Last communication</dt><dd>' . self::h($row['LastCommunication']) . ($seen === false ? '' : ' &middot; ' . phoromatic_ui::age(max(0, time() - $seen))) . '</dd></dl>';
						$main .= '<ul><li>' . pts_strings::plural_handler($impact['results_kept'], 'test result') . ' will be kept and still show this system\'s name.</li><li>It will be removed from ' . pts_strings::plural_handler(count($impact['schedules']), 'schedule') . ' and ' . pts_strings::plural_handler(count($impact['tickets']), 'benchmark ticket') . ', cleared from its groups, and its sensor data, client log and recorded errors on the server will be purged. Context logs that are shown on its test results are NOT purged; they stay with the results.</li><li>The record stays as a deleted system (its ID is never reused) and can be restored from the systems page. Restoring does not bring back group or schedule membership or purged data.</li><li>A machine that is still running its client will register again as a new, pending system. If it is being retired for cause, also revoke the private repository tokens.</li></ul>';
						if(strtotime($row['LastCommunication']) > time() - 600)
						{
							$main .= phoromatic_ui::message('error', 'This system communicated within the last 10 minutes and may still be running its client.', '', null, false);
						}
						$main .= '<form action="?systems/' . $h_id . '" method="post"><input type="hidden" name="really_delete_system" value="1" />' . write_token_in_form() . '<div class="bx-actions"><input type="submit" value="Yes, delete this system" class="bx-btn bx-btn--danger" /> <a class="bx-btn" href="?systems/' . $h_id . '">Cancel</a></div></form></section>';
					}
				}
				else if(isset($PATH[1]) && $PATH[1] == 'engine')
				{
					$main = $system_delete_allowed ? phoromatic_native_admin::policy_page($row) : '<h1>' . htmlspecialchars($row['Title']) . '</h1><p>Only administrators can change the engine of a system.</p>';
				}
				else if(!PHOROMATIC_USER_IS_VIEWER && isset($PATH[1]) && $PATH[1] == 'edit')
				{
					$h_id = self::h($PATH[0]);
					$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?systems">Systems</a><a href="?systems/' . $h_id . '">' . self::h($row['Title']) . '</a><span aria-current="page">Edit</span></nav>';
					$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">' . self::h($row['Title']) . '</h1><p class="bx-lede">Change the title and description, enable or disable the system, and set the power-off rule.</p></div></div>';
					$main .= '<section class="bx-card"><form name="system_form" id="system_form" action="?systems/' . $h_id . '" method="post" onsubmit="return phoromatic_system_edit(this);">' . write_token_in_form() . '
			<div class="bx-field"><label for="f-title">System Title</label><input type="text" id="f-title" name="system_title" value="' . self::h($row['Title']) . '" /></div>
			<div class="bx-field"><label for="f-desc">System Description</label><textarea id="f-desc" name="system_description">' . self::text($row['Description']) . '</textarea></div>
			<div class="bx-field"><label for="f-state">System State</label><select id="f-state" name="system_state"><option value="-1">Disabled</option><option value="1" selected="selected">Enabled</option></select></div>
			<div class="bx-field"><label for="f-power">Allow Phoromatic To Power Off System When Testing Complete</label><select id="f-power" name="block_power_offs" aria-describedby="f-power-help"><option value="0">Permitted</option><option value="1">Block Power-Off Signaling For This System</option></select><p class="bx-help" id="f-power-help">Assuming the power-off setting is enabled from the account settings page.</p></div>
			<div class="bx-actions"><input type="submit" value="Submit" class="bx-btn bx-btn--primary" /> <a class="bx-btn" href="?systems/' . $h_id . '">Cancel</a></div></form></section>';
				}
				else
				{
					$main = self::detail_page($row, $PATH, $system_delete_allowed);
				}
			}
		}

		$group_refused = array();
		$group_comma = false;
		if($main == null)
		{
			if(!PHOROMATIC_USER_IS_VIEWER && isset($_POST['new_group']) && !empty($_POST['new_group']) && verify_submission_token())
			{
				$group = trim($_POST['new_group']);

				// A schedule keeps its target groups as a comma-separated list, so a group named "a,b" would be read back as groups a and b
				if(strpos($group, ',') !== false)
				{
					$group_comma = true;
				}
				else if($group)
				{
					phoromatic_quit_if_invalid_input_found(array('new_group'));
					$group = pts_strings::simple($group);
					$stmt = phoromatic_server::$db->prepare('INSERT INTO phoromatic_groups (AccountID, GroupName) VALUES (:account_id, :group_name)');
					$stmt->bindValue(':account_id', $_SESSION['AccountID']);
					$stmt->bindValue(':group_name', $group);
					$result = $stmt->execute();
					phoromatic_add_activity_stream_event('groups', $group, 'added');

					if(!empty($_POST['systems_for_group']) && is_array($_POST['systems_for_group']))
					{
						foreach($_POST['systems_for_group'] as $sid)
						{
							// Find current groups
							$stmt = phoromatic_server::$db->prepare('SELECT Groups FROM phoromatic_systems WHERE AccountID = :account_id AND SystemID = :system_id AND DeletedOn IS NULL ORDER BY LastCommunication DESC');
							$stmt->bindValue(':account_id', $_SESSION['AccountID']);
							$stmt->bindValue(':system_id', $sid);
							$result = $stmt->execute();
							$row = $result->fetchArray();
							$existing_groups = $row != false ? $row['Groups'] : null;

							// A group that an enabled administrator schedule targets is an account administrator's to fill (E4.4 C4, 6.6 S3)
							$re = phoromatic_catalog_sched::regroup($_SESSION['AccountID'], $sid, $existing_groups, $existing_groups . '#' . $group . '#');
							if(!$re['allowed'] || !phoromatic_catalog_sched::regroup_audit($_SESSION['AccountID'], $sid, $existing_groups, $existing_groups . '#' . $group . '#', $re['schedules']))
							{
								$group_refused[] = $sid;
								continue;
							}

							// Append new Group
							$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET Groups = :new_group WHERE AccountID = :account_id AND SystemID = :system_id AND DeletedOn IS NULL');
							$stmt->bindValue(':account_id', $_SESSION['AccountID']);
							$stmt->bindValue(':system_id', $sid);
							$stmt->bindValue(':new_group', $existing_groups . '#' . $group . '#');
							$stmt->execute();
						}
					}
				}
			}
			else if(!PHOROMATIC_USER_IS_VIEWER && isset($_POST['system_group_update']) && verify_submission_token())
			{
				$stmt = phoromatic_server::$db->prepare('SELECT SystemID, Groups FROM phoromatic_systems WHERE AccountID = :account_id AND DeletedOn IS NULL');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$result = $stmt->execute();
				phoromatic_add_activity_stream_event('groups', null, 'modified');

				while($row = $result->fetchArray())
				{
					if(isset($_POST['groups_' . $row['SystemID']]))
					{
						$group_string = null;
						foreach($_POST['groups_' . $row['SystemID']] as $group)
						{
							if($group != null)
							{
								$group_string .= '#' . $group . '#';
							}
						}

						$re = phoromatic_catalog_sched::regroup($_SESSION['AccountID'], $row['SystemID'], $row['Groups'], $group_string);
						if(!$re['allowed'] || !phoromatic_catalog_sched::regroup_audit($_SESSION['AccountID'], $row['SystemID'], $row['Groups'], $group_string, $re['schedules']))
						{
							$group_refused[] = $row['SystemID'];
							continue;
						}

							$stmt1 = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET Groups = :new_groups WHERE AccountID = :account_id AND SystemID = :system_id AND DeletedOn IS NULL');
							$stmt1->bindValue(':account_id', $_SESSION['AccountID']);
							$stmt1->bindValue(':system_id', $row['SystemID']);
							$stmt1->bindValue(':new_groups', $group_string);
							$stmt1->execute();
					}
				}
			}
			else if(!PHOROMATIC_USER_IS_VIEWER && isset($_POST['remove_group']) && verify_submission_token())
			{
				$remove_group = pts_strings::sanitize($_POST['remove_group']);
				$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_groups WHERE AccountID = :account_id AND GroupName = :group_name');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt->bindValue(':group_name', $remove_group);
				$stmt->execute();
				phoromatic_add_activity_stream_event('groups', $group, 'removed');

				$stmt = phoromatic_server::$db->prepare('SELECT SystemID, Groups FROM phoromatic_systems WHERE AccountID = :account_id AND DeletedOn IS NULL AND Groups LIKE :group');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt->bindValue(':group', '%#' . $remove_group . '#%');
				$result = $stmt->execute();
				while($row = $result->fetchArray())
				{
					$revised_groups = str_replace('#' . $remove_group . '#', '', $row['Groups']);

					$stmt1 = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET Groups = :new_groups WHERE AccountID = :account_id AND SystemID = :system_id AND DeletedOn IS NULL');
					$stmt1->bindValue(':account_id', $_SESSION['AccountID']);
					$stmt1->bindValue(':system_id', $row['SystemID']);
					$stmt1->bindValue(':new_groups', $revised_groups);
					$stmt1->execute();
				}
			}
			else if(!PHOROMATIC_USER_IS_VIEWER && isset($_POST['remove_inactive_systems']) && is_numeric($_POST['remove_inactive_systems']) && $_POST['remove_inactive_systems'] > 1 && verify_submission_token())
			{
				// $_POST['remove_inactive_systems'] is number of days system is without activity before removing
				$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET State = :state WHERE AccountID = :account_id AND (julianday() - julianday(LastCommunication)) > :inactive_days_before_removal');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt->bindValue(':state', -1);
				$stmt->bindValue(':inactive_days_before_removal', pts_strings::sanitize($_POST['remove_inactive_systems']));
				$stmt->execute();
			}

			$main = '';
			if($group_comma)
			{
				$main .= phoromatic_ui::message('error', 'A group name cannot contain a comma; no group was added.');
			}
			if(!empty($group_refused))
			{
				$main .= phoromatic_ui::message('warn', self::h(phoromatic_native_admin::NEEDS_ADMIN) . ' These systems were not added to a group that an administrator schedule runs on: ' . self::h(implode(', ', $group_refused)) . '.');
			}
			$main .= self::list_page();
		}

		echo $main . '</div>';
		echo phoromatic_webui_footer();
	}
	// The Systems list: summary band, benches needing attention, the systems grouped by what they are doing, inactive and deleted ones, then
	// the native enroll box and the group tools. Everything is from the session's account.
	protected static function list_page()
	{
		$a = $_SESSION['AccountID'];
		$now = time();
		$viewer = PHOROMATIC_USER_IS_VIEWER;
		$items = phoromatic_status::classify_all($a, $now);
		$c = phoromatic_status::counts($items);
		$notes = phoromatic_status::notes($a, $items, $c);
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, LocalIP, CurrentTask, LastCommunication, BenchID FROM phoromatic_systems WHERE AccountID = :account_id AND State < 0 AND DeletedOn IS NULL ORDER BY LastCommunication DESC');
		$stmt->bindValue(':account_id', $a);
		$result = $stmt->execute();
		$inactive = array();
		while($result && $r = $result->fetchArray(SQLITE3_ASSOC))
		{
			$inactive[] = $r;
		}
		$group_name = phoromatic_server::account_id_to_group_name($a);

		$actions = '';
		if(!$viewer)
		{
			$actions = '<div class="bx-actions"><a class="bx-btn" href="?benchmark">Run a benchmark</a><a class="bx-btn bx-btn--primary" href="#add-system">Add a system</a></div>';
		}
		$lede = $c['total'] === 0 ? 'No systems have joined ' . ($group_name ? self::h($group_name) : 'this account') . ' yet.' : pts_strings::plural_handler($c['total'], 'system') . ' in ' . ($group_name ? self::h($group_name) : 'this account') . ', grouped so the ones that need you come first.';
		$out = '<div class="bx-pagehead"><div><h1 class="bx-title">Systems</h1><p class="bx-lede">' . $lede . '</p></div>' . $actions . '</div>';
		$out .= '<p class="bx-muted-line">Benches: <a href="?benches">list</a> &middot; <a href="?benches/components">Components</a> &middot; <a href="?benches/compare">Compare by component</a></p>';

		$out .= '<section class="bx-band" aria-label="Systems summary">';
		$out .= phoromatic_ui::stat('info', 'Running', $c['running'], $notes['running'] === null ? ($c['running'] > 0 ? null : 'Nothing running') : $notes['running'], '#st-running');
		$out .= phoromatic_ui::stat('good', 'Idle', $c['idle'], $c['total'] === 0 ? 'No systems yet' : $notes['idle'], '#st-idle');
		$out .= phoromatic_ui::stat($c['attention'] > 0 ? 'attention' : 'plain', 'Needs attention', $c['attention'], $c['attention'] > 0 ? $notes['attention'] : 'Nothing waiting', '#st-attention');
		$out .= phoromatic_ui::stat('na', 'Offline', $c['offline'], $notes['offline'] === null ? null : ucfirst($notes['offline']), '#st-offline');
		$out .= phoromatic_ui::stat('plain', 'Total', $c['total'], count($inactive) > 0 ? '+ ' . count($inactive) . ' inactive' : null, '#st-inactive');
		$out .= '</section>';

		if(!$viewer)
		{
			$out .= phoromatic_systems_needing_attention();
		}

		if($c['total'] === 0 && empty($inactive))
		{
			$out .= '<section class="bx-card" aria-labelledby="none-h"><div class="bx-empty"><h2 class="bx-empty__title" id="none-h">No systems yet</h2><p>' . ($viewer ? 'Systems appear here once an administrator of this account connects them.' : 'Connect a test system to this account and it appears here. The steps are under Add a system below.') . '</p></div></section>';
		}
		else
		{
			$sections = array('attention' => 'Needs attention', 'running' => 'Running', 'idle' => 'Idle', 'offline' => 'Offline');
			foreach($sections as $key => $title)
			{
				$rows = '';
				$n = 0;
				foreach($items as $item)
				{
					if($item['status']['card'] === $key)
					{
						$rows .= self::list_row($item['row'], $item['status']);
						$n++;
					}
				}
				$out .= '<section class="bx-group" id="st-' . $key . '" aria-labelledby="st-' . $key . '-h"><h2 class="bx-h2" id="st-' . $key . '-h">' . $title . ' <span class="bx-count">' . $n . '</span></h2><div class="bx-card bx-card--flush">';
				if($n === 0)
				{
					$out .= '<p class="bx-muted">None right now.</p>';
				}
				else
				{
					$out .= '<div class="bx-table-wrap" role="region" aria-labelledby="st-' . $key . '-h" tabindex="0"><table class="bx-table bx-table--sys"><thead><tr><th>System</th><th>Status</th><th>Doing</th><th>Last seen</th><th>Engine</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
				}
				$out .= '</div></section>';
			}
		}

		if(!empty($inactive))
		{
			$out .= '<section class="bx-group" id="st-inactive"><details class="bx-details"><summary>Inactive <span class="bx-count">' . count($inactive) . '</span></summary><div class="bx-card bx-card--flush"><div class="bx-table-wrap" role="region" aria-label="Inactive systems" tabindex="0"><table class="bx-table bx-table--sys"><thead><tr><th>System</th><th>Status</th><th>Doing</th><th>Last seen</th><th>Address</th></tr></thead><tbody>';
			foreach($inactive as $r)
			{
				$t = strtotime((string)$r['LastCommunication']);
				$out .= '<tr><td class="bx-trunc"><a href="?systems/' . self::h($r['SystemID']) . '"><strong>' . self::h($r['Title']) . '</strong></a>' . self::bench_badge($r['SystemID'], $r['BenchID']) . '</td><td>' . phoromatic_ui::pill('na', 'Deactivated') . '</td><td>' . phoromatic_task_html($r['CurrentTask']) . '</td><td>' . phoromatic_ui::age($t === false ? null : max(0, $now - $t), false, $now) . '</td><td class="bx-mono">' . self::h((string)$r['LocalIP']) . '</td></tr>';
			}
			$out .= '</tbody></table></div></div></details></section>';
		}

		$deleted_systems = $viewer ? array() : phoromatic_system_admin::deleted_systems($a);
		if(!empty($deleted_systems))
		{
			$out .= '<section class="bx-group"><details class="bx-details"><summary>Deleted systems (' . count($deleted_systems) . ')</summary><div class="bx-card bx-card--flush"><div class="bx-table-wrap" role="region" aria-label="Deleted systems" tabindex="0"><table class="bx-table"><thead><tr><th>System</th><th>System ID</th><th>Deleted</th></tr></thead><tbody>';
			foreach($deleted_systems as $d)
			{
				$out .= '<tr><td class="bx-trunc"><a href="?systems/' . self::h($d['SystemID']) . '">' . self::h($d['Title']) . '</a></td><td class="bx-mono">' . self::h($d['SystemID']) . '</td><td>' . self::h($d['DeletedOn']) . ' by ' . self::h($d['DeletedBy']) . '</td></tr>';
			}
			$out .= '</tbody></table></div></div></details></section>';
		}

		$out .= phoromatic_native_admin::list_section(!$viewer && self::delete_allowed());

		if(!$viewer)
		{
			$out .= '<section class="bx-card" id="add-system" aria-labelledby="add-h"><div class="bx-card__head"><h2 class="bx-h2" id="add-h">Add A System</h2></div>
				<p>To connect a <a href="https://github.com/dakotlyar/benchy">Benchy</a> test system to this account for remotely managing and/or carrying out routine automated benchmarking, follow these simple and quick steps:</p>
				<p>From a system with Benchy installed, run <strong>benchy phoromatic.connect ' . self::h(phoromatic_web_socket_server_addr()) . '</strong>. (The test system must be able to access this server\'s correct IP address / domain name.)</p><p>When you have run the command from the test system, you will need to log into this page on Phoromatic server again where you can approve the system and configure the system settings so you can begin using it as part of this Phoromatic account.</p><p>Repeat the two steps for as many systems as you would like. When you are all done -- if you haven\'t done so already, you can start creating test schedules, groups, and other Phoromatic events.</p>
				<p>Those having to connect many Benchy Phoromatic clients can also attempt <a href="?system_claim">adding the server configuration</a> via SSH or an IP/MAC address claim.</p>
				<p>Benchy ships with a <em>phoromatic-client</em> systemd example service file for automatically starting the Phoromatic client process after the initial configuration process is complete.</p>
				<p><a class="bx-btn" href="?system_claim">Add Via SSH Or IP/MAC Claim</a></p></section>';
			$out .= self::groups_section($a);
		}
		return $out;
	}
	// One row of a systems list table: System (with OS, bench), Status (pill, flags), Doing, Last seen, Engine
	protected static function list_row($row, $st)
	{
		$id = self::h($row['SystemID']);
		$pending = (int)$row['State'] === 0;
		$os = '';
		foreach(pts_result_file_analyzer::system_component_string_to_array((string)$row['Software'], array('OS')) as $comp)
		{
			$os = ($x = stripos($comp, ' (')) !== false ? substr($comp, 0, $x) : $comp;
		}
		$html = '<tr><td class="bx-trunc"><a href="?systems/' . $id . ($pending ? '/edit' : '') . '"><strong>' . self::h($row['Title']) . '</strong></a>' . ($row['LastScheme'] == 'https' ? ' <span title="Last check-in over HTTPS" class="https_lock">&#128274;</span>' : '') . ($os !== '' ? '<br /><span class="bx-muted">' . self::h($os) . '</span>' : '') . ($pending && ($ips = trim(implode(' / ', array_unique(array_filter(array((string)(isset($row['LocalIP']) ? $row['LocalIP'] : ''), (string)(isset($row['LastIP']) ? $row['LastIP'] : '')))))) ) !== '' ? '<br /><span class="bx-muted bx-mono">' . self::h($ips) . '</span>' : '') . self::bench_badge($row['SystemID'], $row['BenchID']) . '</td>';
		$pills = phoromatic_ui::pill($st['tone'], $st['state'] === 'other' ? phoromatic_task_html($st['label']) : self::h($st['label']), false, $st['state'] === 'other');
		foreach($st['flags'] as $f)
		{
			$pills .= ' ' . phoromatic_ui::pill($f['tone'], self::h($f['label']), true);
		}
		$html .= '<td>' . $pills . '</td><td>';
		if($pending)
		{
			if(isset($row['AdoptionCandidate']) && $row['AdoptionCandidate'] !== null && $row['AdoptionCandidate'] !== '')
			{
				$html .= phoromatic_system_admin::adoption_buttons($row['SystemID'], $row['NetworkMAC'], $row['CandidateTitle'], isset($row['CandidateLastCommunication']) ? $row['CandidateLastCommunication'] : null);
			}
		}
		else
		{
			$task = $st['state'] === 'other' ? '' : phoromatic_task_html($row['CurrentTask']);
			$extra = array();
			$left = phoromatic_server::estimated_time_remaining_string($row['EstimatedTimeForTask'], $row['LastCommunication']);
			if($st['state'] === 'running')
			{
				$pct = phoromatic_status::clamp_percent($row['TaskPercentComplete']);
				$extra[] = ($pct > 0 ? $pct . '% done' : '') . ($left !== null ? ($pct > 0 ? ' &middot; ' : '') . self::h($left) : '');
			}
			if(!empty($row['CurrentProcessSchedule']) && (int)$row['CurrentProcessSchedule'] > 0)
			{
				$extra[] = '<a href="?schedules/' . (int)$row['CurrentProcessSchedule'] . '">' . phoromatic_task_html(phoromatic_server::schedule_id_to_name((int)$row['CurrentProcessSchedule'])) . '</a>';
			}
			else if(!empty($row['CurrentProcessTicket']) && (int)$row['CurrentProcessTicket'] > 0)
			{
				$extra[] = '<a href="/?benchmark/' . (int)$row['CurrentProcessTicket'] . '/&amp;view_log=' . $id . '">' . phoromatic_task_html(phoromatic_server::ticket_id_to_name((int)$row['CurrentProcessTicket'])) . '</a>';
			}
			foreach($st['flags'] as $f)
			{
				if($f['key'] === 'acceptance' && is_array($f['detail']) && !empty($f['detail']['tests']))
				{
					$tests = array();
					foreach($f['detail']['tests'] as $t)
					{
						$tests[] = $t['ref'] . ' ' . $t['version'];
					}
					$extra[] = 'Waits for someone at the machine to accept: ' . self::h(implode(', ', $tests));
				}
				else if($f['key'] === 'not_set_up')
				{
					$extra[] = self::h(phoromatic_catalog_sched::fix_text($row));
				}
			}
			$extra = array_filter($extra, function($e) { return $e !== ''; });
			if($task === '' && empty($extra) && $st['state'] === 'idle')
			{
				$next = phoromatic_server::time_to_next_scheduled_job($_SESSION['AccountID'], $row['SystemID']);
				if($next > 0)
				{
					$extra[] = 'Next job in ' . ($next > 600 ? round($next / 60) . ' hours' : $next . ' minutes');
				}
			}
			$html .= $task . (!empty($extra) ? ($task !== '' ? '<br />' : '') . '<span class="bx-muted">' . implode('</span><br /><span class="bx-muted">', $extra) . '</span>' : '');
		}
		return $html . '</td><td>' . phoromatic_ui::age($st['age_seconds'], $st['late']) . '</td><td>' . self::engine_html($row) . '</td></tr>';
	}
	// Create a group, the groups and their members, the editing matrix, remove a group and retire inactive systems (administrators and users, not viewers)
	protected static function groups_section($a)
	{
		$out = '<section class="bx-card" aria-labelledby="grp-h"><div class="bx-card__head"><h2 class="bx-h2" id="grp-h">System Groups</h2></div>
			<p>System groups make it very easy to organize multiple test systems for targeting by test schedules. You can always add/remove systems to groups, create new groups, and add systems to multiple groups. After creating a group and adding systems to the group, you can begin targeting tests against a particular group of systems. Systems can always be added/removed from groups later and a system can belong to multiple groups.</p>
			<form name="new_group_form" id="new_group_form" action="?systems" method="post" onsubmit="return phoromatic_new_group(this);">' . write_token_in_form() . '
			<div class="bx-field"><label for="f-newgroup">New Group Name</label><input type="text" id="f-newgroup" name="new_group" value="" /></div>
			<div class="bx-field"><label for="f-groupsys">Select System(s) To Add To Group</label><select id="f-groupsys" name="systems_for_group[]" multiple="multiple">';
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID FROM phoromatic_systems WHERE AccountID = :account_id AND State >= 0 AND DeletedOn IS NULL ORDER BY Title ASC');
		$stmt->bindValue(':account_id', $a);
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$out .= '<option value="' . self::h($row['SystemID']) . '">' . self::h($row['Title']) . '</option>';
		}
		$out .= '</select></div><div class="bx-actions"><input type="submit" value="Create Group" class="bx-btn bx-btn--primary" /></div></form></section>';

		$stmt = phoromatic_server::$db->prepare('SELECT GroupName FROM phoromatic_groups WHERE AccountID = :account_id ORDER BY GroupName ASC');
		$stmt->bindValue(':account_id', $a);
		$result = $stmt->execute();
		$all_groups = array();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$all_groups[] = $row['GroupName'];
		}
		if(empty($all_groups))
		{
			return $out;
		}

		$out .= '<section class="bx-card" aria-labelledby="cur-h"><div class="bx-card__head"><h2 class="bx-h2" id="cur-h">Current System Groups</h2></div><ul class="bx-linklist">';
		foreach($all_groups as $group)
		{
			$stmt_count = phoromatic_server::$db->prepare('SELECT COUNT(SystemID) AS system_count FROM phoromatic_systems WHERE AccountID = :account_id AND State >= 0 AND Groups LIKE :group');
			$stmt_count->bindValue(':account_id', $a);
			$stmt_count->bindValue(':group', '%#' . $group . '#%');
			$result_count = $stmt_count->execute();
			$row_count = $result_count ? $result_count->fetchArray(SQLITE3_ASSOC) : false;
			$n = $row_count && isset($row_count['system_count']) ? (int)$row_count['system_count'] : 0;
			$out .= '<li><strong>' . self::h($group) . '</strong><span class="bx-list__end bx-muted">' . $n . ' System' . ($n != 1 ? 's' : '') . '</span></li>';
		}
		$out .= '</ul></section>';

		$out .= '<section class="bx-card" id="group_edit" aria-labelledby="ged-h"><div class="bx-card__head"><h2 class="bx-h2" id="ged-h">System Group Editing</h2></div><form action="' . htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES) . '" name="update_groups" method="post">' . write_token_in_form() . '<input type="hidden" name="system_group_update"  value="1" />';
		$out .= '<div class="bx-table-wrap" role="region" aria-labelledby="ged-h" tabindex="0"><table class="bx-table"><thead><tr><th></th>';
		foreach($all_groups as $group)
		{
			$out .= '<th>' . self::h($group) . '</th>';
		}
		$out .= '</tr></thead><tbody>';
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, Groups FROM phoromatic_systems WHERE AccountID = :account_id AND State >= 0 AND DeletedOn IS NULL ORDER BY Title ASC');
		$stmt->bindValue(':account_id', $a);
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$out .= '<tr><th>' . self::h($row['Title']) . '<input type="hidden" name="groups_' . self::h($row['SystemID']) . '[]" value="" /></th>';
			foreach($all_groups as $group)
			{
				$checked = stripos((string)$row['Groups'], '#' . $group . '#') !== false ? 'checked="checked" ' : null;
				$out .= '<td><input type="checkbox" name="groups_' . self::h($row['SystemID']) . '[]" value="' . self::h($group) . '" ' . $checked . 'aria-label="' . self::h($row['Title'] . ' in ' . $group) . '" /></td>';
			}
			$out .= '</tr>';
		}
		$out .= '</tbody></table></div><p><input name="submit" value="Update Groups" type="submit" class="bx-btn bx-btn--primary" /></p></form></section>';

		$out .= '<section class="bx-card" aria-labelledby="rg-h"><div class="bx-card__head"><h2 class="bx-h2" id="rg-h">Remove A Group</h2></div><p>Removing a group is a permanent action that cannot be undone.</p>';
		$out .= '<form action="' . htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES) . '" name="remove_group" method="post">' . write_token_in_form() . '<div class="bx-field"><label for="remove_group">Group</label><select name="remove_group" id="remove_group">';
		foreach($all_groups as $group)
		{
			$out .= '<option value="' . self::h($group) . '">' . self::h($group) . '</option>';
		}
		$out .= '</select></div><p><input name="submit" value="Remove Group" type="submit" class="bx-btn bx-btn--danger" /></p></form></section>';
		$out .= '<section class="bx-card" aria-labelledby="ri-h"><div class="bx-card__head"><h2 class="bx-h2" id="ri-h">Retire Inactive Systems</h2></div><p>This option will soft-delete systems that have not communicated with this Phoromatic Server in more than one week (7 days).</p>';
		$out .= '<form action="' . htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES) . '" name="remove_inactive" method="post">' . write_token_in_form() . '<input type="hidden" name="remove_inactive_systems" value="7" /><p><input name="submit" value="Remove Inactive Systems" type="submit" class="bx-btn" /></p></form></section>';
		return $out;
	}
}

?>
