<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2016 - 2022, Phoronix Media
	Copyright (C) 2016 - 2022, Michael Larabel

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

class phoromatic_testing implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Testing';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	public static function render_page_process($PATH)
	{
		echo phoromatic_webui_header_logged_in();
		$h = function($t) { return phoromatic_ui::h($t); };
		$can = !PHOROMATIC_USER_IS_VIEWER;

		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Testing</h1><p class="bx-lede">Run tests on a timer, or once, on the systems you choose.</p></div></div>';
		$cards = '<a class="bx-stat bx-stat--plain" href="?schedules"><span class="bx-stat__label">Test Schedules</span><span class="bx-stat__note">Tests that run on a recurring basis (daily or another period) or whenever a trigger or event occurs, like a new commit. See what is running and what ran last.</span></a>';
		if($can)
		{
			$cards .= '<a class="bx-stat bx-stat--plain" href="?sched"><span class="bx-stat__label">Create A Schedule</span><span class="bx-stat__note">Create a schedule, then add the tests or suites to run on the selected systems.</span></a>' .
				'<a class="bx-stat bx-stat--plain" href="?benchmark"><span class="bx-stat__label">Run A Benchmark</span><span class="bx-stat__note">A one-time benchmark on selected systems, and where to set up a stress run.</span></a>' .
				'<a class="bx-stat bx-stat--plain" href="?build_suite"><span class="bx-stat__label">Create A Suite</span><span class="bx-stat__note">Build a suite, a collection of predefined test profiles.</span></a>' .
				'<a class="bx-stat bx-stat--plain" href="?local_suites"><span class="bx-stat__label">View Local Suites</span><span class="bx-stat__note">See the local suites available for your benchmarking needs.</span></a>';
		}
		$main .= '<section class="bx-band" aria-label="Testing pages">' . $cards . '</section>';

		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_benchmark_tickets WHERE AccountID = :account_id AND State >= 0 AND TicketIssueTime > :time_cutoff ORDER BY TicketIssueTime DESC LIMIT 30');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$stmt->bindValue(':time_cutoff', (time() - (60 * 60 * 24 * 14)));
		$result = $stmt->execute();
		$rows = '';
		while($result && $row = $result->fetchArray())
		{
			$rows .= '<li><a href="?benchmark/' . (int)$row['TicketID'] . '">' . $h($row['Title']) . '</a>' . ($row['TicketIssueTime'] ? ' <span class="bx-muted">issued ' . $h(date('j M H:i', (int)$row['TicketIssueTime'])) . '</span>' : '') . '</li>';
		}
		$main .= '<section class="bx-card" aria-labelledby="tk-h"><div class="bx-card__head"><h2 class="bx-h2" id="tk-h">Active Benchmark Tickets</h2>' . ($can ? '<a href="?benchmark/all">View all past tickets</a>' : '') . '</div>' .
			($rows === '' ? '<div class="bx-empty"><p class="bx-empty__title">No tickets in the last two weeks</p>' . ($can ? '<p><a class="bx-btn" href="?benchmark">Run a benchmark</a></p>' : '') . '</div>' : '<ul class="bx-list">' . $rows . '</ul>') . '</section>';

		echo '<div class="bx-page">' . $main . '</div>';
		echo phoromatic_webui_footer();
	}
}

?>
