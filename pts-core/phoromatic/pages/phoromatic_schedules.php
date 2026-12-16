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

class phoromatic_schedules implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Test Schedules';
	}
	public static function page_header()
	{
		return null;
	}
	protected static function native_test_count($account_id, $schedule_id)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT COUNT(*) AS n FROM phoromatic_schedules_native_tests WHERE AccountID = :a AND ScheduleID = :s');
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':s', $schedule_id);
		$row = $stmt->execute()->fetchArray();
		return $row ? (int)$row['n'] : 0;
	}
	protected static function takes_pts_tests($account_id, $schedule_id)
	{
		if(phoromatic_server::pts_engine_offered())
		{
			return true;
		}
		$stmt = phoromatic_server::$db->prepare('SELECT COUNT(*) AS n FROM phoromatic_schedules_tests WHERE AccountID = :a AND ScheduleID = :s');
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':s', $schedule_id);
		$row = $stmt->execute()->fetchArray();
		return $row && $row['n'] > 0;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	// "today 13:00", "tomorrow 07:00", "Mon 13:00" or "12 Jan 13:00" for a timestamp, relative to $now
	protected static function when($ts, $now)
	{
		if($ts === null)
		{
			return '<span class="bx-muted">&mdash;</span>';
		}
		$day = date('Y-m-d', $ts);
		if($day === date('Y-m-d', $now))
		{
			$text = 'today ' . date('H:i', $ts);
		}
		else if($day === date('Y-m-d', $now + 86400))
		{
			$text = 'tomorrow ' . date('H:i', $ts);
		}
		else if($ts - $now < 6 * 86400)
		{
			$text = date('D H:i', $ts);
		}
		else
		{
			$text = date('j M H:i', $ts);
		}
		return '<time datetime="' . date('Y-m-d\TH:i:s', $ts) . '" title="' . date('Y-m-d H:i', $ts) . '">' . phoromatic_ui::h($text) . '</time>';
	}
	// The state pill(s), then "Last run failed" beside them when the cell has room (two pills at most already there); an inactive schedule shows only that
	protected static function status_pills($r)
	{
		$base = self::state_pills($r);
		$failed = !empty($r['last_failed']) ? (int)$r['last_failed'] : 0;
		if($failed < 1 || (int)$r['schedule']['State'] !== 1 || substr_count($base, 'class="bx-pill ') > 2)
		{
			return $base;
		}
		$of = (int)$r['last_total'];
		return $base . ' ' . phoromatic_ui::pill('warn', $of > 1 && $failed < $of ? 'Last run failed on ' . $failed . ' of ' . $of : 'Last run failed', true);
	}
	protected static function state_pills($r)
	{
		$s = $r['schedule'];
		if((int)$s['State'] !== 1)
		{
			return phoromatic_ui::pill('na', 'Inactive');
		}
		$pills = '';
		if(!empty($r['withdrawn']))
		{
			$pills .= phoromatic_ui::pill('warn', 'Withdrawn version');
		}
		if($r['running'])
		{
			$pills .= phoromatic_ui::pill('info', 'Running');
		}
		if($r['acceptance'])
		{
			$pills .= ($pills === '' ? '' : ' ') . phoromatic_ui::pill('warn', 'Needs acceptance', $r['running'] || !empty($r['withdrawn']));
		}
		if($pills !== '')
		{
			return $pills;
		}
		if((int)$s['TestCount'] < 1)
		{
			return phoromatic_ui::pill('neutral', 'No tests yet');
		}
		if($r['next_run_ts'] === null)
		{
			return phoromatic_ui::pill('neutral', 'On trigger');
		}
		return phoromatic_ui::pill('neutral', date('Y-m-d', $r['next_run_ts']) === date('Y-m-d') ? 'Next at ' . date('H:i', $r['next_run_ts']) : 'Scheduled');
	}
	protected static function systems_cell($systems)
	{
		if(empty($systems))
		{
			return '<span class="bx-muted">none</span>';
		}
		$names = array();
		foreach(array_slice($systems, 0, 3) as $sys)
		{
			$names[] = phoromatic_ui::h($sys['name']);
		}
		return count($systems) . '<br /><span class="bx-muted bx-trunc">' . implode(', ', $names) . (count($systems) > 3 ? ' +' . (count($systems) - 3) : '') . '</span>';
	}
	protected static function schedule_rows($rows, $now)
	{
		$html = '';
		foreach($rows as $r)
		{
			$s = $r['schedule'];
			$tests = (int)$s['TestCount'];
			$html .= '<tr><td class="bx-trunc"><a href="?schedules/' . (int)$r['id'] . '">' . phoromatic_ui::title($r['title']) . '</a><br /><span class="bx-muted">' . pts_strings::plural_handler($tests, 'test') . '</span></td>' .
				'<td>' . self::status_pills($r) . '</td><td>' . self::systems_cell($r['systems']) . '</td>' .
				'<td>' . phoromatic_ui::age($r['last_run_age'], false, $now) . '</td>' .
				'<td>' . ($r['last_pprid'] === null ? '<span class="bx-muted">&mdash;</span>' : '<a href="?result/' . phoromatic_ui::h(rawurlencode($r['last_pprid'])) . '">' . phoromatic_ui::h(date('Y-m-d H:i', strtotime($r['last_run']))) . '</a>') . '</td>' .
				'<td>' . ((int)$s['State'] === 1 ? self::when($r['next_run_ts'], $now) : '<span class="bx-muted">&mdash;</span>') . '</td></tr>';
		}
		return $html;
	}
	protected static function group($id, $title, $rows, $now)
	{
		$h = '<section class="bx-group" id="' . $id . '" aria-labelledby="' . $id . '-h"><h2 class="bx-h2" id="' . $id . '-h">' . $title . ' <span class="bx-count">' . count($rows) . '</span></h2><div class="bx-card bx-card--flush">';
		if(empty($rows))
		{
			return $h . '<p class="bx-muted">Nothing here.</p></div></section>';
		}
		return $h . '<div class="bx-table-wrap" role="region" aria-labelledby="' . $id . '-h" tabindex="0"><table class="bx-table bx-table--sched"><thead><tr><th>Schedule</th><th>Status</th><th>Systems</th><th>Last run</th><th>Last result</th><th>Next run</th></tr></thead><tbody>' . self::schedule_rows($rows, $now) . '</tbody></table></div></div></section>';
	}
	protected static function list_page()
	{
		$now = time();
		$d = phoromatic_status::testing($_SESSION['AccountID'], $now);
		$band = $d['band'];
		$rows = $d['rows'];
		$failed = phoromatic_status::failed_schedules($_SESSION['AccountID']);
		$deleted = $failed === array() ? array() : phoromatic_status::deleted_system_ids($_SESSION['AccountID']);
		foreach($rows as $i => $r)
		{
			// only the systems the schedule targets now count: one removed (or deleted) after it failed no longer holds the marker up
			$live = array_diff(array_column($r['systems'], 'id'), $deleted);
			$rows[$i]['last_total'] = count($live);
			$rows[$i]['last_failed'] = isset($failed[(int)$r['id']]) ? count(array_intersect($failed[(int)$r['id']], $live)) : 0;
		}
		$actions = '';
		if(!PHOROMATIC_USER_IS_VIEWER)
		{
			$actions = '<div class="bx-actions"><a class="bx-btn" href="?benchmark">Run a benchmark</a><a class="bx-btn bx-btn--primary" href="?sched">New schedule</a></div>';
		}
		$out = '<div class="bx-pagehead"><div><h1 class="bx-title">Test Schedules</h1><p class="bx-lede">Tests that run on a timer or when triggered: what runs when, and how the last run went.</p></div>' . $actions . '</div>';
		if(empty($rows))
		{
			return $out . '<section class="bx-card"><div class="bx-empty"><h2 class="bx-empty__title">No schedules yet</h2><p>A schedule runs a set of tests on chosen systems every day or week, or when something triggers it.</p>' .
				(PHOROMATIC_USER_IS_VIEWER ? '' : '<p><a class="bx-btn bx-btn--primary" href="?sched">Create a schedule</a></p>') . '</div></section>';
		}
		$pinned = phoromatic_catalog::ready() ? phoromatic_catalog_sched::withdrawn_pins($_SESSION['AccountID']) : array('schedules' => array());
		$running = array();
		$withdrawn = array();
		$accept = array();
		$next = array();
		$inactive = array();
		foreach($rows as $r)
		{
			if((int)$r['schedule']['State'] !== 1)
			{
				$inactive[] = $r;
			}
			else if(isset($pinned['schedules'][$r['id']]))
			{
				$r['withdrawn'] = true;
				$withdrawn[] = $r;
			}
			else if($r['running'])
			{
				$running[] = $r;
			}
			else if($r['acceptance'])
			{
				$accept[] = $r;
			}
			else
			{
				$next[] = $r;
			}
		}
		// One rule puts each schedule in exactly one group (off, else uses a withdrawn version, else running, else needs acceptance, else next up); the cards count the groups
		$enabled = count($withdrawn) + count($running) + count($accept) + count($next);
		$titles = function($list) { return implode(', ', array_map(function($r) { return $r['title']; }, array_slice($list, 0, 2))) . (count($list) > 2 ? ' +' . (count($list) - 2) : ''); };
		$next_title = '';
		foreach($rows as $r)
		{
			if($r['active'] && $r['next_run_minutes'] !== null && $r['next_run_minutes'] === $band['next_run_minutes'])
			{
				$next_title = $r['title'];
				break;
			}
		}
		$out .= '<section class="bx-band" aria-label="Schedules summary">';
		$out .= phoromatic_ui::stat('plain', 'Active', $enabled, 'Switched on', '#');
		$out .= phoromatic_ui::stat('info', 'Running now', count($running), count($running) > 0 ? $titles($running) : 'Nothing running', '#sc-running');
		$out .= phoromatic_ui::stat('plain', 'Next run', 0, $band['next_run_ts'] === null ? 'Nothing is on a timer' : $next_title, '#sc-next', $band['next_run_ts'] === null ? 'None' : date('H:i', $band['next_run_ts']) . (date('Y-m-d', $band['next_run_ts']) === date('Y-m-d', $now) ? '' : ' ' . date('D', $band['next_run_ts'])));
		$out .= phoromatic_ui::stat(count($accept) > 0 ? 'attention' : 'plain', 'Needs acceptance', count($accept), count($accept) > 0 ? $titles($accept) : 'Nothing waiting', '#sc-accept');
		$out .= phoromatic_ui::stat('na', 'Inactive', count($inactive), null, '#sc-inactive');
		$out .= '</section>';
		if(!empty($withdrawn))
		{
			$out .= (PHOROMATIC_USER_IS_VIEWER ? '' : '<p class="bx-pad"><strong>These schedules pin a test version that was withdrawn, so they are held until the version is changed.</strong> Open the schedule and use Switch, or pick another version.</p>') . self::group('sc-withdrawn', 'Uses a withdrawn test version', $withdrawn, $now);
		}
		$out .= self::group('sc-running', 'Running', $running, $now);
		$out .= self::group('sc-next', 'Next up', $next, $now);
		$out .= self::group('sc-accept', 'Needs acceptance', $accept, $now);
		$out .= self::group('sc-inactive', 'Inactive', $inactive, $now);

		// the week at a glance: active schedules by day
		$week = array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');
		$by_day = array();
		foreach($rows as $r)
		{
			if((int)$r['schedule']['State'] >= 1 && !empty($r['schedule']['ActiveOn']))
			{
				foreach(explode(',', $r['schedule']['ActiveOn']) as $day)
				{
					if(isset($week[$day]))
					{
						$by_day[(int)$day][] = $r;
					}
				}
			}
		}
		if(!empty($by_day))
		{
			ksort($by_day);
			$out .= '<section class="bx-card" aria-labelledby="sc-week-h"><div class="bx-card__head"><h2 class="bx-h2" id="sc-week-h">Week at a glance</h2></div><dl class="bx-facts">';
			foreach($by_day as $day => $list)
			{
				$items = array();
				foreach($list as $r)
				{
					$items[] = '<em>' . phoromatic_ui::h(str_replace('.', ':', $r['schedule']['RunAt'])) . '</em> <a href="?schedules/' . (int)$r['id'] . '">' . phoromatic_ui::title($r['title']) . '</a>';
				}
				$out .= '<dt>' . $week[$day] . '</dt><dd>' . implode('<br />', $items) . '</dd>';
			}
			$out .= '</dl></section>';
		}
		return $out;
	}
	protected static function detail_page($sid, $row, $notes)
	{
		$now = time();
		$a = $_SESSION['AccountID'];
		$viewer = PHOROMATIC_USER_IS_VIEWER;
		$h = function($t) { return phoromatic_ui::h($t); };
		$gate = $viewer ? array('allowed' => false) : phoromatic_catalog_sched::gate($a, $sid);
		$gate_ok = !$viewer && $gate['allowed'];
		// a system whose newest ended job for this schedule ended without a result (failed, cancelled, put off): its reason is the desk's, cleaned like a ticket's
		$fails = array();
		$newest_fail = null;
		foreach(phoromatic_server::systems_associated_with_schedule($a, $sid) as $system_id)
		{
			$f = phoromatic_status::last_failure($a, $system_id, $sid);
			if($f !== null)
			{
				$fails[$system_id] = $f;
				if($newest_fail === null || (int)$f['ended_ts'] > (int)$newest_fail['ended_ts'])
				{
					$newest_fail = $f + array('system' => $system_id);
				}
			}
		}
		$info = null;
		foreach(phoromatic_status::testing($a, $now)['rows'] as $r)
		{
			if($r['id'] === $sid)
			{
				$info = $r;
				break;
			}
		}
		switch((int)$row['RunPriority'])
		{
			case 1:
				$prio = 'Low priority';
				break;
			case 100:
				$prio = 'Default priority';
				break;
			case 200:
				$prio = 'High priority';
				break;
			default:
				$prio = (int)$row['RunPriority'] . ' priority';
				break;
		}

		$actions = '';
		if(!$viewer)
		{
			$actions = '<a class="bx-btn" href="?sched/' . $sid . '">Edit schedule</a>';
			if(!$gate_ok)
			{
				// disabled with the explanation below; the POST is refused too
				$actions .= '<input type="submit" value="' . ($row['State'] == 1 ? 'Deactivate Schedule' : 'Activate Schedule') . '" disabled="disabled" />';
			}
			else if($row['State'] == 1)
			{
				$actions .= phoromatic_post_button('?schedules/' . $sid . '/deactivate', 'Deactivate Schedule');
			}
			else
			{
				$actions .= phoromatic_post_button('?schedules/' . $sid . '/activate', 'Activate Schedule');
			}
			$actions = '<div class="bx-actions">' . $actions . '</div>';
		}
		$pills = $info !== null ? self::status_pills($info) : phoromatic_ui::pill('na', 'Inactive');
		$out = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?schedules">Schedules</a><span aria-current="page">' . phoromatic_ui::title($row['Title']) . '</span></nav>';
		$out .= '<div class="bx-pagehead"><div><h1 class="bx-title">' . phoromatic_ui::title($row['Title']) . ' ' . $pills . '</h1>' . ((string)$row['Description'] !== '' ? '<p class="bx-lede">' . $h($row['Description']) . '</p>' : '') . '</div>' . $actions . '</div>';
		$out .= $notes;
		if(!$viewer && !$gate_ok)
		{
			$out .= phoromatic_ui::message('warn', $h(phoromatic_native_admin::NEEDS_ADMIN), '', null, false);
		}

		// the facts
		$modified = strtotime((string)$row['LastModifiedOn']);
		$when = '';
		if(!empty($row['ActiveOn']))
		{
			$week = array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');
			$days = array();
			foreach(explode(',', $row['ActiveOn']) as $day)
			{
				if(isset($week[$day]))
				{
					$days[] = $week[$day];
				}
			}
			$when = 'This test is scheduled to run every <strong>' . $h(count($days) == 2 ? implode(' and ', $days) : implode(', ', $days)) . '</strong> at <strong>' . $h(str_replace('.', ':', $row['RunAt'])) . '</strong>.';
		}
		else
		{
			$when = 'This test schedule is not currently set to run a pre-defined time-based schedule.';
		}
		$out .= '<section class="bx-card" aria-labelledby="sd-h"><div class="bx-card__head"><h2 class="bx-h2" id="sd-h">Schedule</h2></div><p>' . $when . '</p><dl class="bx-facts">' .
			'<dt>Priority</dt><dd>' . $h($prio) . '</dd>' .
			'<dt>Next run</dt><dd>' . ($info !== null && $info['active'] ? self::when($info['next_run_ts'], $now) : '<span class="bx-muted">&mdash;</span>') . '</dd>' .
			'<dt>Last run</dt><dd>' . ($info !== null && $info['last_pprid'] !== null ? phoromatic_ui::age($info['last_run_age'], false, $now) . ' &middot; <a href="?result/' . $h(rawurlencode($info['last_pprid'])) . '">View the result</a>' : '<span class="bx-muted">' . ($newest_fail === null ? 'never' : 'no result yet') . '</span>') .
				($newest_fail !== null && ($info === null || $info['last_pprid'] === null || (int)$newest_fail['ended_ts'] > $now - (int)$info['last_run_age']) ? '<br />Latest attempt ' . phoromatic_ui::age($newest_fail['ended_ts'] === null ? null : max(0, $now - $newest_fail['ended_ts']), false, $now) . ' on ' . phoromatic_ui::title(phoromatic_server::system_id_to_name($newest_fail['system'])) . ': ' . phoromatic_ui::pill_reason('warn', $newest_fail['state'], $newest_fail['reason'], true) : '') . '</dd>' .
			'<dt>Last modified</dt><dd>' . ($modified !== false && !empty($row['LastModifiedOn']) ? date('j F Y \a\t H:i', $modified) . ' by <strong>' . $h($row['LastModifiedBy']) . '</strong>' : '<span class="bx-muted">not recorded</span>') . '</dd></dl></section>';

		if(!$viewer)
		{
			$trigger_url = (phoromatic_tls::is_on() ? phoromatic_tls::public_base() : 'http://' . phoromatic_web_socket_server_ip()) . '/event.php?type=trigger&user=' . $_SESSION['UserName'] . '&public_key=' . $row['PublicKey'] . '&trigger=XXX';
			$out .= '<section class="bx-card" aria-labelledby="sr-h"><div class="bx-card__head"><h2 class="bx-h2" id="sr-h">Run it</h2></div>' .
				'<p>If you wish to run this test schedule now, click the following button and the schedule will be run on all intended systems at their next earliest possible convenience.</p>' .
				'<div class="bx-actions"><form action="?schedules/' . $sid . '" name="manual_run" method="post">' . write_token_in_form() . '<input type="hidden" name="do_manual_test_run" value="1" /><input type="submit" value="Run Test Schedule Now"' . ($gate_ok ? '' : ' disabled="disabled"') . ' onclick="return confirm(\'Run this test schedule now?\');" /></form>' .
				'<form action="?schedules/' . $sid . '" name="skip_run" method="post">' . write_token_in_form() . '<input type="hidden" name="skip_current_ticket" value="1" /><input type="submit" value="Skip Current Test Ticket" onclick="return confirm(\'Skip any currently active test ticket on all systems?\');" /></form></div>' .
				'<details class="bx-details"><summary>Trigger it from a script</summary><p>This test schedule can be manually triggered to run at any time by calling <strong class="bx-mono">' . $h($trigger_url) . '</strong> where <em>XXX</em> is the trigger value to be used (if relevant, such as a time-stamp, Git/SVN commit number or hash, etc). There\'s also the option of sub-targeting system(s) part of this schedule. One option is appending <em>&amp;sub_target_this_ip</em> if this URL is being called from one of the client test systems to only sub-target the triggered testing on that client, among other options.</p></details></section>';
		}

		$contexts = array('SetContextPreInstall' => 'Pre-Install', 'SetContextPostInstall' => 'Post-Install', 'SetContextPreRun' => 'Pre-Test-Run', 'SetContextPostRun' => 'Post-Test-Run');
		foreach($contexts as $context => $label)
		{
			if(isset($row[$context]) && !empty($row[$context]) && is_file(phoromatic_server::phoromatic_account_path($_SESSION['AccountID']) . 'context_' . $row[$context]))
			{
				$out .= '<section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">' . $label . ' context script</h2></div><pre class="bx-prop">' . $h(file_get_contents(phoromatic_server::phoromatic_account_path($_SESSION['AccountID']) . 'context_' . $row[$context])) . '</pre></section>';
			}
		}
		if(!empty($row['EnvironmentVariables']))
		{
			$out .= '<section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">Environment variables</h2></div><ul class="bx-list">';
			foreach(explode(';', $row['EnvironmentVariables']) as $env)
			{
				$out .= '<li><strong class="bx-mono">' . $h($env) . '</strong></li>';
			}
			$out .= '</ul></section>';
		}

		// the systems come early on the page: they are what a run reaches
		$systems_in_schedule = phoromatic_server::systems_associated_with_schedule($a, $sid);
		if(!empty($systems_in_schedule))
		{
			$sys_rows = '';
			foreach($systems_in_schedule as $system_id)
			{
				$sys = phoromatic_server::get_system_details($a, $system_id);
				if(!$sys || $sys['DeletedOn'] !== null)
				{
					continue;
				}
				$seen = $sys['LastCommunication'] !== null && $sys['LastCommunication'] !== '' ? strtotime($sys['LastCommunication']) : false;
				$sys_rows .= '<tr><td class="bx-trunc"><a href="?systems/' . $h($sys['SystemID']) . '">' . phoromatic_ui::title($sys['Title']) . '</a><br /><span class="bx-muted">' . $h($sys['LocalIP']) . '</span></td><td>' . phoromatic_task_html($sys['CurrentTask']) . (isset($fails[$sys['SystemID']]) ? '<br />' . phoromatic_ui::pill_reason('warn', $fails[$sys['SystemID']]['state'], $fails[$sys['SystemID']]['reason'], true) . ' ' . phoromatic_ui::age($fails[$sys['SystemID']]['ended_ts'] === null ? null : max(0, $now - $fails[$sys['SystemID']]['ended_ts']), false, $now) : '') . '</td><td>' . phoromatic_ui::age($seen === false ? null : max(0, $now - $seen), false, $now) . '</td></tr>';
			}
			if($sys_rows !== '')
			{
				$out .= '<section class="bx-card bx-card--flush" aria-labelledby="ss-h"><div class="bx-card__head"><h2 class="bx-h2" id="ss-h">Systems In Schedule</h2>' . ($viewer ? '' : '<a href="?sched/' . $sid . '">Edit the schedule to add more</a>') . '</div><div class="bx-table-wrap" role="region" aria-labelledby="ss-h" tabindex="0"><table class="bx-table"><thead><tr><th>System</th><th>Doing</th><th>Last seen</th></tr></thead><tbody>' . $sys_rows . '</tbody></table></div></section>';
			}
		}

		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_schedules_tests WHERE AccountID = :account_id AND ScheduleID = :schedule_id ORDER BY TestProfile ASC');
		$stmt->bindValue(':account_id', $a);
		$stmt->bindValue(':schedule_id', $sid);
		$result = $stmt->execute();
		$test_rows = '';
		$test_count = 0;
		while($result && $t = $result->fetchArray())
		{
			$test_count++;
			$test_rows .= '<li>' . $h($t['TestProfile']) . ($t['TestDescription'] != null ? ' - <em>' . $h($t['TestDescription']) . '</em>' : '') . (!$viewer ? '<span class="bx-list__end"><form action="?schedules/' . $sid . '/remove/' . $h(base64_encode(implode(PHP_EOL, array($t['TestProfile'], $t['TestArguments'])))) . '" method="post" class="bx-form-inline">' . write_token_in_form() . '<input type="submit" value="Remove Test" /></form></span>' : '') . '</li>';
		}
		$out .= '<section class="bx-card" aria-labelledby="st-h"><div class="bx-card__head"><h2 class="bx-h2" id="st-h">Tests to run <span class="bx-count">' . $test_count . '</span></h2></div>' . ($test_count == 0 ? '<p class="bx-muted">' . (self::native_test_count($a, $sid) > 0 ? 'No Phoronix (PHP) tests on this schedule. Its native tests and suites are listed below.' : 'No tests have been added yet for this test schedule.') . '</p>' : '<ul class="bx-list">' . $test_rows . '</ul>') . '</section>';

		$out .= '<section class="bx-card">' . phoromatic_native_admin::schedule_box($a, $sid, !$viewer) . '</section>';

		// The Phoronix engine is frozen: its tests are added only to a schedule that already holds some, unless the server offers it
		if(!$viewer && (phoromatic_server::pts_engine_offered() || $test_count > 0))
		{
			$out .= '<section class="bx-card" aria-labelledby="at-h"><div class="bx-card__head"><h2 class="bx-h2" id="at-h">Add A Test</h2></div>';
			$out .= '<form action="?schedules/' . $sid . '" name="add_test" id="add_test" method="post">';
			$out .= write_token_in_form() . '<div class="bx-field"><label for="add_to_schedule_select_test">Test profile</label><select name="add_to_schedule_select_test" id="add_to_schedule_select_test" onchange="phoromatic_schedule_test_details(\'\');">';
			$dc = pts_client::download_cache_path();
			$dc_exists = is_file($dc . 'pts-download-cache.json');
			if($dc_exists)
			{
				$cache_json = file_get_contents($dc . 'pts-download-cache.json');
				$cache_json = json_decode($cache_json, true);
			}
			foreach(array_merge(pts_tests::local_tests(), pts_openbenchmarking::available_tests(false, isset($_COOKIE['list_show_all_test_versions']) && $_COOKIE['list_show_all_test_versions'])) as $test)
			{
				if(phoromatic_server::read_setting('show_local_tests_only'))
				{
					$cache_checked = false;
					if($dc_exists)
					{
						if($cache_json && isset($cache_json['phoronix-test-suite']['cached-tests']))
						{
							if(in_array($test, $cache_json['phoronix-test-suite']['cached-tests']))
							{
								$cache_checked = true;
							}
						}
					}
					if(!$cache_checked && pts_test_install_request::test_files_available_on_local_system($test) == false)
					{
						continue;
					}
				}

				$out .= '<option value="' . $h($test) . '">' . $h($test) . '</option>';
			}
			$out .= '</select></div>';
			$out .= pts_web_embed::cookie_checkbox_option_helper('list_show_all_test_versions', 'Show all available test profile versions.');
			$out .= '<div id="test_details"></div>';
			$out .= '</form></section>';

			$local_suites = array();
			foreach(pts_file_io::glob(phoromatic_server::phoromatic_account_suite_path($_SESSION['AccountID']) . '*/suite-definition.xml') as $xml_path)
			{
				$id = basename(dirname($xml_path));
				$test_suite = new pts_test_suite($xml_path);
				$local_suites[$test_suite->get_title() . ' - ' . $id] = $id;
			}
			$official_suites = pts_test_suites::suites_on_disk(false, true);

			$out .= '<section class="bx-card" aria-labelledby="as-h"><div class="bx-card__head"><h2 class="bx-h2" id="as-h">Add A Suite</h2></div>';
			$out .= '<form action="?schedules/' . $sid . '" name="add_suite" id="add_suite" method="post">';
			$out .= write_token_in_form() . '<div class="bx-field"><label for="suite_to_run_identifier">Suite</label><select name="suite_to_run" id="suite_to_run_identifier" onchange="phoromatic_show_basic_suite_details(\'\');">';
			foreach(array_merge($local_suites, $official_suites) as $title => $id)
			{
				$out .= '<option value="' . $h($id) . '">' . $h($title) . '</option>';
			}
			$out .= '</select></div>';
			$out .= '<div id="suite_details"></div>';
			$out .= '</form></section>';
		}

		// B10 Phase 4: what became of each restart loop this schedule was to start
		$starts = '';
		foreach(phoromatic_loop_starts::page_rows($a, $row, $now) as $s)
		{
			$starts .= '<tr><td>' . $h(date('M j, g:i A', $s['at'])) . '</td><td class="bx-trunc">' . $h(phoromatic_server::system_id_to_name($s['system_id'])) . '</td><td>' . $h($s['text']) . ($s['loop'] !== null ? ' <a href="?loops/' . $s['loop'] . '">Loop ' . $s['loop'] . '</a>' : '') . '</td></tr>';
		}
		if($starts !== '')
		{
			$out .= '<section class="bx-card bx-card--flush" aria-labelledby="ls-h"><div class="bx-card__head"><h2 class="bx-h2" id="ls-h">Loop starts</h2></div><div class="bx-table-wrap" role="region" aria-labelledby="ls-h" tabindex="0"><table class="bx-table"><thead><tr><th>Due</th><th>System</th><th>What happened</th></tr></thead><tbody>' . $starts . '</tbody></table></div></section>';
		}

		$stmt = phoromatic_server::$db->prepare('SELECT Trigger, TriggeredOn FROM phoromatic_schedules_triggers WHERE AccountID = :account_id AND ScheduleID = :schedule_id ORDER BY TriggeredOn DESC LIMIT 10');
		$stmt->bindValue(':account_id', $a);
		$stmt->bindValue(':schedule_id', $sid);
		$trigger_result = $stmt->execute();
		$trigger_rows = '';
		while($trigger_result && $tr = $trigger_result->fetchArray())
		{
			$trigger_rows .= '<li>' . phoromatic_task_html($tr['Trigger']) . ' <span class="bx-muted">' . $h(phoromatic_server::user_friendly_timedate($tr['TriggeredOn'])) . '</span>' . (!$viewer ? '<span class="bx-list__end"><form action="?schedules/' . $sid . '/delete-trigger/' . $h(base64_encode($tr['Trigger'])) . '" method="post" class="bx-form-inline">' . write_token_in_form() . '<input type="submit" value="Remove Trigger"' . ($gate_ok ? '' : ' disabled="disabled"') . ' /></form></span>' : '') . '</li>';
		}
		if($trigger_rows !== '')
		{
			$out .= '<section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">Recent triggers</h2></div><ul class="bx-list">' . $trigger_rows . '</ul></section>';
		}

		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, ScheduleID, PPRID, UploadTime FROM phoromatic_results WHERE AccountID = :account_id AND ScheduleID = :schedule_id ORDER BY UploadTime DESC');
		$stmt->bindValue(':account_id', $a);
		$stmt->bindValue(':schedule_id', $sid);
		$result_result = $stmt->execute();
		$result_rows = '';
		$oldest_upload_time = 0;
		$shown = 0;
		while($result_result && $rr = $result_result->fetchArray())
		{
			$oldest_upload_time = $rr['UploadTime'];
			if($shown > 100)
			{
				continue;
			}
			$up = strtotime((string)$rr['UploadTime']);
			$result_rows .= '<tr><td class="bx-trunc"><a href="?result/' . $h(rawurlencode($rr['PPRID'])) . '">' . phoromatic_task_html($rr['Title']) . '</a></td><td class="bx-trunc">' . $h(phoromatic_server::system_id_to_name($rr['SystemID'])) . '</td><td>' . phoromatic_ui::age($up === false ? null : max(0, $now - $up), false, $now) . '</td></tr>';
			$shown++;
		}
		$num_results = phoromatic_results_for_schedule($sid);
		$out .= '<section class="bx-card bx-card--flush" aria-labelledby="sx-h"><div class="bx-card__head"><h2 class="bx-h2" id="sx-h">Recent results <span class="bx-count">' . (int)$num_results . '</span></h2></div>';
		if($result_rows === '')
		{
			$out .= '<p class="bx-muted">This schedule has not produced a result yet.</p>';
		}
		else
		{
			$out .= '<div class="bx-table-wrap" role="region" aria-labelledby="sx-h" tabindex="0"><table class="bx-table"><thead><tr><th>Result</th><th>System</th><th>Uploaded</th></tr></thead><tbody>' . $result_rows . '</tbody></table></div>';
		}
		if($num_results > 1)
		{
			$out .= '<p class="bx-pad"><label for="view_results_from_past">Jump to the latest results from the past:</label> <select name="view_results_from_past" id="view_results_from_past" onchange="phoromatic_jump_to_results_from(\'' . $sid . '\', \'view_results_from_past\', \'\');">';
			$oldest = !empty($oldest_upload_time) ? strtotime($oldest_upload_time) : 0;
			$opts = array('Week' => 7, 'Three Weeks' => 21, 'Month' => 30, 'Quarter' => 90, 'Six Months' => 180, 'Year' => 365);
			foreach($opts as $str_name => $time_offset)
			{
				if($oldest > (time() - (86400 * $time_offset)))
					break;
				$out .= '<option value="' . $time_offset . '">' . $str_name . '</option>';
			}
			$out .= '<option value="all">All Results</option></select></p>';
		}
		$out .= '</section>';
		return $out;
	}
	public static function render_page_process($PATH)
	{
		echo phoromatic_webui_header_logged_in();

		if(!empty($PATH[0]) && is_numeric($PATH[0]))
		{
			$PATH[0] = (int)$PATH[0];
			$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_schedules WHERE AccountID = :account_id AND ScheduleID = :schedule_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':schedule_id', $PATH[0]);
			$result = $stmt->execute();
			$row = $result->fetchArray();

			if(empty($row))
			{
				$main = '<div class="bx-empty"><h1 class="bx-empty__title">Schedule not found</h1><p><a href="?schedules">All schedules</a></p></div>';
			}
			else if(phoromatic_tickets::is_backing($row))
			{
				// a ticket's schedule is changed only on the ticket's page: every POST of this page is refused with it
				$main = '<div class="bx-empty"><p>' . phoromatic_tickets::refusal($row) . '</p></div>';
			}
			else
			{
				$notes = '';
				// "Switch to" on a row pinned to a withdrawn version answers with a redirect (post/redirect/get)
				if(phoromatic_native_admin::switch_post($_SESSION['AccountID'], (int)$PATH[0]))
				{
					return;
				}
				if(!PHOROMATIC_USER_IS_VIEWER)
				{

					$notes .= phoromatic_native_admin::schedule_post($_SESSION['AccountID'], (int)$PATH[0]);

					$pts_add = isset($_POST['add_to_schedule_select_test']) || isset($_POST['suite_add']);
					if($pts_add && !self::takes_pts_tests($_SESSION['AccountID'], (int)$PATH[0]))
					{
						$notes .= phoromatic_ui::message('error', 'Phoronix tests are no longer offered for a schedule that has none; nothing was added. A server administrator can change that under Server settings.', '', null, true);
					}
					else if(isset($_POST['add_to_schedule_select_test']) && verify_submission_token())
					{
						phoromatic_quit_if_invalid_input_found(array('add_to_schedule_select_test'));
						$name = $_POST['add_to_schedule_select_test'];
						$args = array();
						$args_name = array();

						foreach($_POST as $i => $v)
						{
							if(substr($i, 0, 12) == 'test_option_' && substr($i, -9) != '_selected')
							{
								phoromatic_quit_if_invalid_input_found(array($i, $i . '_selected'));
								array_push($args, $v);
								array_push($args_name, $_POST[$i . '_selected']);
							}
						}

						$args_name = implode(' - ', $args_name);
						$args = implode(' ', $args);

						if(!empty($name))
						{
							$stmt = phoromatic_server::$db->prepare('INSERT INTO phoromatic_schedules_tests (AccountID, ScheduleID, TestProfile, TestArguments, TestDescription) VALUES (:account_id, :schedule_id, :test_profile, :test_arguments, :test_description)');
							$stmt->bindValue(':account_id', $_SESSION['AccountID']);
							$stmt->bindValue(':schedule_id', $PATH[0]);
							$stmt->bindValue(':test_profile', $name);
							$stmt->bindValue(':test_arguments', $args);
							$stmt->bindValue(':test_description', $args_name);
							$result = $stmt->execute();
							phoromatic_add_activity_stream_event('tests_for_schedule', $PATH[0], 'added');
						}
					}
					else if(isset($_POST['suite_add']) && verify_submission_token())
					{
						$test_suite = phoromatic_server::find_suite_file($_SESSION['AccountID'], $_POST['suite_add']);
						if(is_file($test_suite))
						{
							$test_suite = new pts_test_suite($test_suite);
							foreach($test_suite->get_contained_test_result_objects() as $tro)
							{
								$stmt = phoromatic_server::$db->prepare('INSERT INTO phoromatic_schedules_tests (AccountID, ScheduleID, TestProfile, TestArguments, TestDescription) VALUES (:account_id, :schedule_id, :test_profile, :test_arguments, :test_description)');
								$stmt->bindValue(':account_id', $_SESSION['AccountID']);
								$stmt->bindValue(':schedule_id', $PATH[0]);
								$stmt->bindValue(':test_profile', $tro->test_profile->get_identifier());
								$stmt->bindValue(':test_arguments', $tro->get_arguments());
								$stmt->bindValue(':test_description', $tro->get_arguments_description());
								$result = $stmt->execute();
								phoromatic_add_activity_stream_event('tests_for_schedule', $PATH[0], 'added');
							}
						}
					}
					else if(isset($PATH[1]) && $PATH[1] == 'remove' && !empty($PATH[2]) && phoromatic_post_allowed())
					{
						// REMOVE TEST
						$to_remove = explode(PHP_EOL, base64_decode($PATH[2]));
						$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_schedules_tests WHERE AccountID = :account_id AND ScheduleID = :schedule_id AND TestProfile = :test AND TestArguments = :test_args');
						$stmt->bindValue(':account_id', $_SESSION['AccountID']);
						$stmt->bindValue(':schedule_id', $PATH[0]);
						$stmt->bindValue(':test', $to_remove[0]);
						$stmt->bindValue(':test_args', $to_remove[1]);
						$result = $stmt->execute();
						phoromatic_add_activity_stream_event('tests_for_schedule', $to_remove[0] . ' - ' . $to_remove[1], 'removed');
					}
					else if(isset($PATH[1]) && $PATH[1] == 'delete-trigger' && !empty($PATH[2]) && phoromatic_post_allowed())
					{
						// REMOVE TRIGGER
						$trigger = pts_strings::sanitize(base64_decode($PATH[2]));
						// A schedule that runs tests needing administrator rights is changed by an account administrator only, and the change is audited first (E4.4 C4, 6.6)
						$gate = phoromatic_catalog_sched::gate($_SESSION['AccountID'], (int)$PATH[0]);
						if(!$gate['allowed'])
						{
							$notes .= phoromatic_ui::message('error', phoromatic_ui::h(phoromatic_native_admin::NEEDS_ADMIN) . ' Nothing was removed.', '', null, true);
						}
						else if(!empty($gate['tests']) && !phoromatic_native_admin::admin_change_audit($_SESSION['AccountID'], (int)$PATH[0], 'trigger', $trigger, null, $gate['tests']))
						{
							$notes .= phoromatic_ui::message('error', 'Nothing was removed: the audit record could not be written.', '', null, true);
						}
						else
						{
							$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_schedules_triggers WHERE AccountID = :account_id AND Trigger = :trigger AND ScheduleID = :schedule_id');
							$stmt->bindValue(':account_id', $_SESSION['AccountID']);
							$stmt->bindValue(':schedule_id', $PATH[0]);
							$stmt->bindValue(':trigger', $trigger);
							$result = $stmt->execute();
							if($result)
								$notes .= phoromatic_ui::message('ok', 'Trigger removed: ' . phoromatic_ui::h($trigger), '', null, true);
						}
					}
					else if(isset($PATH[1]) && ($PATH[1] == 'remove' || $PATH[1] == 'delete-trigger') && !empty($PATH[2]))
					{
						// a link or a form that did not carry the CSRF token: nothing was changed
						$notes .= phoromatic_ui::message('error', 'Nothing was removed: use the Remove button on this page.', '', null, true);
					}
					else if(isset($PATH[1]) && in_array($PATH[1], array('activate', 'deactivate')) && phoromatic_post_allowed())
					{
						switch($PATH[1])
						{
							case 'deactivate':
								$new_state = 0;
								break;
							case 'activate':
							default:
								$new_state = 1;
								break;
						}

						// Whether it runs is part of an administrator schedule (E4.4 C4, 6.6): level 1 only, audited first
						$gate = phoromatic_catalog_sched::gate($_SESSION['AccountID'], (int)$PATH[0]);
						if(!$gate['allowed'])
						{
							$notes .= phoromatic_ui::message('error', phoromatic_ui::h(phoromatic_native_admin::NEEDS_ADMIN) . ' Nothing was changed.', '', null, true);
						}
						else if(!empty($gate['tests']) && !phoromatic_native_admin::admin_change_audit($_SESSION['AccountID'], (int)$PATH[0], 'enabled', (int)$row['State'] == 1 ? 'on' : 'off', $new_state == 1 ? 'on' : 'off', $gate['tests']))
						{
							$notes .= phoromatic_ui::message('error', 'Nothing was changed: the audit record could not be written.', '', null, true);
						}
						else
						{
							$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_schedules SET State = :new_state WHERE AccountID = :account_id AND ScheduleID = :schedule_id');
							$stmt->bindValue(':account_id', $_SESSION['AccountID']);
							$stmt->bindValue(':schedule_id', $PATH[0]);
							$stmt->bindValue(':new_state', $new_state);
							$result = $stmt->execute();
							$row['State'] = $new_state;
							phoromatic_add_activity_stream_event('schedule', $PATH[0], $PATH[1]);
						}
					}
					else if(isset($_POST['do_manual_test_run']) && verify_submission_token())
					{
						// Running or skipping an administrator schedule is an account administrator's call (E4.4 C4, 6.6): level 1 only, audited first
						$gate = phoromatic_catalog_sched::gate($_SESSION['AccountID'], (int)$PATH[0]);
						if(!$gate['allowed'])
						{
							$notes .= phoromatic_ui::message('error', phoromatic_ui::h(phoromatic_native_admin::NEEDS_ADMIN) . ' Nothing was changed.', '', null, true);
						}
						else if(!empty($gate['tests']) && !phoromatic_native_admin::admin_change_audit($_SESSION['AccountID'], (int)$PATH[0], 'run_now', null, date('Y-m-d H:i'), $gate['tests']))
						{
							$notes .= phoromatic_ui::message('error', 'Nothing was changed: the audit record could not be written.', '', null, true);
						}
						else
						{
							$stmt = phoromatic_server::$db->prepare('INSERT INTO phoromatic_schedules_triggers (AccountID, ScheduleID, Trigger, TriggeredOn) VALUES (:account_id, :schedule_id, :trigger, :triggered_on)');
							$stmt->bindValue(':account_id',	$_SESSION['AccountID']);
							$stmt->bindValue(':schedule_id', $PATH[0]);
							$stmt->bindValue(':trigger', $_SESSION['UserName'] . ' - Manual Test Run - ' . date('H:i j M Y'));
							$stmt->bindValue(':triggered_on', phoromatic_server::current_time());
							$stmt->execute();
							$notes .= phoromatic_ui::message('ok', 'Manual Test Run Triggered. The schedule runs on all intended systems at their next earliest convenience.', '', null, true);
						}
					}
					else if(isset($_POST['skip_current_ticket']) && verify_submission_token())
					{
						// Skipping only narrows what runs, so level 2 may; on an administrator schedule it is audited (E4.4 C4, 6.6)
						$gate = phoromatic_catalog_sched::gate($_SESSION['AccountID'], (int)$PATH[0]);
						if(!empty($gate['tests']) && !phoromatic_native_admin::admin_change_audit($_SESSION['AccountID'], (int)$PATH[0], 'skip_ticket', null, date('Y-m-d H:i'), $gate['tests']))
						{
							$notes .= phoromatic_ui::message('error', 'Nothing was changed: the audit record could not be written.', '', null, true);
						}
						else
						{
							$stmt = phoromatic_server::$db->prepare('INSERT INTO phoromatic_schedules_trigger_skips (AccountID, ScheduleID, Trigger) VALUES (:account_id, :schedule_id, :trigger)');
							$stmt->bindValue(':account_id',	$_SESSION['AccountID']);
							$stmt->bindValue(':schedule_id', $PATH[0]);
							$stmt->bindValue(':trigger', date('Y-m-d'));
							$stmt->execute();
							$notes .= phoromatic_ui::message('ok', 'Current Trigger To Be Ignored', '', null, true);
						}
					}
				}

				$main = self::detail_page($PATH[0], $row, $notes);
			}

			echo '<div class="bx-page">' . $main . '</div>';
			echo phoromatic_webui_footer();
			return;
		}

		echo '<div class="bx-page">' . self::list_page() . '</div>';
		echo phoromatic_webui_footer();
	}
}

?>
