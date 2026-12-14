<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2015 - 2021, Phoronix Media
	Copyright (C) 2015 - 2021, Michael Larabel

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

// The PHP engine's test profiles (the list that was ?tests). That engine is frozen; a profile's own page stays at ?tests/<repo>/<name>.
class phoromatic_tests_classic implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Classic (PHP) Tests';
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
		$main = null;
		$dc = pts_client::download_cache_path();
		$dc_exists = is_file($dc . 'pts-download-cache.json');
		if($dc_exists)
		{
			$cache_json = file_get_contents($dc . 'pts-download-cache.json');
			$cache_json = json_decode($cache_json, true);
		}

		$tests_to_show = array();
		foreach(array_merge(pts_tests::local_tests(), pts_openbenchmarking::available_tests(false)) as $test)
		{
			$cache_checked = false;
			if($dc_exists)
			{
				if($cache_json && isset($cache_json['phoronix-test-suite']['cached-tests']))
				{
					$cache_checked = true;
					if(!in_array($test, $cache_json['phoronix-test-suite']['cached-tests']))
					{
						//continue;
					}
				}
			}
			if(!$cache_checked && phoromatic_server::read_setting('show_local_tests_only') && pts_test_install_request::test_files_available_on_local_system($test) == false)
			{
				continue;
			}
			$tp = new pts_test_profile($test);

			if($tp->get_title() == null)
				continue;

			$tests_to_show[] = $tp;
		}
		$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">Classic (PHP) tests</h1><p class="bx-lede">Test profiles of the PHP engine, which is frozen. For Benchy\'s own tests see <a href="?tests">Tests</a>.</p></div></div>';
		// the filters are cookies the list reads on the next load, so each control reloads the page
		$main .= '<details class="bx-card bx-testfilters"' . (isset($_COOKIE['search_tests']) && $_COOKIE['search_tests'] !== '' ? ' open="open"' : '') . '><summary>Filter and search</summary>' .
			phoromatic_ui::cookie_search('search_tests', 'tp-search', 'Search test profiles', 'Name, identifier or what it measures') .
			'<fieldset class="bx-fieldset"><legend>Limit to tests that support</legend><div class="bx-checks">' .
			phoromatic_ui::cookie_toggle('show_linux_tests', 'Linux') . phoromatic_ui::cookie_toggle('show_windows_tests', 'Windows') . phoromatic_ui::cookie_toggle('show_macos_tests', 'macOS') . phoromatic_ui::cookie_toggle('show_bsd_tests', 'BSD') . '</div></fieldset>' .
			'<fieldset class="bx-fieldset"><legend>Also show</legend><div class="bx-checks">' .
			phoromatic_ui::cookie_toggle('include_outdated_tests', 'Test profiles not actively maintained (potentially outdated)') . phoromatic_ui::cookie_toggle('include_deprecated_tests', 'Test profiles marked deprecated or broken') . phoromatic_ui::cookie_toggle('linear_list', 'Show as a linear list') . '</div></fieldset></details>';
		$main .= pts_web_embed::tests_list($tests_to_show, true);

		echo phoromatic_webui_header_logged_in();
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
}

?>
