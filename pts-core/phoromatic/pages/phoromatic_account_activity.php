<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2014 - 2015, Phoronix Media
	Copyright (C) 2014 - 2015, Michael Larabel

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

class phoromatic_account_activity implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Account Activity';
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
		$h = function($t) { return phoromatic_ui::h($t); };
		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Recent Account Activity</h1><p class="bx-lede">What people and systems changed in this account, newest first. Audited changes, with more detail, are on the Audit log page for account administrators.</p></div></div>';
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_activity_stream WHERE AccountID = :account_id ORDER BY ActivityTime DESC');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$result = $stmt->execute();
		$row = $result->fetchArray();
		$prev_date = null;
		$lookup = function($sql, $key) use ($h)
		{
			$q = phoromatic_server::$db->prepare($sql);
			$q->bindValue(':account_id', $_SESSION['AccountID']);
			$q->bindValue(':id', $key);
			$r = $q->execute();
			return $r ? $r->fetchArray() : false;
		};

		if(empty($row))
		{
			$main .= '<div class="bx-empty"><p class="bx-empty__title">No activity found</p><p>Changes to systems, schedules, benchmarks, suites and settings in this account are listed here as they happen.</p></div>';
		}
		else
		{
			do
			{
				if($prev_date != substr($row['ActivityTime'], 0, 10))
				{
					if($prev_date != null)
						$main .= '</ul></section>';

					$prev_date = substr($row['ActivityTime'], 0, 10);
					$new_date = strtotime($row['ActivityTime']);

					if(date('Y-m-d') == $prev_date)
					{
						$day = 'Today';
					}
					else if($new_date > (time() - (60 * 60 * 24 * 6)))
					{
						$day = date('l', $new_date);
					}
					else
					{
						$day = date('j F Y', $new_date);
					}
					$main .= '<section class="bx-card" aria-label="' . $h($day) . '"><h2>' . $h($day) . '</h2><ul class="bx-feed">';
				}

				// Everything below is text a user or a client supplied: escaped here. The ids go into addresses only as numbers or encoded.
				$id_link_format = $h($row['ActivityEventID']);
				$eid = $row['ActivityEventID'];
				switch($row['ActivityEvent'])
				{
					case 'settings':
						$event_link_format = '<a href="?settings">settings</a>';
						break;
					case 'users':
						$event_link_format = '<a href="?users">a user</a>';
						break;
					case 'benchmark':
						$event_link_format = '<a href="?benchmark">benchmark</a>';
						$row1 = ctype_digit((string)$eid) ? $lookup('SELECT Title FROM phoromatic_benchmark_tickets WHERE AccountID = :account_id AND TicketID = :id', $eid) : false;
						if($row1)
						{
							$id_link_format = '<a href="?benchmark/' . (int)$eid . '">' . $h($row1['Title']) . '</a>';
						}
						break;
					case 'schedule':
						$event_link_format = '<a href="?schedules">schedule</a>';
						$row1 = ctype_digit((string)$eid) ? $lookup('SELECT Title FROM phoromatic_schedules WHERE AccountID = :account_id AND ScheduleID = :id', $eid) : false;
						if($row1)
						{
							$id_link_format = '<a href="?schedules/' . (int)$eid . '">' . $h($row1['Title']) . '</a>';
						}
						break;
					case 'tests_for_schedule':
						$event_link_format = 'a test for a schedule';
						$row1 = ctype_digit((string)$eid) ? $lookup('SELECT Title FROM phoromatic_schedules WHERE AccountID = :account_id AND ScheduleID = :id', $eid) : false;
						if($row1)
						{
							$id_link_format = '<a href="?schedules/' . (int)$eid . '">' . $h($row1['Title']) . '</a>';
						}
						break;
					case 'groups':
						$event_link_format = '<a href="?systems#group_edit">a group</a>';
						break;
					case 'suite':
						$event_link_format = '<a href="build_suite">test suite</a>';
						$id_link_format = '<a href="?local_suites#' . $h(rawurlencode((string)$eid)) . '">' . $h($eid) . '</a>';
						break;
					default:
						$event_link_format = $h($row['ActivityEvent']);
						break;
				}

				if($row['ActivityCreatorType'] == 'USER')
				{
					$main .= '<li><em class="bx-muted">' . $h(date('H:i', strtotime($row['ActivityTime']))) . '</em> &nbsp; <strong>' . $h($row['ActivityCreator']) . '</strong> <strong> ' . $h($row['ActivityEventType']) . '</strong> <strong>' . $event_link_format . '</strong>';

					if($row['ActivityEventID'] != null)
						$main .= ': ' . $id_link_format;

					$main .= '</li>' . PHP_EOL;
				}
			}
			while($row = $result->fetchArray());

			if($prev_date != null)
				$main .= '</ul></section>';
		}

		echo phoromatic_webui_header_logged_in();
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
}

?>
