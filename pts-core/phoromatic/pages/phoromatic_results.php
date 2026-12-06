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

class phoromatic_results implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Test Schedules';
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
		$main = null;
		$notes = '';
		$h = function($t) { return phoromatic_ui::h($t); };
		$js = function($t) { return phoromatic_ui::h(str_replace(array('\\', "'"), array('\\\\', "\\'"), (string)$t)); };
		$now = time();

		if(!PHOROMATIC_USER_IS_VIEWER && isset($PATH[0]) && $PATH[0] == 'delete' && ($_SERVER['REQUEST_METHOD'] != 'POST' || !verify_submission_token() || !phoromatic_private_repo_web::origin_ok()))
		{
			// Deleting is a POST with the CSRF token from the Delete button, so a link or an image tag cannot delete anything
			$notes .= phoromatic_ui::message('error', 'Nothing was deleted: use the Delete button after selecting results.', '', null, true);
			$_POST = array(); // a form that failed the check is not read for anything else, and the page below is not cut short
		}
		else if(!PHOROMATIC_USER_IS_VIEWER && isset($PATH[0]) && $PATH[0] == 'delete' && isset($PATH[1]))
		{
			$pprids = explode(',', $PATH[1]);
			$deleted = 0;

			foreach($pprids as $pprid)
			{
				$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_results WHERE AccountID = :account_id AND PPRID = :pprid LIMIT 1');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt->bindValue(':pprid', $pprid);
				$result = $stmt->execute();
				if($result && ($row = $result->fetchArray()))
				{
					$composite_xml = phoromatic_server::phoromatic_account_result_path($_SESSION['AccountID'], $row['UploadID']) . 'composite.xml';
					if(is_file($composite_xml))
					{
						unlink($composite_xml);
					}

					pts_file_io::delete(phoromatic_server::phoromatic_account_result_path($_SESSION['AccountID'], $row['UploadID']), null, true);
					$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_results_results WHERE AccountID = :account_id AND UploadID = :upload_id');
					$stmt->bindValue(':account_id', $_SESSION['AccountID']);
					$stmt->bindValue(':upload_id', $row['UploadID']);
					$result = $stmt->execute();

					$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_results_systems WHERE AccountID = :account_id AND UploadID = :upload_id');
					$stmt->bindValue(':account_id', $_SESSION['AccountID']);
					$stmt->bindValue(':upload_id', $row['UploadID']);
					$result = $stmt->execute();
					phoromatic_local_results::forget_upload($_SESSION['AccountID'], $row['UploadID']);
					$deleted++;
				}

				$stmt = phoromatic_server::$db->prepare('DELETE FROM phoromatic_results WHERE AccountID = :account_id AND PPRID = :pprid');
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt->bindValue(':pprid', $pprid);
				$result = $stmt->execute();

				// TODO XXX fix below
				//$upload_dir = phoromatic_server::phoromatic_account_result_path($_SESSION['AccountID'], $upload_id);
				//pts_file_io::delete($upload_dir);
			}
			$notes .= phoromatic_ui::message($deleted > 0 ? 'ok' : 'info', $deleted > 0 ? 'Deleted ' . pts_strings::plural_handler($deleted, 'result') . '.' : 'No matching result was found, so nothing was deleted.', '', null, true);
		}

		if($main == null)
		{
			if(isset($_POST) && !empty($_POST) && !verify_submission_token())
			{
				echo '<div class="bx-page">' . phoromatic_ui::message('error', 'The form could not be verified (it may have been open too long). Open the results page again and retry.', 'Invalid form submission.', array('?results', 'Results'), true) . '</div>';
				echo phoromatic_webui_footer();
				return;
			}

			phoromatic_quit_if_invalid_input_found(array('result_limit', 'containing_tests', 'time_end', 'time_start', 'search', 'containing_hardware', 'containing_software'));
			if(isset($_POST['result_limit']))
			{
				if(is_numeric($_POST['result_limit']) && $_POST['result_limit'] > 9)
				{
					$result_limit = $_POST['result_limit'];
				}
				else
				{
					$result_limit = 0;
				}
			}
			else
			{
				$result_limit = 100;
			}
			$created_on = phoromatic_server::account_created_on($_SESSION['AccountID']);
			// root has no account, so no creation date: fall back to a year back instead of handing strtotime() a null
			$min_date = is_string($created_on) && $created_on !== '' && strtotime($created_on) !== false ? strtotime($created_on) : strtotime('-1 year');
			$default_start_date = max($min_date, strtotime('-1 year'));
			$min_date = date('Y-m-d', $min_date);
			$time_start = strtotime(isset($_POST['time_start']) && !empty($_POST['time_start']) ? $_POST['time_start'] : $min_date);
			if(empty($time_start))
			{
				$time_start = strtotime($min_date);
			}
			$time_end = strtotime((isset($_POST['time_end']) && !empty($_POST['time_end']) ? $_POST['time_end'] : date('Y-m-d')) . ' 23:59:59');
			if(empty($time_end))
			{
				$time_end = strtotime(date('Y-m-d') . ' 23:59:59');
			}
			$post = function($k) use ($h) { return isset($_POST[$k]) && is_string($_POST[$k]) ? $h($_POST[$k]) : ''; };
			// never the address of a delete request: the token on this form would make Update repeat it
			$filtered = !empty($_POST['containing_tests']) || !empty($_POST['containing_hardware']) || !empty($_POST['containing_software']) || !empty($_POST['search']);
			$filter_html = '<form action="' . (isset($PATH[0]) && $PATH[0] == 'delete' ? '?results' : $h($_SERVER['REQUEST_URI'])) . '" method="post" class="bx-form">' . write_token_in_form() . '<div class="bx-filters">' .
				'<div class="bx-field"><label for="time_start">Results from</label><input id="time_start" name="time_start" type="date" required pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" min="' . $min_date . '" value="' . (isset($_POST['time_start']) ? $post('time_start') : date('Y-m-d', $default_start_date)) . '" max="' . date('Y-m-d') . '" /></div>' .
				'<div class="bx-field"><label for="time_end">To</label><input id="time_end" name="time_end" type="date" required pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" min="' . $min_date . '" value="' . (isset($_POST['time_end']) ? $post('time_end') : date('Y-m-d')) . '" max="' . date('Y-m-d') . '" /></div>' .
				'<div class="bx-field"><label for="containing_tests">With tests</label><input type="text" name="containing_tests" id="containing_tests" value="' . $post('containing_tests') . '" /></div>' .
				'<div class="bx-field"><label for="containing_hardware">With hardware</label><input type="text" name="containing_hardware" id="containing_hardware" value="' . $post('containing_hardware') . '" /></div>' .
				'<div class="bx-field"><label for="containing_software">With system software</label><input type="text" name="containing_software" id="containing_software" value="' . $post('containing_software') . '" /></div>' .
				'<div class="bx-field"><label for="search_for">Search for</label><input type="text" name="search" id="search_for" value="' . $post('search') . '" /></div>' .
				'<div class="bx-field"><label for="result_limit">Limit results to</label><select id="result_limit" name="result_limit">';
			for($i = 100; $i <= 500; $i += 100)
			{
				$filter_html .= '<option value="' . $i . '"' . ($result_limit == $i ? ' selected="selected"' : null) . '>' . $i . '</option>';
			}
			$filter_html .= '<option value=""' . (isset($_POST['result_limit']) && empty($result_limit) ? ' selected="selected"' : null) . '>No Limit</option>';
			$filter_html .= '</select></div></div><p class="bx-help"><em>AND</em>, <em>OR</em>, and <em>NOT</em> search operators are supported for the tests, hardware and system software fields.</p><div class="bx-actions"><input type="button" value="Reset" onclick="phoromatic_clear_results_search_fields();" class="bx-btn" /><input type="submit" value="Update" class="bx-btn bx-btn--primary" /></div></form>';
			$search_for = (!isset($_POST['search']) || empty($_POST['search']) ? null : 'AND (Title LIKE :search OR Description LIKE :search OR UploadID IN (SELECT UploadID FROM phoromatic_results_systems WHERE AccountID = :account_id AND (Software LIKE :search OR Hardware LIKE :search)))');
			if(isset($_POST['containing_hardware']) && !empty($_POST['containing_hardware']))
			{
				$hw_advanced_query = stripos($_POST['containing_hardware'], ' AND ') !== false || stripos($_POST['containing_hardware'], ' OR ') !== false || stripos($_POST['containing_hardware'], ' NOT ') !== false;
				if($hw_advanced_query || true)
				{
					$hw_advanced_query = pts_phoroql::search_query_to_tree($_POST['containing_hardware']);
				}
				else
				{
					$search_for .= ' AND UploadID IN (SELECT UploadID FROM phoromatic_results_systems WHERE AccountID = :account_id AND Hardware LIKE :containing_hardware)';
				}
			}
			if(isset($_POST['containing_software']) && !empty($_POST['containing_software']))
			{
				$sw_advanced_query = strpos($_POST['containing_software'], ' AND ') !== false || strpos($_POST['containing_software'], ' OR ') !== false || strpos($_POST['containing_software'], ' NOT ') !== false;
				if($sw_advanced_query || true)
				{
					$sw_advanced_query = pts_phoroql::search_query_to_tree($_POST['containing_software']);
				}
				else
				{
					$search_for .= ' AND UploadID IN (SELECT UploadID FROM phoromatic_results_systems WHERE AccountID = :account_id AND Software LIKE :containing_software)';
				}
			}

			if(isset($PATH[1]) && $PATH[0] == 'hash')
			{
				// Find matching comparison hashes
				$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, ScheduleID, BenchmarkTicketID, PPRID, UploadTime, TimesViewed, AccountID, UploadID, InProgress' . (phoromatic_local_results::ready() ? ', RanBy' : '') . ' FROM phoromatic_results WHERE AccountID = :account_id ' . $search_for. ' AND ComparisonHash = :comparison_hash ORDER BY UploadTime DESC');
				$stmt->bindValue(':comparison_hash', $PATH[1]);
			}
			else if(isset($PATH[1]) && $PATH[0] == 'ticket')
			{
				// Find matching ticket results
				$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, ScheduleID, BenchmarkTicketID, PPRID, UploadTime, TimesViewed, AccountID, UploadID, InProgress' . (phoromatic_local_results::ready() ? ', RanBy' : '') . ' FROM phoromatic_results WHERE AccountID = :account_id ' . $search_for. ' AND BenchmarkTicketID = :ticket_id ORDER BY UploadTime DESC');
				$stmt->bindValue(':ticket_id', $PATH[1]);
			}
			else
			{
				$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, ScheduleID, BenchmarkTicketID, PPRID, UploadTime, TimesViewed, AccountID, UploadID, InProgress' . (phoromatic_local_results::ready() ? ', RanBy' : '') . ' FROM phoromatic_results WHERE AccountID = :account_id ' . $search_for. ' ORDER BY UploadTime DESC');
			}

			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':search', (isset($_POST['search']) ? '%' . $_POST['search'] . '%' : null));
			$stmt->bindValue(':containing_hardware', (isset($_POST['containing_hardware']) ? '%' . $_POST['containing_hardware'] . '%' : null));
			$stmt->bindValue(':containing_software', (isset($_POST['containing_software']) ? '%' . $_POST['containing_software'] . '%' : null));
			$test_result_result = $stmt->execute();
			$results = 0;
			$groups = array('rs-progress' => array(), 'rs-today' => array(), 'rs-earlier' => array());
			$containing_tests = isset($_POST['containing_tests']) ? $_POST['containing_tests'] : null;
			if(!empty($containing_tests))
			{
				$containing_tests = pts_phoroql::search_query_to_tree($containing_tests);
			}

			while($test_result_row = $test_result_result->fetchArray())
			{
				if(strtotime($test_result_row['UploadTime']) > $time_end)
				{
					continue;
				}
				if(strtotime($test_result_row['UploadTime']) < $time_start)
				{
					//break;
				}
				if(!empty($result_limit) && $result_limit > 1 && $result_limit == $results)
				{
					break;
				}

				$composite_xml = phoromatic_server::phoromatic_account_result_path($test_result_row['AccountID'], $test_result_row['UploadID']) . 'composite.xml';
				$result_file = new pts_result_file($composite_xml);

				if(isset($_POST['containing_hardware']) && !empty($_POST['containing_hardware']) && $hw_advanced_query)
				{
					//if(!$result_file->contains_system_hardware($_POST['containing_hardware']))
					if(!pts_phoroql::evaluate_search_tree($hw_advanced_query, 'AND', array($result_file, 'contains_system_hardware')))
					{
						continue;
					}
				}
				if(isset($_POST['containing_software']) && !empty($_POST['containing_software']) && $sw_advanced_query)
				{
					if(!pts_phoroql::evaluate_search_tree($sw_advanced_query, 'AND', array($result_file, 'contains_system_software')))
					{
						continue;
					}
				}
				if(!empty($containing_tests))
				{
					if(!pts_phoroql::evaluate_search_tree($containing_tests, 'AND', array($result_file, 'contains_test')))
					{
						continue;
					}
				}

				$p = $h($test_result_row['PPRID']);
				$up = strtotime((string)$test_result_row['UploadTime']);
				$is_today = $up !== false && date('Y-m-d', $up) === date('Y-m-d', $now);
				$row_html = '<tr id="result_select_' . $p . '"><td><input type="checkbox" id="result_compare_checkbox_' . $p . '" onclick="javascript:phoromatic_checkbox_toggle_result_comparison(\'' . $js($test_result_row['PPRID']) . '\');" onchange="return false;" aria-label="Select this result" /></td>' .
					'<td class="bx-trunc"><a href="?result/' . $h(rawurlencode($test_result_row['PPRID'])) . '">' . phoromatic_task_html($test_result_row['Title']) . '</a>' . ((int)$test_result_row['InProgress'] === 1 ? ' ' . phoromatic_ui::pill('info', 'In progress', true) : '') .
					(phoromatic_local_results::is_local($test_result_row) ? '<br /><em class="bx-muted">Local run' . (isset($test_result_row['RanBy']) && $test_result_row['RanBy'] !== null && $test_result_row['RanBy'] !== '' ? ', by ' . $h($test_result_row['RanBy']) : '') . '</em>' : '') . '</td>' .
					'<td class="bx-trunc">' . $h(phoromatic_server::system_id_to_name($test_result_row['SystemID'])) . '</td>' .
					'<td class="bx-trunc">' . ((int)$test_result_row['ScheduleID'] > 0 && ($sn = phoromatic_server::schedule_id_to_name($test_result_row['ScheduleID'])) ? '<a href="?schedules/' . (int)$test_result_row['ScheduleID'] . '">' . $h($sn) . '</a>' : '<span class="bx-muted">&mdash;</span>') . '</td>' .
					'<td>' . phoromatic_ui::age($up === false ? null : max(0, $now - $up), false, $now) . '</td><td>' . (int)$test_result_row['TimesViewed'] . ' views</td></tr>';
				if((int)$test_result_row['InProgress'] === 1)
				{
					$groups['rs-progress'][] = $row_html;
				}
				else
				{
					$groups[$is_today ? 'rs-today' : 'rs-earlier'][] = $row_html;
				}
				$results++;
			}

			$table = function($id, $title, $rows, $empty) {
				$html = '<section class="bx-group" id="' . $id . '" aria-labelledby="' . $id . '-h"><h2 class="bx-h2" id="' . $id . '-h">' . $title . ' <span class="bx-count">' . count($rows) . '</span></h2><div class="bx-card bx-card--flush">';
				if(empty($rows))
				{
					return $html . '<p class="bx-muted">' . $empty . '</p></div></section>';
				}
				return $html . '<div class="bx-table-wrap" role="region" aria-labelledby="' . $id . '-h" tabindex="0"><table class="bx-table bx-table--results"><thead><tr><th><span class="bx-vh">Select</span></th><th>Result</th><th>System</th><th>Schedule</th><th>Uploaded</th><th>Viewed</th></tr></thead><tbody>' . implode('', $rows) . '</tbody></table></div></div></section>';
			};
			$band = phoromatic_status::results($_SESSION['AccountID'], $now);
			$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">Account Test Results</h1><p class="bx-lede">Everything uploaded to this account, newest first.</p></div></div>' . $notes;
			if($band['last_upload'] === null && !$filtered)
			{
				$main .= '<section class="bx-card"><div class="bx-empty"><p class="bx-empty__title">No results yet</p><p>Results appear here once a system finishes a test. Run a test from a schedule or as a one-time benchmark.</p><p><a class="bx-btn bx-btn--primary" href="?schedules">Open the schedules</a></p></div></section>';
			}
			else
			{
				$main .= '<section class="bx-band" aria-label="Results summary">';
				$main .= phoromatic_ui::stat('plain', 'Today', $band['today_done'], 'Finished, all results', '#rs-today');
				$main .= phoromatic_ui::stat('plain', 'Last 7 days', $band['week_done'], 'Finished, all results', '#');
				$main .= phoromatic_ui::stat('info', 'In progress', $band['in_progress'], $band['in_progress'] > 0 ? null : 'Nothing running', '#rs-progress');
				$main .= phoromatic_ui::stat('plain', 'Last upload', 0, $band['last_upload_age'] === null ? 'Nothing uploaded yet' : 'ago', '#', $band['last_upload_age'] === null ? 'None' : ($band['last_upload_age'] < 60 ? 'just now' : phoromatic_status::age_text($band['last_upload_age'])));
				$main .= '</section><p class="bx-muted">These counts cover all results of the account, not only the ones listed below. In-progress results are counted on their own card.</p>';
				$main .= '<details class="bx-card bx-details"' . ($filtered ? ' open="open"' : '') . '><summary>Filter and search</summary>' . $filter_html . '</details>';
				if($results > 3)
				{
					$main .= '<p class="bx-selectall"><label class="bx-check"><input type="checkbox" id="global_checkbox" onclick="javascript:phoromatic_toggle_checkboxes_on_page(this);" onchange="return false;" /> Select every result on this page</label> <span class="bx-muted">' . $results . ' shown. Tick results to compare or delete them.</span></p>';
				}
				if($results == 0)
				{
					$main .= '<section class="bx-card"><div class="bx-empty"><p class="bx-empty__title">No results match</p><p>Nothing in the chosen dates matches these filters. Widen the dates or clear a field.</p></div></section>';
				}
				else
				{
					$main .= $table('rs-progress', 'In progress', $groups['rs-progress'], 'Nothing is running right now.');
					$main .= $table('rs-today', 'Today', $groups['rs-today'], 'Nothing uploaded today.');
					$main .= $table('rs-earlier', 'Earlier', $groups['rs-earlier'], 'Nothing older in this range.');
				}
			}
		}

		echo '<div class="bx-page">' . $main . '</div>';
		echo phoromatic_webui_footer();
	}
}

?>
