<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2014 - 2022, Phoronix Media
	Copyright (C) 2014 - 2022, Michael Larabel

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

class phoromatic_search implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Search';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	protected static function hit($title_html, $description_html, $href, $label)
	{
		// One match: $title_html and $description_html are already escaped, $href is built from an id or a validated name and is escaped here
		return '<li><strong>' . $title_html . '</strong>' . ($description_html !== '' ? '<br /><span class="bx-muted">' . $description_html . '</span>' : '') . '<span class="bx-list__end"><a href="' . phoromatic_ui::h($href) . '">' . phoromatic_ui::h($label) . '</a></span></li>';
	}
	protected static function section($title, $items)
	{
		return '<section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">' . $title . '</h2></div><ul class="bx-list">' . $items . '</ul></section>';
	}
	protected static function search_test_profiles($q)
	{
		$ret = null;
		foreach(pts_search::search_local_test_profiles($q) as $test)
		{
			$tp = new pts_test_profile($test);
			$ret .= self::hit(phoromatic_ui::h($tp->get_title()), phoromatic_ui::h($tp->get_description()), 'http://openbenchmarking.org/test/' . $tp->get_identifier(false), 'Learn More On OpenBenchmarking.org');
		}

		return $ret;
	}
	protected static function search_local_test_suites($q)
	{
		$ret = null;
		$suite_dir = phoromatic_server::phoromatic_account_suite_path($_SESSION['AccountID']);
		foreach(pts_file_io::glob($suite_dir . '*/suite-definition.xml') as $xml_path)
		{
			$id = basename(dirname($xml_path));
			$test_suite = new pts_test_suite($xml_path);
			$match = false;

			if(stripos($test_suite->get_title(), $q) === 0 || stripos($test_suite->get_description(), $q) !== false)
			{
				$match = true;
			}
			else
			{
				foreach($test_suite->get_contained_test_result_objects() as $tro)
				{
					if(stripos($tro->test_profile->get_identifier(), $q) !== false || stripos($tro->test_profile->get_title(), $q) === 0)
					{
						$match = true;
					}
				}
			}

			if($match)
			{
				$ret .= self::hit(phoromatic_ui::h($test_suite->get_title()), phoromatic_ui::h($test_suite->get_description()), '/?local_suites#' . rawurlencode($id), 'More Details');
			}
		}

		return $ret;
	}
	protected static function search_test_schedules($q)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT Title, Description, ScheduleID FROM phoromatic_schedules WHERE AccountID = :account_id AND State = 1' . phoromatic_tickets::not_backing());
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$result = $stmt->execute();
		$ret = null;

		while($row = $result->fetchArray())
		{
			$match = false;
			if(stripos($row['Title'], $q) === 0 || stripos($row['Description'], $q) !== false)
			{
				$match = true;
			}
			else
			{
				$stmt2 = phoromatic_server::$db->prepare('SELECT TestProfile FROM phoromatic_schedules_tests WHERE AccountID = :account_id AND ScheduleID = :schedule_id');
				$stmt2->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt2->bindValue(':schedule_id', $row['ScheduleID']);
				$result2 = $stmt2->execute();
				while($row2 = $result2->fetchArray())
				{
					if(stripos($row2['TestProfile'], $q) !== false)
					{
						$match = true;
					}
				}
			}

			if($match)
			{
				$ret .= self::hit(phoromatic_ui::h($row['Title']), phoromatic_ui::h($row['Description']), '/?schedules/' . (int)$row['ScheduleID'], 'More Details');
			}
		}

		return $ret;
	}
	protected static function search_test_results($q)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT Title, Description, UploadID, PPRID FROM phoromatic_results WHERE AccountID = :account_id');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$result = $stmt->execute();
		$ret = null;

		while($row = $result->fetchArray())
		{
			$match = false;
			if(stripos($row['Title'], $q) === 0 || stripos($row['Description'], $q) !== false)
			{
				$match = true;
			}
			else
			{
				$stmt2 = phoromatic_server::$db->prepare('SELECT TestProfile FROM phoromatic_results_results WHERE AccountID = :account_id AND UploadID = :upload_id');
				$stmt2->bindValue(':account_id', $_SESSION['AccountID']);
				$stmt2->bindValue(':upload_id', $row['UploadID']);
				$result2 = $stmt2->execute();
				while($row2 = $result2->fetchArray())
				{
					if(stripos($row2['TestProfile'], $q) !== false)
					{
						$match = true;
					}
				}
			}

			if($match)
			{
				$ret .= self::hit(phoromatic_task_html($row['Title']), phoromatic_task_html($row['Description']), '/?result/' . rawurlencode($row['PPRID']), 'View Results');
			}
		}

		return $ret;
	}
	protected static function search_test_systems($q)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT Title, Description, SystemID, Hardware, Software FROM phoromatic_systems WHERE AccountID = :account_id AND DeletedOn IS NULL');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$result = $stmt->execute();
		$ret = null;

		while($row = $result->fetchArray())
		{
			$match = false;
			if(stripos($row['Title'], $q) === 0 || stripos($row['Description'], $q) !== false || stripos($row['Hardware'], $q) !== false || stripos($row['Software'], $q) !== false)
			{
				$match = true;
			}

			if($match)
			{
				$ret .= self::hit(phoromatic_ui::h($row['Title']), phoromatic_ui::h($row['Description']), '/?systems/' . rawurlencode($row['SystemID']), 'View System');
			}
		}

		return $ret;
	}
	public static function render_page_process($PATH)
	{
		$search_query = isset($_REQUEST['search']) && is_string($_REQUEST['search']) ? pts_strings::sanitize($_REQUEST['search']) : '';
		$main = '';

		if(strlen($search_query) < 4)
		{
			$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Search Failed</h1></div></div>';
			$main .= phoromatic_ui::message('warn', 'Search Queries Must Be At Least Four Characters.', '', null, false);
		}
		else
		{
			$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Search Results For: ' . phoromatic_ui::h($search_query) . '</h1></div></div>';
			$category_matches = 0;

			foreach(array('Test Profile Matches' => self::search_test_profiles($search_query), 'Local Test Suite Matches' => self::search_local_test_suites($search_query), 'Test Schedule Matches' => self::search_test_schedules($search_query), 'Test Result Matches' => self::search_test_results($search_query), 'Test System Matches' => self::search_test_systems($search_query)) as $title => $items)
			{
				if($items != null)
				{
					$category_matches++;
					$main .= self::section($title, $items);
				}
			}

			if($category_matches == 0)
			{
				$main .= '<section class="bx-card"><div class="bx-empty"><p class="bx-empty__title">No Matches Found</p><p>Nothing in your tests, suites, schedules, results or systems matches that. Try a different word, or part of a test name.</p></div></section>';
			}
		}

		echo phoromatic_webui_header_logged_in();
		echo '<div class="bx-page">' . $main . '</div>';
		echo phoromatic_webui_footer();
	}
}

?>
