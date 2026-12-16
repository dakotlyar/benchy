<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2015 - 2022, Phoronix Media
	Copyright (C) 2015 - 2022, Michael Larabel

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

class phoromatic_benchmark implements pts_webui_interface
{
	public static function page_title()
	{
		return 'One-Time Benchmark Run';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	protected static function results_table($ticket_id, $now)
	{
		// the results a ticket produced: the checkbox, row and select-all ids are the ones phoromatic.js reads
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, ScheduleID, PPRID, UploadTime, TimesViewed FROM phoromatic_results WHERE AccountID = :account_id AND BenchmarkTicketID = :ticket_id ORDER BY UploadTime DESC');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$stmt->bindValue(':ticket_id', $ticket_id);
		$rs = $stmt->execute();
		$rows = '';
		$results = 0;
		while($rs && $r = $rs->fetchArray())
		{
			$p = phoromatic_ui::h($r['PPRID']);
			$up = strtotime((string)$r['UploadTime']);
			$rows .= '<tr id="result_select_' . $p . '"><td><input type="checkbox" id="result_compare_checkbox_' . $p . '" onclick="javascript:phoromatic_checkbox_toggle_result_comparison(\'' . $p . '\');" onchange="return false;" aria-label="Select this result" /></td><td class="bx-trunc"><a href="?result/' . phoromatic_ui::h(rawurlencode($r['PPRID'])) . '">' . phoromatic_task_html($r['Title']) . '</a></td><td class="bx-trunc">' . phoromatic_ui::h(phoromatic_server::system_id_to_name($r['SystemID'])) . '</td><td>' . phoromatic_ui::age($up === false ? null : max(0, $now - $up), false, $now) . '</td><td>' . (int)$r['TimesViewed'] . ' views</td></tr>';
			$results++;
		}
		$html = '<section class="bx-card bx-card--flush" aria-labelledby="tr-h"><div class="bx-card__head"><h2 class="bx-h2" id="tr-h">Test Results <span class="bx-count">' . $results . '</span></h2></div>';
		if($results == 0)
		{
			return $html . '<p class="bx-muted">No results have come back for this ticket yet.</p></section>';
		}
		return $html . '<div class="bx-table-wrap" role="region" aria-labelledby="tr-h" tabindex="0"><table class="bx-table"><thead><tr><th>' . ($results > 3 ? '<input type="checkbox" id="global_checkbox" onclick="javascript:phoromatic_toggle_checkboxes_on_page(this);" onchange="return false;" aria-label="Select all results" />' : '<span class="bx-vh">Select</span>') . '</th><th>Result</th><th>System</th><th>Uploaded</th><th>Viewed</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
	}
	// The head of a native ticket, its payload and what each target has done
	protected static function native_ticket_page($row, $notes)
	{
		$h = function($t) { return phoromatic_ui::h($t); };
		$account_id = $_SESSION['AccountID'];
		$tid = (int)$row['TicketID'];
		$out = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?benchmark/all">Benchmark tickets</a><span aria-current="page">' . phoromatic_ui::title($row['Title']) . '</span></nav>';
		$actions = '';
		if(!PHOROMATIC_USER_IS_VIEWER)
		{
			$actions = '<div class="bx-actions">' . phoromatic_post_button('/?benchmark/' . $tid, 'Repeat Ticket', array('ticket_action' => 'repeat')) . phoromatic_post_button('/?benchmark/' . $tid, 'Remove Ticket', array('ticket_action' => 'remove')) . ($row['State'] > 0 ? phoromatic_post_button('/?benchmark/' . $tid, 'End Ticket', array('ticket_action' => 'disable')) : '') . '</div>';
		}
		$modified = strtotime((string)$row['LastModifiedOn']);
		$out .= '<div class="bx-pagehead"><div><h1 class="bx-title">' . phoromatic_ui::title($row['Title']) . ' ' . phoromatic_ui::pill($row['State'] > 0 ? 'info' : 'na', $row['State'] > 0 ? 'Active' : 'Ended') . ' ' . phoromatic_ui::pill('neutral', 'Native') . '</h1>' . ((string)$row['Description'] !== '' ? '<p class="bx-lede">' . $h($row['Description']) . '</p>' : '') . '</div>' . $actions . '</div>' . $notes;
		$out .= '<section class="bx-card" aria-labelledby="bt-h"><div class="bx-card__head"><h2 class="bx-h2" id="bt-h">Ticket</h2></div><dl class="bx-facts">' .
			'<dt>Created</dt><dd>' . ($modified !== false && !empty($row['LastModifiedOn']) ? $h(date('j F Y \a\t H:i', $modified)) . ' by <strong>' . $h($row['LastModifiedBy']) . '</strong>' : '<span class="bx-muted">not recorded</span>') . '</dd>' .
			'<dt>Last issued</dt><dd>' . $h(date('j F Y \a\t H:i', (int)$row['TicketIssueTime'])) . '</dd>' .
			((string)$row['SuiteToRun'] !== '' ? '<dt>Suite</dt><dd><strong>' . $h($row['SuiteToRun']) . '</strong></dd>' : '') . '</dl></section>';

		$offer = phoromatic_native_suites::offer($account_id);
		$payload = '';
		foreach(phoromatic_native_suites::expanded_rows($account_id, (int)$row['ScheduleID']) as $r)
		{
			$payload .= '<li><strong>' . $h(phoromatic_native_suites::title_of($offer, $r['Ref'])) . '</strong> <span class="bx-mono">[' . $h($r['Ref']) . ']</span> <span class="bx-muted">' . ((string)$r['Version'] !== '' ? 'version ' . $h($r['Version']) : 'newest version') . '</span></li>';
		}
		$out .= '<section class="bx-card" aria-labelledby="bp-h"><div class="bx-card__head"><h2 class="bx-h2" id="bp-h">Ticket Payload</h2></div>' . ($payload === '' ? '<p class="bx-muted">No tests: the suite is empty or gone.</p>' : '<ul class="bx-list bx-scroll">' . $payload . '</ul>') . '</section>';

		$targets = '';
		foreach(phoromatic_tickets::statuses($account_id, $row) as $system_id => $s)
		{
			$targets .= '<tr><td><a href="?systems/' . $h($system_id) . '">' . phoromatic_ui::title($s['title']) . '</a></td><td>' . ($s['reason'] !== '' ? phoromatic_ui::pill_reason($s['tone'], $s['text'], $s['reason']) : phoromatic_ui::pill($s['tone'], $h($s['text']), false, true)) . '</td><td>' . ($s['result'] !== null ? '<a href="?result/' . $h(rawurlencode($s['result'])) . '">Result</a>' : '') . '</td></tr>';
		}
		$out .= '<section class="bx-card bx-card--flush" aria-labelledby="bs-h"><div class="bx-card__head"><h2 class="bx-h2" id="bs-h">Systems</h2></div>' . ($targets === '' ? '<p class="bx-muted">No system is targeted now (the groups may be empty).</p>' : '<div class="bx-table-wrap" role="region" aria-labelledby="bs-h" tabindex="0"><table class="bx-table"><thead><tr><th>System</th><th>Latest request</th><th></th></tr></thead><tbody>' . $targets . '</tbody></table></div>') . '</section>';
		return $out . (PHOROMATIC_USER_IS_VIEWER ? '' : '<p class="bx-help">End stops new work; a job that is already running finishes. To run something different, remove this ticket and make a new one.</p>') . self::results_table($tid, time());
	}
	// ?benchmark: a new native ticket. $posted is what a refused save sent, so it stays on the form
	protected static function native_form($classic_offered, $error)
	{
		$h = function($t) { return phoromatic_ui::h($t); };
		$account_id = $_SESSION['AccountID'];
		$text = function($k) use ($h) { return isset($_POST[$k]) && is_string($_POST[$k]) ? $h($_POST[$k]) : ''; };
		$ticked = function($k, $v) { return isset($_POST[$k]) && is_array($_POST[$k]) && in_array($v, $_POST[$k], true) ? ' checked="checked"' : ''; };
		$check = function($name, $value, $label, $extra = '', $off = false) use ($h, $ticked)
		{
			return '<label class="bx-check"><input type="checkbox" name="' . $name . '[]" value="' . $h($value) . '"' . ($off ? ' disabled="disabled"' : $ticked($name, $value)) . ' /> ' . $label . $extra . '</label>';
		};
		$out = '<div class="bx-pagehead"><div><h1 class="bx-title">Run A Benchmark</h1><p class="bx-lede">Runs a suite or some tests on the systems you pick, the next time each of them checks in. For work on a timetable use <a href="?schedules">benchmark schedules</a>.</p></div></div>';
		if($classic_offered)
		{
			$out .= '<p>Engine: <strong>Native (default)</strong> &middot; <a href="?benchmark/classic">Classic (PHP)</a></p>';
		}
		if($error !== null)
		{
			$out .= phoromatic_ui::message('error', $h($error), '', null, true);
		}
		$out .= '<form action="/?benchmark" method="post" class="bx-form">' . write_token_in_form() . '<input type="hidden" name="ticket_engine" value="native" />';
		$out .= '<section class="bx-card" aria-labelledby="b-name-h"><div class="bx-card__head"><h2 class="bx-h2" id="b-name-h">Name</h2></div>' .
			'<div class="bx-field"><label for="benchmark_title">Title</label><p class="bx-help">The name of the result.</p><input type="text" name="benchmark_title" id="benchmark_title" required="required" maxlength="120" value="' . $text('benchmark_title') . '" /></div>' .
			'<div class="bx-field"><label for="benchmark_description">Description <span class="bx-sub">(optional)</span></label><textarea name="benchmark_description" id="benchmark_description" cols="50" rows="3">' . $text('benchmark_description') . '</textarea></div></section>';

		$suites = '';
		foreach(phoromatic_native_suites::all($account_id) as $s)
		{
			$suites .= '<option value="' . (int)$s['SuiteID'] . '"' . ($text('native_suite') === (string)(int)$s['SuiteID'] ? ' selected="selected"' : '') . '>' . $h($s['Title']) . ' (' . (int)$s['MemberCount'] . ')</option>';
		}
		$offer = phoromatic_native_suites::offer($account_id);
		$by_category = array();
		foreach(array_merge($offer['catalog'], $offer['reported']) as $ref => $t)
		{
			$extra = ' <span class="bx-muted">' . $h(implode(', ', isset($t['versions']) ? $t['versions'][$t['order'][0]]['platforms'] : $t['platforms'])) . '</span>' .
				($t['admin'] ? ' ' . phoromatic_ui::pill('warn', 'Needs administrator', true) : '') . ($t['block'] !== null ? ' <span class="bx-muted">' . $h($t['block']) . '</span>' : '');
			$by_category[$t['cat']][] = $check('native_tests', $t['ref'], $h($t['title']), $extra, $t['block'] !== null);
		}
		$tests = '';
		foreach(phoromatic_native_taxonomy::$categories as $key => $label)
		{
			if(isset($by_category[$key]))
			{
				$tests .= '<fieldset class="bx-fieldset"><legend>' . $h($label) . '</legend><div class="bx-checks">' . implode('', $by_category[$key]) . '</div></fieldset>';
			}
		}
		$out .= '<section class="bx-card" aria-labelledby="b-what-h"><div class="bx-card__head"><h2 class="bx-h2" id="b-what-h">What To Run</h2></div><p class="bx-help">Pick a suite, or tick tests. Ticked tests run their newest version with default options; for other options or a pinned version, <a href="?local_suites">build a suite</a>.</p>';
		$out .= '<div class="bx-field"><label for="native_suite">Suite</label><select name="native_suite" id="native_suite"><option value="">(none: pick tests below)</option>' . $suites . '</select></div>';
		$out .= ($tests === '' ? '<p class="bx-muted">No tests are available yet: none has been imported from a catalog or reported by a system.</p>' : $tests) . '</section>';

		$systems = '';
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, EnginePolicy, LastCommunication FROM phoromatic_systems WHERE AccountID = :a AND State >= 0 AND DeletedOn IS NULL ORDER BY Title ASC');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$seen = strtotime((string)$row['LastCommunication']);
			$extra = ' <span class="bx-muted">last seen ' . phoromatic_ui::age($seen === false ? null : time() - $seen) . '</span>' . ($row['EnginePolicy'] !== 'native' ? ' ' . phoromatic_ui::pill('warn', 'On the PHP engine, won\'t run this', true) : '');
			$systems .= $check('run_on_systems', $row['SystemID'], $h($row['Title']), $extra);
		}
		$groups = '';
		$stmt = phoromatic_server::$db->prepare('SELECT GroupName FROM phoromatic_groups WHERE AccountID = :a ORDER BY GroupName ASC');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$groups .= $check('run_on_groups', $row['GroupName'], $h($row['GroupName']));
		}
		$out .= '<section class="bx-card" aria-labelledby="b-targets-h"><div class="bx-card__head"><h2 class="bx-h2" id="b-targets-h">System Targets</h2></div>' .
			($systems === '' ? '<p class="bx-muted">There are no systems yet. <a href="?systems">Add a system</a> first, then come back to pick it.</p>' : '<fieldset class="bx-fieldset"><legend>Systems</legend><div class="bx-checks">' . $systems . '</div></fieldset>') .
			($groups === '' ? '' : '<fieldset class="bx-fieldset"><legend>Groups</legend><div class="bx-checks">' . $groups . '</div></fieldset>') . '</section>';
		return $out . '<div class="bx-actions"><a class="bx-btn" href="?schedules">Cancel</a><input type="submit" value="Run Benchmark" class="bx-btn bx-btn--primary" /></div></form>';
	}
	protected static function ticket_page($PATH, $row, $notes)
	{
		$now = time();
		$h = function($t) { return phoromatic_ui::h($t); };
		$tid = (int)$PATH[0];
		$out = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?benchmark/all">Benchmark tickets</a><span aria-current="page">' . phoromatic_ui::title($row['Title']) . '</span></nav>';
		$actions = '';
		if(!PHOROMATIC_USER_IS_VIEWER)
		{
			$actions = '<div class="bx-actions">' . phoromatic_post_button('/?benchmark/' . $tid, 'Repeat Ticket', array('ticket_action' => 'repeat')) . phoromatic_post_button('/?benchmark/' . $tid, 'Remove Ticket', array('ticket_action' => 'remove')) . ($row['State'] > 0 ? phoromatic_post_button('/?benchmark/' . $tid, 'End Ticket', array('ticket_action' => 'disable')) : '') . '</div>';
		}
		$modified = strtotime((string)$row['LastModifiedOn']);
		$out .= '<div class="bx-pagehead"><div><h1 class="bx-title">' . phoromatic_ui::title($row['Title']) . ' ' . phoromatic_ui::pill($row['State'] > 0 ? 'info' : 'na', $row['State'] > 0 ? 'Active' : 'Ended') . ' ' . phoromatic_ui::pill('neutral', 'Classic (PHP)') . '</h1>' . ((string)$row['Description'] !== '' ? '<p class="bx-lede">' . $h($row['Description']) . '</p>' : '') . '</div>' . $actions . '</div>' . $notes;
		$out .= '<section class="bx-card" aria-labelledby="bt-h"><div class="bx-card__head"><h2 class="bx-h2" id="bt-h">Ticket</h2></div><dl class="bx-facts">' .
			'<dt>Created</dt><dd>' . ($modified !== false && !empty($row['LastModifiedOn']) ? $h(date('j F Y \a\t H:i', $modified)) . ' by <strong>' . $h($row['LastModifiedBy']) . '</strong>' : '<span class="bx-muted">not recorded</span>') . '</dd>' .
			'<dt>Last issued</dt><dd>' . ((int)$row['TicketIssueTime'] > 0 ? $h(date('j F Y \a\t H:i', (int)$row['TicketIssueTime'])) : '<span class="bx-muted">never</span>') . '</dd>' .
			'<dt>Suite</dt><dd><strong>' . $h($row['SuiteToRun']) . '</strong></dd></dl></section>';

		$targets = '';
		if(!empty($row['RunTargetSystems']))
		{
			foreach(explode(',', $row['RunTargetSystems']) as $system_id)
			{
				$targets .= '<li><a href="?systems/' . $h($system_id) . '">' . $h(phoromatic_server::system_id_to_name($system_id)) . '</a></li>';
			}
		}
		if(!empty($row['RunTargetGroups']))
		{
			foreach(explode(',', $row['RunTargetGroups']) as $group)
			{
				if(empty($group))
					continue;

				$targets .= '<li><strong>' . $h($group) . '</strong> <span class="bx-muted">group</span></li>';

				$stmt = phoromatic_server::$db->prepare('SELECT SystemID FROM phoromatic_systems WHERE AccountID = :account_id AND Groups LIKE :sgroup AND State > 0 ORDER BY Title ASC');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt->bindValue(':sgroup', '%#' . $group . '#%');
				$result = $stmt->execute();

				while($result && $g = $result->fetchArray())
				{
					$targets .= '<li><a href="?systems/' . $h($g['SystemID']) . '">' . $h(phoromatic_server::system_id_to_name($g['SystemID'])) . '</a></li>';
				}
			}
		}
		if($targets !== '')
		{
			$out .= '<section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">System Targets</h2></div><ul class="bx-list">' . $targets . '</ul></section>';
		}
		if(!empty($row['EnvironmentVariables']))
		{
			$env = '';
			foreach(explode(';', $row['EnvironmentVariables']) as $e)
			{
				$env .= '<li><strong class="bx-mono">' . $h($e) . '</strong></li>';
			}
			$out .= '<section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">Environment</h2></div><ul class="bx-list">' . $env . '</ul></section>';
		}

		$payload = '';
		$xml_path = phoromatic_server::find_suite_file($_SESSION['AccountID'], $row['SuiteToRun']);
		if(is_file($xml_path))
		{
			$test_suite = new pts_test_suite($xml_path);
			foreach($test_suite->get_contained_test_result_objects() as $tro)
			{
				$payload .= '<li><strong>' . $h($tro->test_profile->get_title()) . '</strong> <span class="bx-mono">[' . $h($tro->test_profile->get_identifier()) . ']</span><br /><span class="bx-muted">' . $h($tro->get_arguments_description()) . '</span></li>';
			}
		}
		$out .= '<section class="bx-card" aria-labelledby="bp-h"><div class="bx-card__head"><h2 class="bx-h2" id="bp-h">Ticket Payload</h2></div><p>This ticket runs the <strong>' . $h($row['SuiteToRun']) . '</strong> test suite' . ($payload === '' ? '.' : ':') . '</p>' . ($payload === '' ? '' : '<ul class="bx-list bx-scroll">' . $payload . '</ul>') . '</section>';

		if(strpos($row['EnvironmentVariables'], 'PTS_CONCURRENT_TEST_RUNS') !== false)
		{
			// Both names become file names: the ticket from the raw URI is decoded before it is checked, and view_log (from the query or a
			// form) must be one plain name, so a log of another account cannot be named
			$log_ticket = phoromatic_tenant_path::uri_segment((string)$PATH[0]);
			$log_system = isset($_REQUEST['view_log']) ? phoromatic_tenant_path::segment($_REQUEST['view_log']) : false;
			if($log_ticket !== false && $log_system !== false && is_file(phoromatic_server::phoromatic_account_stress_log_path($_SESSION['AccountID'], $log_ticket) . $log_system . '.log'))
			{
				$log_text = PHP_EOL . file_get_contents(phoromatic_server::phoromatic_account_stress_log_path($_SESSION['AccountID'], $log_ticket) . $log_system . '.log');
				// the log is plain text: escape it, then bold the "##" and "[...]" heading lines
				$log_html = $h($log_text);
				$log_html = preg_replace('/^(##.*)$/m', '<strong>$1</strong>', $log_html);
				$log_html = preg_replace('/^(\[[^\]\n]*\])/m', '<strong>$1</strong>', $log_html);
				$out .= '<section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">Stress Log For: ' . $h(phoromatic_server::system_id_to_name($log_system)) . '</h2><a href="?benchmark/' . $tid . '#stress_logs">View Other System Logs</a></div><pre class="bx-prop bx-scroll">' . $log_html . '</pre></section>';
			}
			else
			{
				$logs = '';
				$count = 0;
				foreach($log_ticket === false ? array() : pts_file_io::glob(phoromatic_server::phoromatic_account_stress_log_path($_SESSION['AccountID'], $log_ticket) . '*.log') as $log_file)
				{
					$sys_id = basename($log_file, '.log');
					$logs .= '<li><a href="?benchmark/' . $tid . '/&view_log=' . $h(rawurlencode($sys_id)) . '">' . $h(phoromatic_server::system_id_to_name($sys_id)) . '</a></li>';
					$count++;
				}
				$out .= '<section class="bx-card" id="stress_logs"><div class="bx-card__head"><h2 class="bx-h2">Stress Run Logs</h2></div>' . ($count == 0 ? '<p class="bx-muted">No logs are available yet.</p>' : '<ul class="bx-list">' . $logs . '</ul>') . '</section>';
			}
		}
		else
		{
			$out .= self::results_table($tid, $now);
		}
		return $out;
	}
	protected static function option_box($has_edit, $inner)
	{
		return '<section class="bx-card"><details class="bx-details"><summary>Advanced options</summary><div id="env_var_options"><p>The advanced options require the Phoromatic clients be on the latest Benchy (10.8 or newer / Git). See the Benchy documentation for more information on these environment variables / advanced options.</p>' . $inner . '</div></details></section>';
	}
	public static function render_page_process($PATH)
	{
		$h = function($t) { return phoromatic_ui::h($t); };
		// A viewer reads tickets (?benchmark/all and ?benchmark/<id>) but starts nothing: the form paths say so and process nothing
		if(PHOROMATIC_USER_IS_VIEWER && !(!empty($PATH[0]) && ($PATH[0] == 'all' || is_numeric($PATH[0]))))
		{
			echo phoromatic_webui_header_logged_in();
			echo phoromatic_webui_bare('<div class="bx-pagehead"><div><h1 class="bx-title">Run A Benchmark</h1><p class="bx-lede">Your account can view results but can\'t start benchmarks.</p></div></div>');
			echo phoromatic_webui_footer();
			return;
		}
		$is_new = true;
		$e_schedule = false;
		$form_error = null;
		if(!empty($PATH[0]) && $PATH[0] == 'all')
		{
			$main = '<nav class="bx-crumbs" aria-label="Breadcrumb">' . (PHOROMATIC_USER_IS_VIEWER ? '<a href="?schedules">Schedules</a>' : '<a href="?benchmark">Run a benchmark</a>') . '<span aria-current="page">Past tickets</span></nav><div class="bx-pagehead"><div><h1 class="bx-title">Past Benchmark Tickets</h1></div></div>';
			$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_benchmark_tickets WHERE AccountID = :account_id AND State >= 0 ORDER BY TicketIssueTime DESC');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$result = $stmt->execute();
			$list = '';

			while($result && $row = $result->fetchArray())
			{
				$list .= '<li><a href="?benchmark/' . (int)$row['TicketID'] . '">' . phoromatic_ui::title($row['Title']) . '</a> ' . phoromatic_ui::pill('neutral', phoromatic_tickets::is_native($row) ? 'Native' : 'Classic (PHP)', true) . ((int)$row['TicketIssueTime'] > 0 ? ' <span class="bx-muted">issued ' . $h(date('j M Y H:i', (int)$row['TicketIssueTime'])) . '</span>' : '') . '</li>';
			}
			$main .= '<section class="bx-card">' . ($list === '' ? '<div class="bx-empty"><p class="bx-empty__title">No benchmark tickets yet</p>' . (PHOROMATIC_USER_IS_VIEWER ? '' : '<p><a class="bx-btn bx-btn--primary" href="?benchmark">Run a benchmark</a></p>') . '</div>' : '<ul class="bx-list">' . $list . '</ul>') . '</section>';
		}
		else if(!empty($PATH[0]) && is_numeric($PATH[0]))
		{
			$PATH[0] = (int)$PATH[0];
			$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_benchmark_tickets WHERE AccountID = :account_id AND TicketID = :ticket_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':ticket_id', $PATH[0]);
			$result = $stmt->execute();
			$row = $result->fetchArray();

			if(empty($row))
			{
				$main = '<div class="bx-empty"><h1 class="bx-empty__title">Ticket not found</h1><p><a href="?benchmark/all">All benchmark tickets</a></p></div>';
			}
			else
			{
				$ticket_action = !PHOROMATIC_USER_IS_VIEWER && isset($_POST['ticket_action']) && is_string($_POST['ticket_action']) ? $_POST['ticket_action'] : null;
				if(phoromatic_tickets::is_native($row))
				{
					$notes = '';
					if($ticket_action !== null && phoromatic_post_allowed())
					{
						$aid = $_SESSION['AccountID'];
						$why = $ticket_action === 'repeat' ? phoromatic_tickets::repeat($aid, $PATH[0]) : ($ticket_action === 'disable' ? phoromatic_tickets::end($aid, $PATH[0]) : ($ticket_action === 'remove' ? phoromatic_tickets::remove($aid, $PATH[0]) : 'Unknown action.'));
						if($why === null && $ticket_action === 'remove')
						{
							phoromatic_ui::flash('ok', 'Benchmark removed.');
							header('Location: /?benchmark');
							return;
						}
						$notes = $why !== null ? phoromatic_ui::message('error', $h($why), '', null, true) : '';
					}
					// read again after a change ($row itself stays the database's row: the path lint follows it to find_suite_file below)
					$main = self::native_ticket_page($ticket_action === null ? $row : phoromatic_tickets::ticket($_SESSION['AccountID'], $PATH[0]), $notes);
				}
				else
				{
				if($ticket_action === 'remove' && phoromatic_post_allowed())
				{
					$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_benchmark_tickets WHERE AccountID = :account_id AND TicketID = :ticket_id');
					$stmt->bindValue(':account_id', $_SESSION['AccountID']);
					$stmt->bindValue(':ticket_id', $PATH[0]);
					$result = $stmt->execute();
					phoromatic_ui::flash('ok', 'Benchmark removed.');
					header('Location: /?benchmark');
					return;
				}
				else if($ticket_action === 'repeat' && phoromatic_post_allowed())
				{
					$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_benchmark_tickets SET TicketIssueTime = :new_ticket_time, State = 1 WHERE AccountID = :account_id AND TicketID = :ticket_id');
					$stmt->bindValue(':account_id', $_SESSION['AccountID']);
					$stmt->bindValue(':ticket_id', $PATH[0]);
					$stmt->bindValue(':new_ticket_time', time());
					$result = $stmt->execute();
				}
				else if($ticket_action === 'disable' && phoromatic_post_allowed())
				{
					$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_benchmark_tickets SET State = 0 WHERE AccountID = :account_id AND TicketID = :ticket_id');
					$stmt->bindValue(':account_id', $_SESSION['AccountID']);
					$stmt->bindValue(':ticket_id', $PATH[0]);
					$result = $stmt->execute();
					$row['State'] = 0;
				}


				$main = self::ticket_page($PATH, $row, '');
				}
			}
		}
		else
		{
			// A ticket runs a Phoronix suite, so a new one is new work for that engine (R1): none is made while the server hides it. Old tickets are untouched.
			$pts_offered = phoromatic_server::pts_engine_offered();
			$native_posted = isset($_POST['ticket_engine']) && $_POST['ticket_engine'] === 'native';
			$native_error = null;
			$refused = 'Nothing was started: the form could not be verified (it may have been open too long, or came from another site). Open the page again and start the benchmark from there.';
			if($native_posted && !phoromatic_post_allowed())
			{
				$native_error = $refused;
			}
			if($native_posted && phoromatic_post_allowed())
			{
				$made = phoromatic_tickets::create($_SESSION['AccountID'], $_POST);
				if(isset($made['ticket']))
				{
					phoromatic_ui::flash('ok', 'Benchmark started.');
					header('Location: ?benchmark/' . $made['ticket']);
					return;
				}
				$native_error = $made['error'];
			}
			// the PHP form is at ?benchmark/classic; its posts are the ones that carry a suite_to_run
			$classic = !$native_posted && ((isset($PATH[0]) && $PATH[0] === 'classic') || isset($_POST['suite_to_run']));
			if(!$native_posted && $pts_offered && isset($_POST['benchmark_title']) && !empty($_POST['benchmark_title']))
			{
				$title = phoromatic_catalog_sched::strip_unsafe(phoromatic_get_posted_var('benchmark_title'));
				$description = phoromatic_get_posted_var('benchmark_description');
				$result_identifier = phoromatic_get_posted_var('benchmark_identifier');
				$suite_to_run = phoromatic_get_posted_var('suite_to_run');

				$form_error = null;
				if(!phoromatic_post_allowed())
				{
					$form_error = array('', $refused);
				}
				else if(strlen($title) < 3)
				{
					$form_error = array('benchmark_title', 'Title must be at least three characters.');
				}
				else if(strlen($result_identifier) < 3)
				{
					$form_error = array('benchmark_identifier', 'Identifier must be at least three characters.');
				}
				else if(strlen($suite_to_run) < 3)
				{
					$form_error = array('suite_to_run_identifier', 'You must specify a suite to run.');
				}

				if($form_error === null)
				{
				$run_target_systems = phoromatic_get_posted_var('run_on_systems', array());
				$run_target_groups = phoromatic_get_posted_var('run_on_groups', array());
				if(!is_array($run_target_systems)) $run_target_systems = array();
				if(!is_array($run_target_groups)) $run_target_groups = array();
				$run_target_systems = implode(',', phoromatic_system_admin::live_system_ids($_SESSION['AccountID'], $run_target_systems));
				$run_target_groups = implode(',', $run_target_groups);

				if($is_new)
				{
					do
					{
						$ticket_id = rand(10, 999999);
						$stmt = phoromatic_server::$db->prepare('SELECT TicketID FROM phoromatic_benchmark_tickets WHERE AccountID = :account_id AND TicketID = :ticket_id');
						$stmt->bindValue(':account_id', $_SESSION['AccountID']);
						$stmt->bindValue(':ticket_id', $ticket_id);
						$result = $stmt->execute();
						$matching_tickets = $result ? $result->fetchArray() : false;
					}
					while(!empty($matching_tickets));
				}

				$env_rejected = pts_env::rejected_posted_options('phoromatic');
				if(!empty($env_rejected))
				{
					phoromatic_error_page('Nothing Was Saved', 'A test option value cannot contain a semicolon (' . htmlspecialchars(implode(', ', $env_rejected)) . '). Go back, change it and save again.');
					return false;
				}
				$env_vars = array();

				if(is_numeric($_POST['PTS_CONCURRENT_TEST_RUNS']) && $_POST['PTS_CONCURRENT_TEST_RUNS'] > 0)
				{
					array_push($env_vars, 'PTS_CONCURRENT_TEST_RUNS=' . $_POST['PTS_CONCURRENT_TEST_RUNS']);
				}
				if(is_numeric($_POST['TOTAL_LOOP_TIME']) && $_POST['TOTAL_LOOP_TIME'] > 0)
				{
					array_push($env_vars, 'TOTAL_LOOP_TIME=' . $_POST['TOTAL_LOOP_TIME']);
				}

				foreach(pts_env::get_posted_options('phoromatic') as $ei => $ev)
				{
					array_push($env_vars, $ei . '=' . $ev);
				}

				$env_vars = implode(';', $env_vars);

				// Add benchmark
				$stmt = phoromatic_server::$db->prepare('INSERT OR REPLACE INTO phoromatic_benchmark_tickets (AccountID, TicketID, TicketIssueTime, Title, ResultIdentifier, SuiteToRun, Description, State, LastModifiedBy, LastModifiedOn, RunTargetGroups, RunTargetSystems, EnvironmentVariables) VALUES (:account_id, :ticket_id, :ticket_time, :title, :result_identifier, :suite_to_run, :description, :state, :modified_by, :modified_on, :run_target_groups, :run_target_systems, :environment_variables)');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt->bindValue(':ticket_id', $ticket_id);
				$stmt->bindValue(':ticket_time', time());
				$stmt->bindValue(':title', $title);
				$stmt->bindValue(':result_identifier', $result_identifier);
				$stmt->bindValue(':suite_to_run', $suite_to_run);
				$stmt->bindValue(':description', $description);
				$stmt->bindValue(':state', 1);
				$stmt->bindValue(':modified_by', $_SESSION['UserName']);
				$stmt->bindValue(':modified_on', phoromatic_server::current_time());
				$stmt->bindValue(':public_key', null); //  isset($public_key) ? $public_key :
				$stmt->bindValue(':run_target_groups', $run_target_groups);
				$stmt->bindValue(':run_target_systems', $run_target_systems);
				$stmt->bindValue(':environment_variables', $env_vars);
				$result = $stmt->execute();
				phoromatic_add_activity_stream_event('benchmark', $ticket_id, ($is_new ? 'added' : 'modified'));

				if($result)
				{
					phoromatic_ui::flash('ok', $is_new ? 'Benchmark started.' : 'Benchmark saved.');
					header('Location: ?benchmark/' . $ticket_id);
					return;
				}
				}
			}

			$main = '<div class="bx-pagehead"><div><h1 class="bx-title">' . ($is_new ? 'Run' : 'Edit') . ' A Benchmark</h1><p class="bx-lede">This page allows you to run a test suite -- consisting of a single or multiple test suites -- on a given set/group of systems right away at their next earliest possibility. This benchmark mode is an alternative to the <a href="?schedules">benchmark schedules</a> for repetitive/routine testing.</p></div></div>';
			$local_suites = array();
			foreach(pts_file_io::glob(phoromatic_server::phoromatic_account_suite_path($_SESSION['AccountID']) . '*/suite-definition.xml') as $xml_path)
			{
					$id = basename(dirname($xml_path));
					$test_suite = new pts_test_suite($xml_path);
					$local_suites[$test_suite->get_title() . ' - ' . $id] = $id;
			}
			$official_suites = pts_test_suites::suites_on_disk(false, true);

			if(!$classic)
			{
				$main = self::native_form($pts_offered, $native_error);
			}
			else if(!$pts_offered)
			{
				$main .= '<section class="bx-card"><p>New benchmark tickets use the PHP (Phoronix) engine, which is hidden on this server. A server administrator can turn it on under Server settings, <strong>Phoronix (PHP) engine</strong>: &ldquo;Offer it for new work too&rdquo;.</p></section>';
			}
			else if(empty($local_suites))
			{
				$main .= '<section class="bx-card"><div class="bx-empty"><p class="bx-empty__title">No suite to run yet</p><p>Before you can create a benchmark ticket you must first create a test suite with the tests you wish to run.</p><p><a class="bx-btn bx-btn--primary" href="?build_suite">Create a test suite</a></p></div></section>';
			}
			else
			{
				if($form_error !== null)
				{
					$main .= phoromatic_ui::message('error', $h($form_error[1]), 'Nothing was saved.', null, true);
				}
				$posted = function($k) { return isset($_POST[$k]) && is_string($_POST[$k]) ? $_POST[$k] : ''; };
				$err = function($field) use ($form_error, $h) { return $form_error !== null && $form_error[0] === $field ? ' aria-invalid="true" aria-describedby="' . $h($field) . '-err"' : ''; };
				$err_msg = function($field) use ($form_error, $h) { return $form_error !== null && $form_error[0] === $field ? '<p class="bx-error" id="' . $h($field) . '-err">' . $h($form_error[1]) . '</p>' : ''; };
				$main .= '<form action="' . $h($_SERVER['REQUEST_URI']) . '" name="run_benchmark" id="run_benchmark" method="post" enctype="multipart/form-data" onsubmit="return validate_run_benchmark();" class="bx-form">' . write_token_in_form();
				$main .= '<section class="bx-card" aria-labelledby="b-name-h"><div class="bx-card__head"><h2 class="bx-h2" id="b-name-h">Name</h2></div>
				<div class="bx-field"><label for="benchmark_title">Title</label><p class="bx-help" id="benchmark_title-help">The title is the name of the result file for this test run.</p>
				<input type="text" name="benchmark_title" value="' . (!$is_new ? $h($e_schedule['Title']) : $h($posted('benchmark_title'))) . '" id="benchmark_title" required="required"' . $err('benchmark_title') . ' />' . $err_msg('benchmark_title') . '</div>
				<div class="bx-field"><label for="benchmark_identifier">Test Run Identifier</label><p class="bx-help" id="benchmark_identifier-help">The test run identifier is the per-system name for the system(s) being benchmarked. The following variables may be used: <strong>.SYSTEM</strong>, <strong>.GROUP</strong>. Any custom per-user system variables set via the individual system pages can also be used.</p>
				<input type="text" name="benchmark_identifier" value="' . (!$is_new ? $h($e_schedule['Identifier']) : $h($posted('benchmark_identifier'))) . '" id="benchmark_identifier" required="required"' . $err('benchmark_identifier') . ' />' . $err_msg('benchmark_identifier') . '</div>
				<div class="bx-field"><label for="benchmark_description">Description <span class="bx-sub">(optional)</span></label><p class="bx-help">The description is an optional way to add more details about the intent or objective of this test run.</p>
				<textarea name="benchmark_description" id="benchmark_description" cols="50" rows="3">' . (!$is_new ? $h($e_schedule['Description']) : $h($posted('benchmark_description'))) . '</textarea></div></section>';
				$main .= '<section class="bx-card" aria-labelledby="b-suite-h"><div class="bx-card__head"><h2 class="bx-h2" id="b-suite-h">Test Suite To Run</h2></div><p class="bx-help"><a href="?build_suite">Build a suite</a> to add/select more tests to run or <a href="?local_suites">view local suites</a> for more information on a particular suite. A test suite is a set of test profiles to run in a pre-defined manner.</p>';
				$main .= '<div class="bx-field"><label for="suite_to_run_identifier">Suite</label><select name="suite_to_run" id="suite_to_run_identifier" onchange="phoromatic_show_basic_suite_details(\'\');"' . $err('suite_to_run_identifier') . '>';
				foreach(array_merge($local_suites, $official_suites) as $title => $id)
				{
					$main .= '<option value="' . $h($id) . '"' . ($posted('suite_to_run') === (string)$id ? ' selected="selected"' : '') . '>' . $h($title) . '</option>';
				}
				$main .= '</select>' . $err_msg('suite_to_run_identifier') . '</div>';
				$main .= '<div id="suite_details"></div></section>';
				$main .= '<section class="bx-card" aria-labelledby="b-targets-h"><div class="bx-card__head"><h2 class="bx-h2" id="b-targets-h">System Targets</h2></div><p class="bx-help">Select the systems that should be benchmarked at their next earliest convenience.</p>';

				$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID FROM phoromatic_systems WHERE AccountID = :account_id AND State >= 0 ORDER BY Title ASC');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$result = $stmt->execute();

				if(!$is_new)
				{
					$e_schedule['RunTargetSystems'] = explode(',', $e_schedule['RunTargetSystems']);
					$e_schedule['RunTargetGroups'] = explode(',', $e_schedule['RunTargetGroups']);
				}

				// what was ticked before a failed save stays ticked
				$posted_systems = isset($_POST['run_on_systems']) && is_array($_POST['run_on_systems']) ? array_filter($_POST['run_on_systems'], 'is_string') : array();
				$posted_groups = isset($_POST['run_on_groups']) && is_array($_POST['run_on_groups']) ? array_filter($_POST['run_on_groups'], 'is_string') : array();
				$have_targets = false;
				if($row = $result->fetchArray())
				{
					$have_targets = true;
					$main .= '<fieldset class="bx-fieldset"><legend>Systems</legend><div class="bx-checks">';
					do
					{
						$main .= '<label class="bx-check"><input type="checkbox" name="run_on_systems[]" value="' . $h($row['SystemID']) . '" ' . (($is_new ? in_array($row['SystemID'], $posted_systems) : in_array($row['SystemID'], $e_schedule['RunTargetSystems'])) ? 'checked="checked" ' : null) . '/> ' . $h($row['Title']) . '</label>';
					}
					while($row = $result->fetchArray());
					$main .= '</div></fieldset>';
				}

				$stmt = phoromatic_server::$db->prepare('SELECT GroupName FROM phoromatic_groups WHERE AccountID = :account_id ORDER BY GroupName ASC');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$result = $stmt->execute();

				if($row = $result->fetchArray())
				{
					$have_targets = true;
					$main .= '<fieldset class="bx-fieldset"><legend>Groups</legend><div class="bx-checks">';
					do
					{
						$main .= '<label class="bx-check"><input type="checkbox" name="run_on_groups[]" value="' . $h($row['GroupName']) . '" ' . (($is_new ? in_array($row['GroupName'], $posted_groups) : in_array($row['GroupName'], $e_schedule['RunTargetGroups'])) ? 'checked="checked" ' : null) . '/> ' . $h($row['GroupName']) . '</label>';
					}
					while($row = $result->fetchArray());
					$main .= '</div></fieldset>';
				}
				if(!$have_targets)
				{
					$main .= '<p class="bx-muted">There are no systems yet. <a href="?systems">Add a system</a> first, then come back to pick it.</p>';
				}

				$main .= '</section>
				<section class="bx-card" aria-labelledby="b-env-h"><div class="bx-card__head"><h2 class="bx-h2" id="b-env-h">Stress Testing</h2></div>
				<p class="bx-help">If you wish to test systems for stability/reliability rather than performance, use this option and specify the number of tests to run concurrently (two or more) and (optionally) for the total period of time to continue looping the benchmarks. These options are intended to just stress the system and will not record any benchmark results. From the command-line this testing mode can be used via the <em>benchy stress-run</em> sub-command.</p>
				<div class="bx-field"><label for="PTS_CONCURRENT_TEST_RUNS">Concurrent Number Of Test Processes</label><select name="PTS_CONCURRENT_TEST_RUNS" id="PTS_CONCURRENT_TEST_RUNS"><option value="0">Disabled</option>';
				for($i = 2; $i <= 24; $i++)
				{
					$main .= '<option value="' . $i . '"' . ($posted('PTS_CONCURRENT_TEST_RUNS') === (string)$i ? ' selected="selected"' : '') . '>' . $i . '</option>';
				}
				$main .= '</select></div>
				<div class="bx-field"><label for="TOTAL_LOOP_TIME">Force Loop Time</label><select name="TOTAL_LOOP_TIME" id="TOTAL_LOOP_TIME"><option value="0">Disabled</option>';
				$s = true;
				for($i = 5; $i < 60; $i += 5)
				{
					if($i > 15 && $i % 10 != 0)
					{
						continue;
					}
					$main .= '<option value="' . $i . '"' . ($posted('TOTAL_LOOP_TIME') === (string)$i ? ' selected="selected"' : '') . '>' . pts_strings::format_time($i, 'MINUTES') . '</option>';
				}
				for($i = 60; $i <= (30 * 24 * 60); $i += 60)
				{
					if($i > 10080)
					{
						// 7 days
						if(($i % 1440) != 0)
							continue;
					}
					else if($i > 480)
					{
						$s = !$s;
						if(!$s)
							continue;
					}

					$main .= '<option value="' . $i . '"' . ($posted('TOTAL_LOOP_TIME') === (string)$i ? ' selected="selected"' : '') . '>' . pts_strings::format_time($i, 'MINUTES') . '</option>';
				}
				$main .= '</select></div></section>';
				$main .= self::option_box(false, pts_env::get_html_options('phoromatic'));

				$main .= '<div class="bx-actions"><a class="bx-btn" href="?schedules">Cancel</a><input name="submit" value="' . ($is_new ? 'Run' : 'Edit') . ' Benchmark" type="submit" class="bx-btn bx-btn--primary" onclick="return pts_rmm_validate_schedule();" /></div>
					</form>';
			}
		}

		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_benchmark_tickets WHERE AccountID = :account_id AND State >= 0 AND TicketIssueTime > :time_cutoff ORDER BY TicketIssueTime DESC LIMIT 30');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$stmt->bindValue(':time_cutoff', (time() - (60 * 60 * 24 * 14)));
		$result = $stmt->execute();
		$right = '<h2 class="bx-h2">Benchmark Tickets</h2><ul class="bx-linklist">';

		while($result && $row = $result->fetchArray())
		{
			$right .= '<li><a href="?benchmark/' . (int)$row['TicketID'] . '">' . phoromatic_ui::title($row['Title']) . '</a></li>';
		}
		$right .= '<li><em><a href="?benchmark/all">View All Past Tickets</a></em></li>';
		$right .= '</ul>';

		echo phoromatic_webui_header_logged_in();
		echo phoromatic_webui_bare($main, phoromatic_webui_right_panel_logged_in($right));
		echo phoromatic_webui_footer();
	}
}

?>
