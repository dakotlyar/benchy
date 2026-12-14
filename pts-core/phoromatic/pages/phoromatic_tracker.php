<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2014 - 2016, Phoronix Media
	Copyright (C) 2014 - 2016, Michael Larabel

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


class phoromatic_tracker implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Result Tracker';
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
		$h = function($t) { return phoromatic_ui::h($t); };

		if(isset($PATH[0]) && !empty($PATH[0]))
		{
			$PATH[0] = (int)$PATH[0];
			ini_set('memory_limit', '4G');
			if(isset($_POST['view_results_from_past']) && is_numeric($_POST['view_results_from_past']))
			{
				$cut_duration = $_POST['view_results_from_past'];
			}
			else
			{
				$cut_duration = 21;
			}
			$stmt = phoromatic_server::$db->prepare('SELECT UploadID, UploadTime, ScheduleID, Trigger, SystemID FROM phoromatic_results WHERE AccountID = :account_id AND ScheduleID = :schedule_id ORDER BY UploadTime DESC');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':schedule_id', $PATH[0]);
			$test_result_result = $stmt->execute();
			$cutoff_time = is_numeric($cut_duration) ? strtotime('today -' . $cut_duration . ' days') : false;

			$result_files = array();
			while($test_result_result && $row = $test_result_result->fetchArray())
			{
				if($cutoff_time !== false && strtotime($row['UploadTime']) < $cutoff_time)
					break;

				$composite_xml = phoromatic_server::phoromatic_account_result_path($_SESSION['AccountID'], $row['UploadID']) . 'composite.xml';
				if(!is_file($composite_xml))
				{
					continue;
				}

				// Add to result file
				$system_name = phoromatic_server::system_id_to_name($row['SystemID']) . ': ' . $row['Trigger'];
				$rf = new pts_result_file($composite_xml);
				$rf->rename_run(null, $system_name);
				$result_files[] = $rf;
			}

			$attributes = array('new_result_file_title' => phoromatic_server::schedule_id_to_name($PATH[0]));
			$result_file = new pts_result_file(null, true);
			$result_file->merge($result_files, $attributes);
			$extra_attributes = array('reverse_result_buffer' => true, 'force_simple_keys' => true, 'force_line_graph_compact' => true, 'force_tracking_line_graph' => true);

			if(isset($_POST['normalize_results']) && $_POST['normalize_results'])
			{
				$extra_attributes['normalize_result_buffer'] = true;
			}


			$main .= '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?tracker">Tracker</a><span aria-current="page">' . phoromatic_task_html($result_file->get_title()) . '</span></nav><div class="bx-pagehead"><div><h1 class="bx-title">' . phoromatic_task_html($result_file->get_title()) . '</h1></div></div>';

			if($result_file->get_system_count() == 1 || ($intent = pts_result_file_analyzer::analyze_result_file_intent($result_file, $intent, true)))
			{
				$table = new pts_ResultFileCompactSystemsTable($result_file, $intent);
			}
			else
			{
				$table = new pts_ResultFileSystemsTable($result_file);
			}

			$main .= '<p style="text-align: center; overflow: auto;" class="result_object">' . pts_render::render_graph_inline_embed($table, $result_file, $extra_attributes) . '</p>';

			$table = new pts_ResultFileTable($result_file, $intent);
			$main .= '<p style="text-align: center; overflow: auto;" class="result_object">' . pts_render::render_graph_inline_embed($table, $result_file, $extra_attributes) . '</p>';

			$main .= '<div id="pts_results_area">';
			foreach($result_file->get_result_objects((isset($_POST['show_only_changed_results']) ? 'ONLY_CHANGED_RESULTS' : -1)) as $i => $result_object)
			{
				$res = pts_render::render_graph_inline_embed($result_object, $result_file, $extra_attributes);
				$main .= '<h2><a name="r-' . (int)$i . '"></a><a name="' . $h($result_object->get_comparison_hash(true, false)) . '"></a>' . phoromatic_task_html($result_object->test_profile->get_title()) . '</h2>';
				$main .= '<p class="result_object">';
				$main .= $res;
				$main .= '</p>';
			}
			$main .= '</div>';

			$right = '<form action="' . htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES) . '" name="update_result_view" method="post">';
			$right .= '<p>Compare results for the past: ';
			$right .= '<select name="view_results_from_past" id="view_results_from_past">';
			$oldest_upload_time = strtotime(phoromatic_oldest_result_for_schedule($PATH[0]));
			$opts = array(
				'Two Weeks' => 14,
				'Three Weeks' => 21,
				'One Month' => 30,
				'Two Months' => 60,
				'Quarter' => 90,
				'Six Months' => 180,
				'Year' => 365,
				);
			foreach($opts as $str_name => $time_offset)
			{
				if($oldest_upload_time > (time() - (86400 * $time_offset)))
					break;
				$right .= '<option value="' . $time_offset . '">' . $str_name . '</option>';
			}
			$right .= '<option value="all">All Results</option>';
			$right .= '</select>';
			$right .= '</p>';
			$right .= '<p><input type="checkbox" name="normalize_results" value="1" ' . (isset($_POST['normalize_results']) ? 'checked="checked" ' : null) . '/> Normalize Results?</p>';
			$right .= '<p><input type="submit" value="Refresh Results"></p></form>';

		}
		else if(empty($PATH))
		{
			$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">Phoromatic Tracker</h1><p class="bx-lede">Result schedules that have enough uploaded test results from their systems to give a concise overview of performance over time.</p></div></div>';
			$stmt = phoromatic_server::$db->prepare('SELECT Title, ScheduleID, Description, RunTargetSystems, RunTargetGroups, RunAt, ActiveOn, (SELECT COUNT(*) FROM phoromatic_results WHERE AccountID = phoromatic_schedules.AccountID AND ScheduleID = phoromatic_schedules.ScheduleID) AS UploadedResultCount FROM phoromatic_schedules WHERE AccountID = :account_id AND State >= 1' . phoromatic_tickets::not_backing() . ' ORDER BY Title ASC');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$result = $stmt->execute();
			$rows = '';
			$trackable = 0;

			while($result && $row = $result->fetchArray())
			{
				if($row['UploadedResultCount'] > (((int)$row['RunTargetSystems'] + (int)$row['RunTargetGroups'] + 1) * 7))
				{
					$stmt_tests = phoromatic_server::$db->prepare('SELECT COUNT(*) AS TestCount FROM phoromatic_schedules_tests WHERE AccountID = :account_id AND ScheduleID = :schedule_id ORDER BY TestProfile ASC');
					$stmt_tests->bindValue(':account_id', $_SESSION['AccountID']);
					$stmt_tests->bindValue(':schedule_id', $row['ScheduleID']);
					$result_tests = $stmt_tests->execute();
					$row_tests = $result_tests->fetchArray();
					$test_count = !empty($row_tests) ? $row_tests['TestCount'] : 0;

					$group_count = empty($row['RunTargetGroups']) ? 0 : count(explode(',', $row['RunTargetGroups']));
					$rows .= '<tr><td class="bx-trunc"><a href="?tracker/' . (int)$row['ScheduleID'] . '">' . $h($row['Title']) . '</a></td><td>' . count(phoromatic_server::systems_associated_with_schedule($_SESSION['AccountID'], $row['ScheduleID'])) . '</td><td>' . $group_count . '</td><td>' . (int)$test_count . '</td><td>' . (int)$row['UploadedResultCount'] . '</td></tr>';
					$trackable++;
				}
			}

			$main .= '<section class="bx-card bx-card--flush" aria-labelledby="tt-h"><div class="bx-card__head"><h2 class="bx-h2" id="tt-h">Trackable Results <span class="bx-count">' . $trackable . '</span></h2></div>';
			if($rows === '')
			{
				$main .= '<div class="bx-empty"><p class="bx-empty__title">Nothing to track yet</p><p>A schedule shows up here once it has uploaded more than seven results for each system or group it runs on. Until then its results are on the Results page.</p><p><a class="bx-btn" href="?schedules">Open the schedules</a> <a class="bx-btn" href="?results">See the results</a></p></div>';
			}
			else
			{
				$main .= '<div class="bx-table-wrap" role="region" aria-labelledby="tt-h" tabindex="0"><table class="bx-table"><thead><tr><th>Schedule</th><th>Systems</th><th>Groups</th><th>Tests</th><th>Results</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
			}
			$main .= '</section>';
			$right = null;
		}

		echo $right === null ? phoromatic_webui_bare($main) : phoromatic_webui_main('<div class="bx-page">' . $main . '</div>', $right);
		echo phoromatic_webui_footer();
	}
}

?>
