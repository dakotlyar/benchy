<?php

/*
	Benchy
	?loops (the loop list) and ?loops/<LoopNo> (one loop and its iterations): Baseline mode runs of the signed-in account.

	The class is not called phoromatic_loops because that name is the data class's (phoromatic_loops.php); index.php maps the page "loops" to this file.
	Everything shown comes from phoromatic_loops::all() and get() with the session's own account; the page takes no account, system or label from the address
	(a loop is found by its number only). Label, SuiteTitle and SystemTitle are text a person or a PC wrote and are escaped wherever they are printed. The label
	is shown on the loop's own page and in the list, and is never put in an address, a download, an e-mail or a feed.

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

class phoromatic_loops_page implements pts_webui_interface
{
	const PER_PAGE = 50;

	public static function page_title()
	{
		return 'Loops';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	protected static function h($t)
	{
		return phoromatic_ui::h($t);
	}
	// "Today, 9:22 AM", "Yesterday, 12:49 AM" or "Jan 11, 11:40 PM" (the server's own clock, as the other pages show it); the full date is in the title
	protected static function when($t, $now)
	{
		if($t === null || $t === '' || (int)$t <= 0)
		{
			return '';
		}
		$t = (int)$t;
		$day = date('Y-m-d', $t);
		$text = $day === date('Y-m-d', $now) ? 'Today, ' . date('g:i A', $t) : ($day === date('Y-m-d', $now - 86400) ? 'Yesterday, ' . date('g:i A', $t) : date('M j, g:i A', $t));
		return '<time datetime="' . date('Y-m-d\TH:i:s', $t) . '" title="' . self::h(date('Y-m-d H:i:s', $t)) . '">' . self::h($text) . '</time>';
	}
	// array(tone, words) for the state of a loop, the same on the list and on the page
	protected static function state($l)
	{
		if($l['ended'])
		{
			if($l['Reason'] === 'two_failed')
			{
				return array('bad', 'Stopped: 2 failures');
			}
			if($l['Reason'] === 'cancelled' || $l['Reason'] === 'cancelled_server')
			{
				return array('neutral', 'Canceled');
			}
			if($l['Reason'] !== null && $l['Reason'] !== '')
			{
				return array('bad', 'Stopped');
			}
			return $l['all_in'] ? array('good', 'Done') : array('warn', 'Waiting for results');
		}
		if($l['wait'] === 'expired')
		{
			return array('bad', 'Ran out of time');
		}
		if($l['CancelOn'] !== null)
		{
			return array('neutral', 'Cancel asked');
		}
		if($l['wait'] === 'signin')
		{
			return array('warn', 'Waiting for sign-in');
		}
		if($l['silent'])
		{
			return array('bad', 'No word');
		}
		if($l['State'] === 'paused')
		{
			return $l['Reason'] === 'locked' || $l['Reason'] === 'unlock_timeout' ? array('warn', 'Waiting for unlock') : array('warn', 'Paused');
		}
		return array('info', $l['State'] === 'running' ? 'Running' : $l['state_text']);
	}
	protected static function software($l)
	{
		$side = $l['Side'] === 'with' ? 'With' : ($l['Side'] === 'without' ? 'Without' : null);
		$label = $l['Label'] !== null && $l['Label'] !== '' ? $l['Label'] : null;
		if($side === null && $label === null)
		{
			return 'Not set';
		}
		return ($side !== null ? '<strong>' . $side . '</strong>' : '') . ($side !== null && $label !== null ? '<br />' : '') . ($label !== null ? '<span class="bx-sub">' . self::h($label) . '</span>' : '');
	}
	// The row of small squares: green for each counted run, red for each failed or left out run, empty for the rest. It says no more than the counts do, so the words beside it carry the meaning.
	protected static function dots($l)
	{
		$planned = max(1, (int)$l['Planned']);
		$good = isset($l['counts']['counted']) ? (int)$l['counts']['counted'] : 0;
		$bad = (isset($l['counts']['failed']) ? (int)$l['counts']['failed'] : 0) + (isset($l['counts']['left_out']) ? (int)$l['counts']['left_out'] : 0);
		$out = '<span class="lp-dots" aria-hidden="true">';
		for($i = 0; $i < $planned; $i++)
		{
			$out .= '<i class="' . ($i < $good ? 'g' : ($i < $good + $bad ? 'b' : '')) . '"></i>';
		}
		return $out . '</span> <span class="bx-sub">' . $good . ' of ' . $planned . '</span>';
	}
	public static function render_page_process($PATH)
	{
		$account = $_SESSION['AccountID'];
		echo phoromatic_webui_header_logged_in();
		$tabs = '';
		$now = time();
		if(!phoromatic_loops::ready())
		{
			$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Loops</h1></div></div>' . phoromatic_ui::message('info', 'This server has not been upgraded for Baseline mode yet. Start it once on this version and loops will show here.', '', null, false);
		}
		else if(isset($PATH[0]) && $PATH[0] !== '' && $PATH[0] !== 'page')
		{
			$loop = ctype_digit($PATH[0]) && strlen($PATH[0]) <= 9 ? phoromatic_loops::get($account, (int)$PATH[0]) : null;
			$notice = '';
			if($loop !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['loop_mark']))
			{
				// An account administrator marks the side and label of a loop a schedule started: a POST with the CSRF token from the same origin, the level read from the database now
				if(!phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
				{
					$notice = phoromatic_ui::message('error', 'Nothing was changed: the form could not be verified (it may have been open too long). Open the loop again and retry.', '', null, false);
				}
				else if(!phoromatic_system_admin::admin_allowed())
				{
					$notice = phoromatic_ui::message('error', 'Only an account administrator can mark a loop.', '', null, false);
				}
				else
				{
					$side = isset($_POST['loop_side']) && is_string($_POST['loop_side']) ? $_POST['loop_side'] : '';
					$said = phoromatic_loops::mark($account, (int)$loop['No'], $side, isset($_POST['loop_label']) ? $_POST['loop_label'] : '', isset($_SESSION['UserName']) ? $_SESSION['UserName'] : '?', 'UserID ' . (isset($_SESSION['UserID']) ? $_SESSION['UserID'] : '?'));
					$notice = $said === null ? phoromatic_ui::message('ok', 'The loop is marked.', '', null, false) : phoromatic_ui::message('error', self::h($said), '', null, false);
					$loop = phoromatic_loops::get($account, (int)$PATH[0]);
				}
			}
			if($loop !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['loop_cancel']))
			{
				// Cancel loop: the same checks as marking one
				if(!phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
				{
					$notice = phoromatic_ui::message('error', 'Nothing was changed: the form could not be verified (it may have been open too long). Open the loop again and retry.', '', null, false);
				}
				else if(!phoromatic_system_admin::admin_allowed())
				{
					$notice = phoromatic_ui::message('error', 'Only an account administrator can cancel a loop.', '', null, false);
				}
				else
				{
					$said = phoromatic_loops::cancel($account, (int)$loop['No'], isset($_SESSION['UserName']) ? $_SESSION['UserName'] : '?', 'UserID ' . (isset($_SESSION['UserID']) ? $_SESSION['UserID'] : '?'));
					$notice = $said === null ? phoromatic_ui::message('ok', 'The loop is canceled. The PC stops it the next time it talks to this server.', '', null, false) : phoromatic_ui::message('error', self::h($said), '', null, false);
					$loop = phoromatic_loops::get($account, (int)$PATH[0]);
				}
			}
			$main = $loop === null ? self::missing() : self::one($loop, $now, $notice);
		}
		else
		{
			$page = isset($PATH[0]) && $PATH[0] === 'page' && isset($PATH[1]) && ctype_digit($PATH[1]) && strlen($PATH[1]) <= 4 ? max(1, (int)$PATH[1]) : 1;
			$main = self::listing($account, $page, $now);
		}
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
	protected static function missing()
	{
		return '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?results">Results</a><a href="?loops">Loops</a><span aria-current="page">Not found</span></nav>' .
			'<div class="bx-pagehead"><div><h1 class="bx-title">No such loop</h1></div></div>' . phoromatic_ui::message('error', 'This account has no loop with that number. <a href="?loops">Back to the loops</a>.', '', null, false);
	}
	protected static function listing($account, $page, $now)
	{
		$rows = phoromatic_loops::all($account, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);
		$more = count($rows) > self::PER_PAGE;
		$rows = array_slice($rows, 0, self::PER_PAGE);
		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Loops</h1><p class="bx-lede">Baseline mode runs, newest first. Open one to see its iterations.</p></div></div>';
		if(empty($rows))
		{
			return $main . '<section class="bx-card"><p><strong>No loops yet.</strong></p><p>Tick <em>Baseline mode</em> on a suite in <a href="?build_suite">Build a suite</a>, then start it at a PC. Each run of it shows up here, newest first.</p></section>';
		}
		$body = '';
		foreach($rows as $l)
		{
			list($tone, $words) = self::state($l);
			if($l['ended'])
			{
				$when = self::when($l['EndedOn'], $now);
			}
			else if($l['wait_text'] !== null)
			{
				$when = self::h($l['wait_text']);
			}
			else if($l['silent'])
			{
				$when = 'No word since ' . self::when($l['LastHeardOn'], $now);
			}
			else
			{
				$when = 'Since ' . self::when($l['StartedOn'], $now);
			}
			$body .= '<tr><td><a href="?loops/' . (int)$l['No'] . '"><strong>Loop ' . (int)$l['No'] . '</strong></a></td><td data-l="System">' . self::h($l['SystemTitle']) . '</td><td data-l="Suite">' . self::h($l['SuiteTitle']) . '</td>' .
				'<td data-l="Software">' . self::software($l) . '</td><td class="lp-nowrap">' . self::dots($l) . '</td><td>' . phoromatic_ui::pill($tone, self::h($words)) . '</td><td class="bx-muted">' . $when . '</td></tr>';
		}
		$main .= '<section class="bx-card bx-card--flush"><div class="bx-table-wrap" role="region" aria-label="Loops" tabindex="0"><table class="bx-table lp-cards"><thead><tr><th>Loop</th><th>System</th><th>Suite</th><th>Software</th><th>Iterations</th><th>State</th><th>When</th></tr></thead><tbody>' . $body . '</tbody></table></div></section>';
		if($page > 1 || $more)
		{
			$main .= '<p class="bx-pager">' . ($page > 1 ? '<a href="?loops' . ($page > 2 ? '/page/' . ($page - 1) : '') . '">Newer loops</a>' : '') . ($more ? '<a href="?loops/page/' . ($page + 1) . '">Older loops</a>' : '') . '</p>';
		}
		return $main;
	}
	// An administrator's way to say Without or With, and the label, for a loop a schedule started (nobody typed them at the PC)
	protected static function mark_form($l)
	{
		$opt = function($v, $name) use ($l) { return '<option value="' . $v . '"' . (($l['Side'] === null ? '' : $l['Side']) === $v ? ' selected="selected"' : '') . '>' . $name . '</option>'; };
		return '<section class="bx-card"><h2 class="bx-h2">Mark this loop</h2><p class="bx-sub">A schedule started this loop, so nobody said at the PC whether it was Without or With the software.</p>' .
			'<form action="?loops/' . (int)$l['No'] . '" method="post">' . write_token_in_form() . '<input type="hidden" name="loop_mark" value="1" />' .
			'<p><label for="loop-side">Side</label><br /><select name="loop_side" id="loop-side">' . $opt('', 'Not marked') . $opt('without', 'Without the software') . $opt('with', 'With the software') . '</select></p>' .
			'<p><label for="loop-label">Label</label><br /><input type="text" name="loop_label" id="loop-label" maxlength="' . phoromatic_loops::MAX_LABEL . '" value="' . self::h((string)$l['Label']) . '" /></p>' .
			'<p><input type="submit" class="bx-btn bx-btn--primary" value="Save" /></p></form></section>';
	}
	protected static function one($l, $now, $notice = '')
	{
		list($tone, $words) = self::state($l);
		$by_hand = $l['Kind'] === 'session';
		$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?results">Results</a><a href="?loops">Loops</a><span aria-current="page">Loop ' . (int)$l['No'] . '</span></nav>';
		$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">Loop ' . (int)$l['No'] . '</h1><p class="bx-lede">' . self::h($l['SuiteTitle']) . ' on ' . self::h($l['SystemTitle']) . '</p></div></div>';
		$main .= $notice;
		// what to say about the loop's results: only "all in" when it is true
		$waiting = (int)$l['waiting_results'];
		if($l['ended'] && $l['reason_text'] !== '')
		{
			// a loop that stopped says why, whether or not its results are all in
			// (the state's words and the reason's sentence can be the same words, as for a canceled loop: said once)
			$main .= phoromatic_ui::message('warn', rtrim($l['reason_text'], '.') === $words ? '<strong>' . self::h($l['reason_text']) . '</strong>' : '<strong>' . self::h($words) . '.</strong> ' . self::h($l['reason_text']), '', null, false);
		}
		if($l['all_in'])
		{
			$main .= phoromatic_ui::message('ok', '<strong>All results are in.</strong> Safe to install or restore.', '', null, false);
		}
		else if($l['ended'])
		{
			$main .= phoromatic_ui::message('info', ($waiting > 0 ? '<strong>Still waiting for ' . $waiting . ' result' . ($waiting == 1 ? '' : 's') . '.</strong> They arrive from the PC when it is online. It is not safe to install or restore yet.' : '<strong>' . self::h($words) . '.</strong>'), '', null, false);
		}
		else if($l['wait_text'] !== null)
		{
			$main .= phoromatic_ui::message('warn', '<strong>' . self::h($l['wait_text']) . '</strong>', '', null, false);
		}
		else if($l['CancelOn'] !== null)
		{
			$main .= phoromatic_ui::message('info', '<strong>Canceled ' . self::when($l['CancelOn'], $now) . ' by ' . self::h($l['CancelBy']) . '.</strong> The PC stops the loop the next time it talks to this server.', '', null, false);
		}
		else if($l['silent'])
		{
			$main .= phoromatic_ui::message('warn', '<strong>No word since ' . self::when($l['LastHeardOn'], $now) . '.</strong> ' . ($l['last_iteration'] !== null ? 'The last result received was iteration ' . ($l['last_iteration'] == 0 ? 'practice' : (int)$l['last_iteration']) . '.' : 'No result has been received yet.') . ' The PC may be off, asleep or offline.', '', null, false);
		}
		else
		{
			$main .= phoromatic_ui::message('info', '<strong>' . self::h($words) . '.</strong> ' . ($l['reason_text'] !== '' ? self::h($l['reason_text']) : 'Last heard from this PC ' . self::when($l['LastHeardOn'], $now) . '.'), '', null, false);
		}
		if($l['ended'])
		{
			$main .= '<p><a class="bx-btn" href="?compare/' . (int)$l['No'] . '">Compare without and with</a></p>';
		}
		else if($l['CancelOn'] === null && !phoromatic_loops::hears_cancel($l))
		{
			$main .= '<p class="bx-sub">Cancel this loop at the PC: its Benchy engine can\'t be canceled from the server.</p>';
		}
		else if($l['CancelOn'] === null && phoromatic_system_admin::admin_allowed())
		{
			$main .= '<form action="?loops/' . (int)$l['No'] . '" method="post">' . write_token_in_form() . '<input type="hidden" name="loop_cancel" value="1" /><p><input type="submit" class="bx-btn" value="Cancel loop" onclick="return confirm(\'Cancel this loop? It cannot be undone.\');" /></p></form>';
		}
		// the iterations: the ones the server has, then the planned ones that have not started
		$have = array();
		foreach($l['iterations'] as $i)
		{
			$have[(int)$i['Iteration']] = $i;
		}
		$numbers = array_keys($have);
		for($n = 1; $n <= (int)$l['Planned']; $n++)
		{
			$numbers[] = $n;
		}
		$numbers = array_unique($numbers);
		sort($numbers);
		$rows = '';
		$env = array();
		foreach($numbers as $n)
		{
			$name = $n === 0 ? 'Practice' : (string)$n;
			if(!isset($have[$n]))
			{
				$rows .= '<tr><td><strong>' . $name . '</strong></td><td></td><td></td><td>' . phoromatic_ui::pill('neutral', $l['ended'] ? 'Not run' : 'Not started') . '</td></tr>';
				continue;
			}
			$i = $have[$n];
			$st = $i['Status'];
			$pill = $st === 'counted' ? array('good', 'Counts') : ($st === 'practice' ? array('neutral', 'Not counted') : ($st === 'failed' ? array('bad', 'Failed') : ($st === 'left_out' ? array('warn', 'Left out') : array('neutral', $i['status_text']))));
			$at = $i['BootOn'] !== null && !$by_hand ? $i['BootOn'] : $i['StartedOn'];
			if($i['PPRID'] !== null && $i['PPRID'] !== '')
			{
				$res = '<a href="?result/' . self::h(rawurlencode($i['PPRID'])) . '">Open the result</a>';
			}
			else if($st === 'counted' || $st === 'practice')
			{
				$res = '<span class="bx-muted">Waiting for the result</span>';
			}
			else
			{
				$res = '';
			}
			$rows .= '<tr><td><strong>' . $name . '</strong></td><td data-l="' . ($by_hand ? 'Started' : 'Restarted') . '">' . self::when($at, $now) . '</td><td data-l="Result">' . $res . '</td><td>' . phoromatic_ui::pill($pill[0], self::h($pill[1])) .
				($i['reason_text'] !== '' ? '<br /><span class="bx-sub">' . self::h($i['reason_text']) . '</span>' : '') . '</td></tr>';
			if(!empty($i['env']))
			{
				$env = $i['env'];
			}
		}
		$main .= '<div class="bx-cols2"><section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">Iterations</h2><span class="bx-sub">' . ($by_hand ? 'Done by hand, one after another' : 'Each one has its own restart') . '</span></div>' .
			'<div class="bx-table-wrap" role="region" aria-label="Iterations" tabindex="0"><table class="bx-table lp-cards"><thead><tr><th>Iteration</th><th>' . ($by_hand ? 'Started' : 'Restarted') . '</th><th>Result</th><th>Outcome</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
		$schedule = $l['ScheduleID'] === null ? null : phoromatic_native_admin::rows_of('SELECT * FROM phoromatic_schedules WHERE AccountID = :a AND ScheduleID = :s', array(':a' => $l['AccountID'], ':s' => (int)$l['ScheduleID']));
		$by = $l['ScheduleID'] === null ? ' at the PC' : (empty($schedule) ? ' by a schedule' : '');
		$facts = '<dt>System</dt><dd>' . self::h($l['SystemTitle']) . '</dd><dt>Suite</dt><dd>' . self::h($l['SuiteTitle']) . '</dd><dt>Software</dt><dd>' . self::software($l) . '</dd>' .
			'<dt>Started</dt><dd>' . self::when($l['StartedOn'], $now) . $by . '</dd>' .
			(empty($schedule) ? '' : '<dt>Schedule</dt><dd>Started from ' . (phoromatic_tickets::is_backing($schedule[0]) ? 'benchmark ticket <a href="?benchmark/' . (int)$schedule[0]['TicketID'] : 'schedule <a href="?schedules/' . (int)$l['ScheduleID']) . '">' . self::h($schedule[0]['Title']) . '</a></dd>') .
			($l['ScheduleID'] !== null && !$l['ended'] && $l['DeadlineOn'] !== null ? '<dt>Limit</dt><dd>Never runs past ' . self::when($l['DeadlineOn'], $now) . '</dd>' : '') .
			'<dt>Restarts</dt><dd>' . ($by_hand ? 'By hand' : 'Automatic') . '</dd>';
		if(!empty($env['os_build']))
		{
			$facts .= '<dt>Windows build</dt><dd>' . self::h($env['os_build']) . '</dd>';
		}
		if(isset($env['power_source']) && $env['power_source'] !== 'unknown')
		{
			$facts .= '<dt>Power</dt><dd>' . ($env['power_source'] === 'ac' ? 'Plugged in' : 'On battery') . (isset($env['power_mode']) && $env['power_mode'] !== 'unknown' ? ', ' . self::h(ucfirst(str_replace('_', ' ', $env['power_mode']))) : '') . '</dd>';
		}
		if($l['Engine'] !== null && $l['Engine'] !== '')
		{
			$facts .= '<dt>Benchy engine</dt><dd>' . self::h($l['Engine']) . '</dd>';
		}
		$main .= '<div class="bx-cols2__side"><section class="bx-card"><h2 class="bx-h2">About this loop</h2><dl class="bx-facts">' . $facts . '</dl></section>' .
			($l['ScheduleID'] !== null && phoromatic_system_admin::admin_allowed() ? self::mark_form($l) : '') . '</div></div>';
		return $main;
	}
}

?>
