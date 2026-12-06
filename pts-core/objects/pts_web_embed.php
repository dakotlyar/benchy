<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2018 - 2022, Phoronix Media
	Copyright (C) 2018 - 2022, Michael Larabel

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

class pts_web_embed
{
	public static function cookie_checkbox_option_helper($cookie_name, $description_string)
	{
		$html = '<p style="margin-top: 0; margin-bottom: 1px;">';
		if(isset($_COOKIE[$cookie_name]) && $_COOKIE[$cookie_name])
		{
			$html .= '<input type="checkbox" checked="checked" onchange="javascript:document.cookie=\'' . $cookie_name . '=0\'; location.reload();" /> ' . $description_string;
		}
		else
		{
			$html .= '<input type="checkbox" onchange="javascript:document.cookie=\'' . $cookie_name . '=1\'; location.reload();" /> ' . $description_string;
		}
		
		return $html . '</p>';
	}
	public static function cookie_input_helper($cookie_name, $description_string)
	{
		$html = '<p style="margin-top: 0; margin-bottom: 1px;"><input type="text" onchange="javascript:document.cookie=\'' . $cookie_name . '=\' + this.value + \'\'; location.reload();" value="' . (self::cookie_check($cookie_name) ? htmlspecialchars(self::cookie_check($cookie_name), ENT_QUOTES, 'UTF-8') : '') . '" placeholder="' . $description_string . '" /> </p>';
		
		return $html;
	}
	public static function cookie_check($cookie_name)
	{
		return isset($_COOKIE[$cookie_name]) && $_COOKIE[$cookie_name] ? $_COOKIE[$cookie_name] : false;
	}
	public static function tests_cmp_result_object_sort($a, $b)
	{
		$a_comp = $a->get_test_hardware_type() . $a->get_title();
		$b_comp = $b->get_test_hardware_type() . $b->get_title();

		return strcmp($a_comp, $b_comp);
	}
	public static function tests_list($tests_to_show = false, $bx = false)
	{
		// $bx = the Phoromatic page's card layout (escaped values, grouped sections, its own filter bar above); the default is the older markup other pages still use
		$html = '';
		if(!$bx)
		{
			$html .= pts_web_embed::cookie_checkbox_option_helper('show_linux_tests', 'Limit to tests that support Linux.');
			$html .= pts_web_embed::cookie_checkbox_option_helper('show_windows_tests', 'Limit to tests that support Windows.');
			$html .= pts_web_embed::cookie_checkbox_option_helper('show_macos_tests', 'Limit to tests that support macOS.');
			$html .= pts_web_embed::cookie_checkbox_option_helper('show_bsd_tests', 'Limit to tests that support BSD.');
			$html .= pts_web_embed::cookie_checkbox_option_helper('include_outdated_tests', 'Include test profiles not actively maintained (potentially outdated).');
			$html .= pts_web_embed::cookie_checkbox_option_helper('include_deprecated_tests', 'Include test profiles marked deprecated or broken.');
			$html .= pts_web_embed::cookie_checkbox_option_helper('linear_list', 'Show test profiles in a linear list.');
			$html .= pts_web_embed::cookie_input_helper('search_tests', 'Search test profiles');
		}
		$bx_groups = array();
		$tests = pts_openbenchmarking::available_tests(false, false, true);
		if($tests_to_show == false)
		{
			$tests_to_show = array();
			foreach($tests as $identifier)
			{
				$test_profile = new pts_test_profile($identifier);

				if($test_profile->get_title() == null)
				{
					// Don't show unsupported tests
					continue;
				}

				$tests_to_show[] = $test_profile;
			}
		}
		
		if($bx)
		{
			// (the page says what the list is; nothing but the groups is printed here)
		}
		else if(empty($tests_to_show))
		{
			$html .= '<p>No cached test profiles found.</p>';
		}
		else
		{
			$html .= '<p><em>The test profiles below are cached on the local system and in a current state. For a complete listing of available tests visit <a href="https://openbenchmarking.org/">OpenBenchmarking.org</a>.</em></p>';
		}

		if(!$bx)
		{
			$html .= '<div class="pts_test_boxes">';
		}
		$tests_to_show = array_unique($tests_to_show);
		usort($tests_to_show, array('pts_web_embed', 'tests_cmp_result_object_sort'));
		$category = null;
		$tests_in_category = 0;
		$outdated_exempt_repos = pts_openbenchmarking::outdated_exempt_repositories();
		foreach($tests_to_show as &$test_profile)
		{
			if($category != $test_profile->get_test_hardware_type())
			{
				$category = $test_profile->get_test_hardware_type();
				if($category == null)
				{
					continue;
				}
				if($tests_in_category > 0 && !$bx)
				{
					$html .= '<br style="clear: both;" /><em>' . pts_strings::plural_handler($tests_in_category, 'Test') . '</em>';
				}
				$tests_in_category = 0;
				if(!$bx)
				{
					$html .= '</div><a name="' . $category . '"></a>' . PHP_EOL . '<h2>' . $category . '</h2>' . PHP_EOL . '<div class="pts_test_boxes">';
				}
				$popularity_index = pts_openbenchmarking_client::popular_tests(-1, pts_openbenchmarking_client::read_repository_test_profile_attribute($test_profile, 'test_type'));
			}
			if($category == null)
			{
				continue;
			}
			if(self::cookie_check('include_deprecated_tests') == false && ($test_profile->get_status() == 'Deprecated' || $test_profile->get_status() == 'Broken'))
			{
				// Don't show deprecated/broken tests
				continue;
			}
			if(self::cookie_check('show_linux_tests') && !in_array('Linux', $test_profile->get_supported_platforms()))
			{
				continue;
			}
			if(self::cookie_check('show_windows_tests') && !in_array('Windows', $test_profile->get_supported_platforms()))
			{
				continue;
			}
			if(self::cookie_check('show_macos_tests') && !in_array('MacOSX', $test_profile->get_supported_platforms()))
			{
				continue;
			}
			if(self::cookie_check('show_bsd_tests') && !in_array('BSD', $test_profile->get_supported_platforms()))
			{
				continue;
			}

			$last_updated = pts_openbenchmarking_client::read_repository_test_profile_attribute($test_profile, 'last_updated');
			$versions = pts_openbenchmarking_client::read_repository_test_profile_attribute($test_profile, 'versions');
			$popularity = isset($popularity_index) && is_array($popularity_index) ? array_search($test_profile->get_identifier(false), $popularity_index) : false;
			
			if(self::cookie_check('include_outdated_tests') == false && $last_updated < (time() - (86400 * 365 * 4)) && !in_array(pts_openbenchmarking::repository_of_identifier($test_profile->get_identifier()), $outdated_exempt_repos))
			{
				// Don't show really old tests unless the repository is listed in OutdatedTestsExemptRepos
				continue;
			}
			if(!empty($search_query = self::cookie_check('search_tests')) && !pts_search::check_test_profile_match($test_profile, $search_query))
			{
				continue;
			}

			$secondary_message = '';
			if($last_updated > (time() - (86400 * 30)))
			{
				$secondary_message = count($versions) == 1 ? '- <em>Newly Added</em>' : '- <em>Recently Updated</em>';
			}
			else if($popularity === 0)
			{
				$secondary_message = '- <em>Most Popular</em>';
			}
			else if($popularity !== false && $popularity < 4)
			{
				$secondary_message = '- <em>Very Popular</em>';
			}
			else if($popularity !== false && $popularity < 6)
			{
				$secondary_message = '- <em>Quite Popular</em>';
			}

			if(defined('PHOROMATIC_SERVER'))
			{
				$test_page_url = '/?tests/' . $test_profile->get_identifier();
			}
			else
			{
				$test_page_url = WEB_URL_PATH . 'test/' . base64_encode($test_profile->get_identifier());
			}
			if($bx)
			{
				$e = function($t) { return htmlspecialchars((string)$t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
				$secondary_text = trim(strip_tags(str_replace('- ', '', $secondary_message)));
				if(self::cookie_check('linear_list'))
				{
					$bx_groups[$category][] = '<li class="bx-test-row"><a class="bx-test-row__title" href="' . $e($test_page_url) . '">' . $e($test_profile->get_title()) . '</a> <code class="bx-mono">' . $e($test_profile->get_identifier()) . '</code>' .
						($secondary_text !== '' ? ' <span class="bx-pill bx-pill--sm bx-pill--info"><span class="bx-pill__dot" aria-hidden="true"></span>' . $e($secondary_text) . '</span>' : '') . '<p class="bx-muted bx-test-row__desc">' . $e($test_profile->get_description()) . '</p></li>';
				}
				else
				{
					$bx_groups[$category][] = '<a href="' . $e($test_page_url) . '"><div class="table_test_box"><strong>' . $e($test_profile->get_title()) . '</strong><br /><span>~' . pts_strings::plural_handler(max(1, round(pts_openbenchmarking_client::read_repository_test_profile_attribute($test_profile, 'average_run_time') / 60)), 'min') . ' run-time' . ($secondary_text !== '' ? ' - <em>' . $e($secondary_text) . '</em>' : '') . '</span></div></a>';
				}
			}
			else if(self::cookie_check('linear_list'))
			{
				$html .= '<h1 style="margin-bottom: 0;"><a href="' . $test_page_url . '">' . $test_profile->get_title() . '</a></h1>';
				$html .= '<p><strong>' . $test_profile->get_identifier() . '</strong> ' . $secondary_message . ' <em>-</em> ' . $test_profile->get_description() . '</p>';
			}
			else
			{
				$html .= '<a href="' . $test_page_url . '"><div class="table_test_box"><strong>' . $test_profile->get_title(). '</strong><br /><span>~' . pts_strings::plural_handler(max(1, round(pts_openbenchmarking_client::read_repository_test_profile_attribute($test_profile, 'average_run_time') / 60)),
'min') . ' run-time ' . $secondary_message . '</span></div></a>';
			}
			$tests_in_category++;
		}
		if($bx)
		{
			if(empty($bx_groups))
			{
				return '<div class="bx-empty"><p class="bx-empty__title">No test profiles to show</p><p>Nothing is cached on this server for the filters above. Clear a filter, or turn on "Include test profiles not actively maintained" to widen the list.</p></div>';
			}
			$linear = self::cookie_check('linear_list');
			foreach($bx_groups as $cat => $cells)
			{
				$cat_e = htmlspecialchars((string)$cat, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
				$html .= '<section class="bx-group" id="tp-' . substr(sha1((string)$cat), 0, 8) . '" aria-labelledby="tp-' . substr(sha1((string)$cat), 0, 8) . '-h"><a name="' . $cat_e . '"></a><h2 class="bx-h2" id="tp-' . substr(sha1((string)$cat), 0, 8) . '-h">' . $cat_e . ' <span class="bx-count">' . count($cells) . '</span></h2>' .
					($linear ? '<ul class="bx-test-list">' . implode('', $cells) . '</ul>' : '<div class="pts_test_boxes">' . implode('', $cells) . '</div>') . '</section>';
			}
			return $html;
		}
		if($tests_in_category > 0)
		{
			$html .= '<br style="clear: both;" /><em>' . $tests_in_category . ' Tests</em>';
		}
		$html .= '</div>';
		
		return $html;
	}
	public static function suites_cmp_result_object_sort($a, $b)
	{
		$a_comp = $a->get_suite_type() . $a->get_title();
		$b_comp = $b->get_suite_type() . $b->get_title();

		return strcmp($a_comp, $b_comp);
	}
	public static function test_suites_list()
	{
		$html = '';
		$suites = pts_test_suites::all_suites_cached();
		$suites_to_show = array();
		foreach($suites as $identifier)
		{
			$test_suite = new pts_test_suite($identifier);

			if($test_suite->get_title() == null)
			{
				// Don't show unsupported suites
				continue;
			}

			$suites_to_show[] = $test_suite;
		}
		if(empty($suites_to_show))
		{
			$html .= '<p>No cached test suites found.</p>';
		}
		else
		{
			$html .= pts_web_embed::cookie_input_helper('search_suites', 'Search test suites');
			$html .= '<p><em>The test suites below are cached and available on the local system. For a complete listing of available test suites visit <a href="https://openbenchmarking.org/">OpenBenchmarking.org</a>.</em></p>';
		}

		$html .= '<div class="pts_test_boxes">';
		$suites_to_show = array_unique($suites_to_show);

		usort($suites_to_show, array('pts_web_embed', 'suites_cmp_result_object_sort'));
		$category = null;
		$suites_in_category = 0;
		foreach($suites_to_show as &$test_suite)
		{
			if(!empty($search_query = self::cookie_check('search_suites')) && !pts_search::check_test_suite_match($test_suite, $search_query))
			{
				continue;
			}
			if($category != $test_suite->get_suite_type())
			{
				$category = $test_suite->get_suite_type();
				if($category == null) continue;
				if($suites_in_category > 0)
				{
					$html .= '<br style="clear: both;" /><em>' . pts_strings::plural_handler($suites_in_category, 'Suite') . '</em>';
				}
				$suites_in_category = 0;
				$html .= '</div><a name="' . $category . '"></a>' . PHP_EOL . '<h2>' . $category . '</h2>' . PHP_EOL . '<div class="pts_test_boxes">';
			}
			if($category == null) continue;
			$suites_in_category++;

			$last_updated = pts_openbenchmarking_client::read_repository_test_suite_attribute($test_suite->get_identifier(), 'last_updated');
			$versions = pts_openbenchmarking_client::read_repository_test_suite_attribute($test_suite->get_identifier(), 'versions');
			$secondary_message = null;

			if($last_updated > (time() - (86400 * 45)))
			{
				// Mark it as newly updated if uploaded in past 3 weeks
				$secondary_message = count($versions) == 1 ? '- <em>Newly Added</em>' : '- <em>Recently Updated</em>';
			}

			$html .= '<a href="' . WEB_URL_PATH . 'suite/' . base64_encode($test_suite->get_identifier()) . '"><div class="table_test_box"><strong>' . $test_suite->get_title(). '</strong><br /><span>' . $test_suite->get_test_count() . ' Tests (' . $test_suite->get_unique_test_count() . ' Unique Profiles) ' . $secondary_message . '</span></div></a>';
		}
		if($suites_in_category > 0)
		{
			$html .= '<br style="clear: both;" /><em>' . $suites_in_category . ' Tests</em>';
		}
		$html .= '</div>';
		
		return $html;
	}
	public static function test_suite_overview(&$test_suite)
	{
		$html = '<h1>' . $test_suite->get_title() . '</h1>';

		$table = array();
		$table[] = array('Run Identifier: ', $test_suite->get_identifier());
		$table[] = array('Profile Version: ', $test_suite->get_version());
		$table[] = array('Maintainer: ', $test_suite->get_maintainer());
		$table[] = array('Test Type: ', $test_suite->get_suite_type());

		$cols = array(array(), array());
		foreach($table as &$row)
		{
			$row[0] = '<strong>' . $row[0] . '</strong>';
			$cols[0][] = $row[0];
			$cols[1][] = $row[1];
		}
		$html .= '<br /><div style="float: left;">' . implode('<br />', $cols[0]) . '</div>';
		$html .= '<div style="float: left; padding-left: 15px;">' . implode('<br />', $cols[1]) . '</div>' . '<br style="clear: both;" />';
		$html .= '<p>'. $test_suite->get_description() . '</p>';
		foreach($test_suite->get_contained_test_result_objects() as $ro)
		{
			$html .= '<h2><a href="' . WEB_URL_PATH . 'test/' . base64_encode($ro->test_profile->get_identifier()) . '">' . $ro->test_profile->get_title() . '</a></h2>';
			$html .= '<p>' . $ro->get_arguments_description() . '</p>';
		}
		
		return $html;
	}
	public static function test_profile_overview(&$test_profile, $bx = false)
	{
		// $bx = the Phoromatic page's card layout: every value printed is escaped, and the sections are cards. The default is the older markup the result viewer still uses.
		$e = $bx ? function($t) { return htmlspecialchars((string)$t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); } : function($t) { return $t; };
		$section = function($title, $inner_open = '<p>') use ($bx) { return $bx ? '<section class="bx-card"><h2 class="bx-h2">' . $title . '</h2>' . $inner_open : '<hr /><h2>' . $title . '</h2>' . $inner_open; };
		$close = $bx ? '</section>' : '</p>';
		$html = $bx ? '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="/?tests">Tests</a><a href="/?tests">Test profiles</a><span aria-current="page">' . $e($test_profile->get_title()) . '</span></nav><div class="bx-pagehead"><div><h1 class="bx-title">' . $e($test_profile->get_title()) . '</h1></div><div class="bx-actions"><a class="bx-btn" href="/?tests">All test profiles</a></div></div>' : '<h1>' . $test_profile->get_title() . '</h1>';

		if($test_profile->get_license() == 'Retail' || $test_profile->get_license() == 'Restricted')
		{
			$note = 'NOTE: This test profile is marked \'' . $e($test_profile->get_license()) . '\' and may have issues running without third-party/commercial dependencies.';
			$html .= $bx ? '<div class="bx-msg bx-msg--warn"><div class="bx-msg__body">' . $note . '</div></div>' : '<p><em>' . $note . '</em></p>';
		}
		if($test_profile->get_status() != 'Verified' && $test_profile->get_status() != null)
		{
			$note = 'NOTE: This test profile is marked \'' . $e($test_profile->get_status()) . '\' and may have known issues with test installation or execution.';
			$html .= $bx ? '<div class="bx-msg bx-msg--warn"><div class="bx-msg__body">' . $note . '</div></div>' : '<p><em>' . $note . '</em></p>';
		}

		$link = $bx ? function($url) use ($e) { return preg_match('#^https?://#i', (string)$url) ? '<a target="_blank" rel="noopener noreferrer" href="' . $e($url) . '">' . $e($url) . '</a>' : $e($url); }
			: function($url) { return '<a target="_blank" href="' . $url . '">' . $url . '</a>'; };
		$table = array();
		$table[] = array('Run Identifier: ', $e($test_profile->get_identifier()));
		$table[] = array('Profile Version: ', $e($test_profile->get_test_profile_version()));
		$table[] = array('Maintainer: ', $e($test_profile->get_maintainer()));
		$table[] = array('Test Type: ', $e($test_profile->get_test_hardware_type()));
		$table[] = array('Software Type: ', $e($test_profile->get_test_software_type()));
		$table[] = array('License Type: ', $e($test_profile->get_license()));
		$table[] = array('Test Status: ', $e($test_profile->get_status()));
		$table[] = array('Supported Platforms: ', $e(implode(', ', $test_profile->get_supported_platforms())));
		$table[] = array('Project Web-Site: ', $link($test_profile->get_project_url()));
		if($test_profile->get_repo_url())
		{
			$table[] = array('Project Repository: ', $link($test_profile->get_repo_url()));
		}

		$download_size = $test_profile->get_download_size();
		if(!empty($download_size))
		{
			$table[] = array('Download Size: ', $e($download_size) . ' MB');
		}

		$environment_size = $test_profile->get_environment_size();
		if(!empty($environment_size))
		{
			$table[] = array('Environment Size: ', $e($environment_size) . ' MB');
		}

		if($bx)
		{
			$html .= '<section class="bx-card"><h2 class="bx-h2">About this test profile</h2><p>' . $e($test_profile->get_description()) . '</p><dl class="bx-facts">';
			foreach($table as $row)
			{
				$html .= '<dt>' . rtrim($row[0], ': ') . '</dt><dd>' . ($row[1] === '' ? '<span class="bx-muted">not set</span>' : $row[1]) . '</dd>';
			}
			$html .= '</dl>';
		}
		else
		{
			$cols = array(array(), array());
			foreach($table as &$row)
			{
				$row[0] = '<strong>' . $row[0] . '</strong>';
				$cols[0][] = $row[0];
				$cols[1][] = $row[1];
			}
			$html .= '<br /><div style="float: left;">' . implode('<br />', $cols[0]) . '</div>';
			$html .= '<div style="float: left; padding-left: 15px;">' . implode('<br />', $cols[1]) . '</div>' . '<br style="clear: both;" />';
			$html .= '<p>'. $test_profile->get_description() . '</p>';
		}

		foreach(array('Pre-Install Message' => $test_profile->get_pre_install_message(), 'Post-Install Message' => $test_profile->get_post_install_message(), 'Pre-Run Message' => $test_profile->get_pre_run_message(), 'Post-Run Message' => $test_profile->get_post_run_message()) as $msg_type => $msg)
		{
			if($msg != null)
			{
				$html .= '<p><em>' . $msg_type . ': ' . $e($msg) . '</em></p>';
			}
		}

		$dependencies = $test_profile->get_external_dependencies();
		if(!empty($dependencies) && !empty($dependencies[0]))
		{
			$html .= PHP_EOL . '<strong>Software External Dependencies:</strong>' . '<br />';
			$html .= implode('<br />', array_map($e, $dependencies)) . '<br /><br />';
		}

		$system_dependencies = $test_profile->get_system_dependencies();
		if(!empty($system_dependencies))
		{
			$html .= PHP_EOL . '<strong>System Dependencies To Check For:</strong>' . '<br />';
			$html .= implode('<br />', array_map($e, $system_dependencies)) . '<br />';
		}
		
		if(stripos($test_profile->get_identifier(0), 'local/') === false)
		{
			$ob_url = 'https://openbenchmarking.org/test/' . $e($test_profile->get_identifier());
			$html .= PHP_EOL . '<br /><strong>OpenBenchmarking.org Test Profile Page: </strong>' . '<a href="' . $ob_url . '">' . $ob_url . '</a><br />';
		}
		if($bx)
		{
			$html .= '</section>';
		}

		$overview_data = $test_profile->get_generated_data();
		if(!empty($overview_data) && isset($overview_data['overview']) && !empty($overview_data['overview']))
		{
			$html .= $section('OpenBenchmarking.org Overview Metrics', $bx ? '' : '<p>');
			$tested_archs = array();
			foreach($overview_data['overview'] as $comparison_Hash => $d)
			{
				if(empty($d['description']) || $d['samples'] < 5)
				{
					continue;
				}
				$html .= '<h3>' . $e($d['description']) . '</h3>' . PHP_EOL;
				$html .= ($bx ? '<p>' : '') . '<strong>Average Deviation Between Runs:</strong> <em>'  . $e($d['stddev_avg']) . '%</em> ';
				$html .= '<strong>Sample Analysis Count:</strong> <em>'  . $e($d['samples']) . '</em></p>' . PHP_EOL;

				$box_buffer = new pts_test_result_buffer();
				$box_buffer->add_test_result('Overview', implode(',', $d['percentiles']));
				$tph = new pts_test_profile();
				$tph->set_test_title($d['description']);
				$tph->set_result_scale($d['unit']);
				$tph->set_result_proportion($d['hib'] ? 'HIB' : 'LIB');
				$box_result = new pts_test_result($tph);
				$box_result->set_test_result_buffer($box_buffer);
				$dd = new pts_graph_box_plot($box_result);
				$dd->data_is_percentiles();
				$html .= '<div class="results_area">' . pts_render::render_graph_inline_embed($dd) . '</div>';

				$html .= '<p><strong>[Run-Time Requirements] Average Run-Time:</strong> <em>'  . pts_strings::format_time($d['run_time_avg'], 'SECONDS', true, 60) . '</em> ' . ($bx ? '</p>' : '');

				$box_buffer = new pts_test_result_buffer();
				$box_buffer->add_test_result('Overview', implode(',', $d['run_time_percentiles']));
				$tph = new pts_test_profile();
				$tph->set_test_title($d['description'] . ' Run-Time Requirements');
				$tph->set_result_scale('Seconds');
				$tph->set_result_proportion('LIB');
				$box_result = new pts_test_result($tph);
				$box_result->set_test_result_buffer($box_buffer);
				$dd = new pts_graph_box_plot($box_result);
				$dd->data_is_percentiles();
				$html .= '<div class="results_area">' . pts_render::render_graph_inline_embed($dd) . '</div>';
				if(isset($d['tested_archs']) && !empty($d['tested_archs']))
				{
					foreach($d['tested_archs'] as $ta)
					{
						pts_arrays::unique_push($tested_archs, $ta);
					}
				}
			}
			if($bx)
			{
				$html .= '</section>';
			}
			if(isset($overview_data['capabilities']) && !empty($overview_data['capabilities']))
			{
				$html .= $section('OpenBenchmarking.org Workload Analysis');
				if(isset($overview_data['capabilities']['shared_libraries']) && !empty($overview_data['capabilities']['shared_libraries']))
				{
					$html .= '<strong>Shared Libraries Used By This Test:</strong> ' . implode(', ', array_map($e, $overview_data['capabilities']['shared_libraries'])) . '<br />';
				}
				if(isset($overview_data['capabilities']['default_instructions']) && !empty($overview_data['capabilities']['default_instructions']))
				{
					$html .= '<strong>Notable Instructions Used By Test On Capable CPUs:</strong> ' . implode(', ', array_map($e, $overview_data['capabilities']['default_instructions'])) . '<br />';
					if(isset($overview_data['capabilities']['max_instructions']) && !empty($overview_data['capabilities']['max_instructions']) && $overview_data['capabilities']['default_instructions'] != $overview_data['capabilities']['max_instructions'])
					{
						$html .= '<strong>Instructions Possible On Capable CPUs With Extra Compiler Flags:</strong> ' . implode(', ', array_map($e, $overview_data['capabilities']['max_instructions'])) . '<br />';
					}
				}
				if(isset($overview_data['capabilities']['honors_cflags']) && $overview_data['capabilities']['honors_cflags'] == 1)
				{
					$html .= '<strong>Honors CFLAGS/CXXFLAGS:</strong> ' . 'Yes' . '<br />';
				}
				if(isset($overview_data['capabilities']['scales_cpu_cores']) && $overview_data['capabilities']['scales_cpu_cores'] !== null)
				{
					$html .= '<strong>Test Multi-Threaded / CPU Core Scaling:</strong> ' . ($overview_data['capabilities']['scales_cpu_cores'] ? 'Yes' : 'No') . '<br />';
				}
				if(!empty($tested_archs))
				{
					sort($tested_archs);
					$html .= '<strong>Tested CPU Architectures:</strong> ' . implode(', ', array_map($e, $tested_archs)) . '<br />';
				}
				$html .= '</p>' . ($bx ? '</section>' : '');
			}
		}

		$change_log = $test_profile->get_changelog();
		if(!empty($change_log))
		{
			$html .= $section('Test Profile Change History');
			foreach($change_log as $version => $data)
			{
				$html .= '<strong>v' . $e($version) . '</strong> - <em>' . date('j F Y', $data['last_updated']) . '</em> - '  . $e($data['commit_description']) . '<br />' . PHP_EOL;
			}
			$html .= '</p>' . ($bx ? '</section>' : '');
		}

		$html .= $bx ? '' : '<hr />';
		
		return $html;
	}
}

?>
