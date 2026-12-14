<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2015, Phoronix Media
	Copyright (C) 2015, Michael Larabel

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

class phoromatic_admin_data implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Phoromatic Server Data';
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
		if($_SESSION['AdminLevel'] != -40)
		{
			header('Location: /?main');
			return;
		}
		$notice = '';
		$token_missing = !isset($_SESSION['Token']) || !is_string($_SESSION['Token']) || $_SESSION['Token'] === '';
		if($token_missing)
		{
			// A root session opened before root sessions carried a CSRF token
			$notice = phoromatic_ui::message('error', 'This session has no security token yet, so nothing on this page can be changed. Log out and log in again as root.', 'Error:', null, true);
		}
		if(!$token_missing && isset($PATH[0]) && isset($PATH[1]))
		{
			switch($PATH[0])
			{
				case 'delete':
					if(in_array($PATH[1], array('result', 'schedule', 'ticket', 'trigger'), true) && ($_SERVER['REQUEST_METHOD'] != 'POST' || !verify_submission_token() || !phoromatic_private_repo_web::origin_ok()))
					{
						// Same rule as removing a system below: POST + CSRF token + same-origin only, so a link or image tag cannot delete anything
						$notice = phoromatic_ui::message('warn', 'Nothing was changed: removing this needs the Remove button on this page.', 'Warning:', null, true);
						break;
					}
					if($PATH[1] == 'result')
					{
						$pprids = explode(',', $PATH[2]);

						foreach($pprids as $pprid)
						{
							$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_results WHERE PPRID = :pprid LIMIT 1');
							$stmt->bindValue(':pprid', $pprid);
							$result = $stmt->execute();
							if($result && ($row = $result->fetchArray()))
							{
								$composite_xml = phoromatic_server::phoromatic_account_result_path($row['AccountID'], $row['UploadID']) . 'composite.xml';
								if(is_file($composite_xml))
								{
									unlink($composite_xml);
								}

								pts_file_io::delete(phoromatic_server::phoromatic_account_result_path($row['AccountID'], $row['UploadID']), null, true);

								$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_results_results WHERE AccountID = :account_id AND UploadID = :upload_id');
								$stmt->bindValue(':account_id', $row['AccountID']);
								$stmt->bindValue(':upload_id', $row['UploadID']);
								$result = $stmt->execute();

								$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_results_systems WHERE AccountID = :account_id AND UploadID = :upload_id');
								$stmt->bindValue(':account_id', $row['AccountID']);
								$stmt->bindValue(':upload_id', $row['UploadID']);
								$result = $stmt->execute();
								phoromatic_local_results::forget_upload($row['AccountID'], $row['UploadID']);
							}

							$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_results WHERE PPRID = :pprid');
							$stmt->bindValue(':pprid', $pprid);
							$result = $stmt->execute();

							// TODO XXX fix below
							//$upload_dir = phoromatic_server::phoromatic_account_result_path($_SESSION['AccountID'], $upload_id);
							//pts_file_io::delete($upload_dir);
						}

/*						$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_results_results WHERE AccountID = :account_id AND UploadID = :upload_id');
						$stmt->bindValue(':account_id', $PATH[2]);
						$stmt->bindValue(':upload_id', $PATH[3]);
						$result = $stmt->execute();
						$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_results_systems WHERE AccountID = :account_id AND UploadID = :upload_id');
						$stmt->bindValue(':account_id', $PATH[2]);
						$stmt->bindValue(':upload_id', $PATH[3]);
						$result = $stmt->execute();

						$result_dir = phoromatic_server::phoromatic_account_result_path($PATH[2], $PATH[3]);
						if(is_dir($result_dir))
						{
							pts_file_io::delete($result_dir, null, true);
						}
*/
					}
					else if($PATH[1] == 'schedule')
					{
						$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_schedules WHERE AccountID = :account_id AND ScheduleID = :schedule_id');
						$stmt->bindValue(':account_id', $PATH[2]);
						$stmt->bindValue(':schedule_id', $PATH[3]);
						$result = $stmt->execute();
					}
					else if($PATH[1] == 'system')
					{
						// Not a hard delete any more: POST + CSRF token + same-origin only, and it writes the same tombstone as the systems page
						// (only a disabled system, audited). A GET link or image tag does nothing.
						if($_SERVER['REQUEST_METHOD'] != 'POST' || !verify_submission_token() || !phoromatic_private_repo_web::origin_ok() || !isset($PATH[3]))
						{
							$notice = phoromatic_ui::message('warn', 'Nothing was changed: removing a system needs the Remove button on this page.', 'Warning:', null, true);
						}
						else
						{
							$outcome = phoromatic_system_admin::delete($PATH[2], $PATH[3], $_SESSION['UserName'], 'RootAdmin');
							$notice = phoromatic_ui::message($outcome['ok'] ? 'ok' : 'error', '<strong>' . phoromatic_ui::h($outcome['message']) . '</strong>', '', null, true);
						}
					}
					else if($PATH[1] == 'ticket' && ($t = phoromatic_tickets::ready() ? phoromatic_tickets::ticket($PATH[2], $PATH[3]) : null) && phoromatic_tickets::is_native($t))
					{
						// a native ticket goes with its schedule and triggers, or they would keep running it
						if($_SERVER['REQUEST_METHOD'] == 'POST' && verify_submission_token() && phoromatic_private_repo_web::origin_ok())
						{
							phoromatic_tickets::remove($PATH[2], $PATH[3], false);
						}
					}
					else if($PATH[1] == 'ticket')
					{
						$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_benchmark_tickets WHERE AccountID = :account_id AND TicketID = :ticket_id');
						$stmt->bindValue(':account_id', $PATH[2]);
						$stmt->bindValue(':ticket_id', $PATH[3]);
						$result = $stmt->execute();
					}
					else if($PATH[1] == 'trigger')
					{
						$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_schedules_triggers WHERE AccountID = :account_id AND ScheduleID = :schedule_id AND Trigger = :trigger');
						$stmt->bindValue(':account_id', $PATH[2]);
						$stmt->bindValue(':schedule_id', $PATH[3]);
						$stmt->bindValue(':trigger', rawurldecode((string)$PATH[4]));   // (the link carries it rawurlencoded; PHP leaves the request path as it came)
						$result = $stmt->execute();
					}
					break;
			}
		}

		$h = function($t) { return phoromatic_ui::h($t); };
		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Phoromatic Server Data</h1><p class="bx-lede">Everything stored on this server, across accounts. Removing a row here is permanent.</p></div></div>' . $notice;
		// Deleting selected results is a POST with the CSRF token (the selection lives in localStorage, as for the comparison)
		$main .= '<script type="text/javascript">function phoromatic_admin_delete_results() { if(typeof(Storage) === "undefined" || !localStorage.comparison_pprids) { return; } var ids = []; try { ids = JSON.parse(localStorage.comparison_pprids); } catch(e) { ids = []; } if(Array.isArray(ids) && ids.length > 0 && confirm("Press OK to delete the " + ids.length + " selected results.")) { localStorage.removeItem("comparison_pprids"); var f = document.createElement("form"); f.method = "post"; f.action = "?admin_data/delete/result/" + ids.map(encodeURIComponent).join(","); var t = document.createElement("input"); t.type = "hidden"; t.name = "token_submit"; t.value = ' . json_encode((string)(isset($_SESSION['Token']) ? $_SESSION['Token'] : '')) . '; f.appendChild(t); document.body.appendChild(f); f.submit(); } }</script>';
		// one card per list: $rows are already-escaped table cells
		$card = function($id, $title, $heads, $rows, $empty, $extra = '') use ($h)
		{
			$out = '<section class="bx-card bx-card--flush" aria-labelledby="' . $id . '"><div class="bx-card__head"><h2 class="bx-h2" id="' . $id . '">' . $h($title) . ' <span class="bx-count">' . count($rows) . '</span></h2>' . $extra . '</div>';
			if(empty($rows))
			{
				return $out . '<div class="bx-empty"><p class="bx-empty__title">' . $h($empty) . '</p></div></section>';
			}
			$out .= '<div class="bx-table-wrap" role="region" aria-labelledby="' . $id . '" tabindex="0"><table class="bx-table"><thead><tr>';
			foreach($heads as $head)
			{
				$out .= '<th>' . $h($head) . '</th>';
			}
			return $out . '</tr></thead><tbody>' . implode('', $rows) . '</tbody></table></div></section>';
		};
		$remove = function($path, $confirm, $label = 'Permanently Remove') use ($h)
		{
			return '<form method="post" action="/?admin_data/delete/' . $path . '" onsubmit="return confirm(\'' . $confirm . '\');">' . write_token_in_form() . '<input type="submit" value="' . $h($label) . '" class="bx-btn bx-btn--danger" /></form>';
		};
		// an account with no group name shows its id, so the Account column is never empty
		$account_name = function($account_id) use ($h) { $name = trim((string)phoromatic_server::account_id_to_group_name($account_id)); return $h($name !== '' ? $name : (string)$account_id); };

		// Test results: the checkbox ids are the ones phoromatic.js looks for (selection for the comparison and for the removal button)
		$rows = array();
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, ScheduleID, PPRID, UploadTime, TimesViewed, AccountID, UploadID FROM phoromatic_results ORDER BY UploadTime DESC LIMIT 100');
		$test_result_result = $stmt->execute();
		while($test_result_row = $test_result_result->fetchArray())
		{
			$pprid = (string)$test_result_row['PPRID'];
			$box = preg_match('/^[A-Za-z0-9_-]+$/', $pprid) ? '<input type="checkbox" id="result_compare_checkbox_' . $pprid . '" onclick="javascript:phoromatic_checkbox_toggle_result_comparison(\'' . $pprid . '\');" onchange="return false;" aria-label="Select this result" />' : '';
			$rows[] = '<tr id="result_select_' . $h($pprid) . '"><td>' . $box . '</td><td>' . $h($test_result_row['Title']) . '</td><td>' . $h(phoromatic_server::system_id_to_name($test_result_row['SystemID'], $test_result_row['AccountID'])) . '</td><td>' . $h(phoromatic_server::user_friendly_timedate($test_result_row['UploadTime'])) . '</td><td>' . (int)$test_result_row['TimesViewed'] . ' Times Viewed</td></tr>';
		}
		$main .= $card('ad-results', 'Recent Test Results', array('', 'Title', 'System', 'Uploaded', 'Views'), $rows, 'No Results Found');

		foreach(array(array('ad-sched', 'Active Test Schedules', 'State >= 1'), array('ad-sched-off', 'Inactive Test Schedules', 'State < 1')) as $def)
		{
			$rows = array();
			$stmt = phoromatic_server::$db->prepare('SELECT Title, ScheduleID, Description, RunTargetSystems, RunTargetGroups, RunAt, ActiveOn, AccountID FROM phoromatic_schedules WHERE ' . $def[2] . phoromatic_tickets::not_backing() . ' ORDER BY Title ASC');
			$result = $stmt->execute();
			while($row = $result->fetchArray())
			{
				$rows[] = '<tr><td>' . $h($row['Title']) . '</td><td>' . $account_name($row['AccountID']) . '</td><td>' . $h(pts_strings::plural_handler(count(phoromatic_server::systems_associated_with_schedule($row['AccountID'], $row['ScheduleID'])), 'System')) . '</td><td><strong>' . $h(phoromatic_schedule_activeon_string($row['ActiveOn'], $row['RunAt'])) . '</strong></td><td>' . $remove('schedule/' . $h($row['AccountID']) . '/' . $h($row['ScheduleID']), 'Permanently remove this schedule?') . '</td></tr>';
			}
			$main .= $card($def[0], $def[1], array('Schedule', 'Account', 'Systems', 'Runs', ''), $rows, 'No Schedules Found');
		}

		$rows = array();
		$stmt = phoromatic_server::$db->prepare('SELECT Trigger, TriggeredOn, AccountID, ScheduleID FROM phoromatic_schedules_triggers ORDER BY TriggeredOn DESC');
		$result = $stmt->execute();
		while($row = $result->fetchArray())
		{
			$rows[] = '<tr><td>' . $h($row['Trigger']) . '</td><td>' . $h($row['TriggeredOn']) . '</td><td>' . $account_name($row['AccountID']) . '</td><td>' . $remove('trigger/' . $h($row['AccountID']) . '/' . $h($row['ScheduleID']) . '/' . rawurlencode((string)$row['Trigger']), 'Permanently remove this trigger?') . '</td></tr>';
		}
		$main .= $card('ad-trig', 'Schedule Triggers', array('Trigger', 'Triggered', 'Account', ''), $rows, 'No Triggers Found');

		foreach(array(array('ad-sys', 'Active Systems', 'State >= 0'), array('ad-sys-off', 'Inactive Systems', 'State < 0 AND DeletedOn IS NULL')) as $def)
		{
			$rows = array();
			$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, LocalIP, CurrentTask, LastCommunication, EstimatedTimeForTask, TaskPercentComplete, AccountID FROM phoromatic_systems WHERE ' . $def[2] . ' ORDER BY LastCommunication DESC');
			$result = $stmt->execute();
			while($row = $result->fetchArray())
			{
				$last = strtotime((string)$row['LastCommunication']);
				$rows[] = '<tr><td>' . $h($row['Title']) . '</td><td>' . $account_name($row['AccountID']) . '</td><td class="bx-mono">' . $h($row['LocalIP']) . '</td><td>' . phoromatic_task_html($row['CurrentTask']) . '</td><td>' . ($last ? $h(date('j F Y H:i', $last)) : 'Never') . '</td><td>' . $remove('system/' . $h($row['AccountID']) . '/' . $h($row['SystemID']), 'Remove this disabled system? Its results are kept and the record stays as a deleted system.', 'Remove (disabled systems only)') . '</td></tr>';
			}
			$main .= $card($def[0], $def[1], array('System', 'Account', 'Address', 'Doing', 'Last communication', ''), $rows, 'No Systems Found');
		}

		$rows = array();
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_benchmark_tickets ORDER BY TicketIssueTime DESC');
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray())
		{
			$rows[] = '<tr><td>' . $h($row['Title']) . '</td><td>' . $remove('ticket/' . $h($row['AccountID']) . '/' . $h($row['TicketID']), 'Permanently remove this ticket?') . '</td></tr>';
		}
		$main .= $card('ad-tickets', 'Benchmark Tickets', array('Ticket', ''), $rows, 'No Tickets Found');

		echo phoromatic_webui_header_logged_in();
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
}

?>
