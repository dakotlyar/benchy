<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2015 - 2016, Phoronix Media
	Copyright (C) 2015 - 2016, Michael Larabel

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

class phoromatic_local_suites implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Local Test Suite';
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
		$suite_dir = phoromatic_server::phoromatic_account_suite_path($_SESSION['AccountID']);
		$h = function($t) { return phoromatic_ui::h($t); };
		$notes = '';
		$cards = '';

		if(!PHOROMATIC_USER_IS_VIEWER && isset($PATH[0]) && $PATH[0] == 'delete' && phoromatic_post_allowed())
		{
			foreach(explode(',', isset($PATH[1]) ? $PATH[1] : '') as $raw_id)
			{
				// each name becomes a folder name: decoded, then checked
				if(($id = phoromatic_tenant_path::uri_segment($raw_id, 255)) !== false && is_file($suite_dir . $id . '/suite-definition.xml'))
				{
					$notes .= phoromatic_ui::message('ok', '<strong>Deleting:</strong> ' . $h($id), '', null, true);
					unlink($suite_dir . $id . '/suite-definition.xml');
					pts_file_io::delete($suite_dir . $id, null, true);
				}
			}
		}

		if(!PHOROMATIC_USER_IS_VIEWER && $_SERVER['REQUEST_METHOD'] != 'POST' && isset($PATH[0]) && ($PATH[0] == 'delete' || $PATH[0] == 'delete-native') && isset($PATH[1]) && isset($PATH[2]) && $PATH[2] == 'confirm')
		{
			// the step before a delete: a page that names the suite and posts to the delete address (no JavaScript needed); nothing is deleted here
			$title = null;
			$action = null;
			if($PATH[0] == 'delete-native' && ctype_digit($PATH[1]) && phoromatic_native_suites::ready())
			{
				$ns = phoromatic_native_suites::get($_SESSION['AccountID'], (int)$PATH[1]);
				if(!empty($ns))
				{
					$title = $ns['Title'];
					$action = '?local_suites/delete-native/' . (int)$PATH[1];
				}
			}
			else if($PATH[0] == 'delete' && ($id = phoromatic_tenant_path::uri_segment($PATH[1], 255)) !== false && is_file($suite_dir . $id . '/suite-definition.xml'))
			{
				$title = $id;
				$action = '?local_suites/delete/' . rawurlencode($id);
			}
			if($action !== null)
			{
				$btn = str_replace('<input type="submit" value', '<input type="submit" class="bx-btn bx-btn--danger" value', phoromatic_post_button($action, 'Delete Suite'));
				$main = '<section class="bx-confirm" aria-labelledby="c-h"><h1 class="bx-title" id="c-h">Delete suite ' . $h($title) . '?</h1>' .
					phoromatic_ui::message('warn', 'The suite is removed from this account. Schedules that use it will no longer run it. This can\'t be undone.', 'Warning:', null, false) .
					'<div class="bx-actions">' . $btn . '<a class="bx-btn" href="?local_suites">Cancel</a></div></section>';
				echo phoromatic_webui_header_logged_in();
				echo phoromatic_webui_bare($main);
				echo phoromatic_webui_footer();
				return;
			}
			$notes .= phoromatic_ui::message('error', 'That suite was not found.', 'Error:', null, true);
		}

		$suite_count = 0;
		if(!PHOROMATIC_USER_IS_VIEWER && isset($PATH[0]) && $PATH[0] == 'delete-native' && isset($PATH[1]) && ctype_digit($PATH[1]) && phoromatic_post_allowed())
		{
			$e = phoromatic_native_suites::delete($_SESSION['AccountID'], (int)$PATH[1], phoromatic_native_admin::actor_of());
			$notes .= $e === null ? phoromatic_ui::message('ok', '<strong>Deleted native suite ' . (int)$PATH[1] . '.</strong>', '', null, true) : phoromatic_ui::message('error', '<strong>' . $h($e) . '</strong>', '', null, true);
		}
		// The native suites (catalog tests, built-in and repository tests), kept in the database rather than as files; they run on systems with the native engine
		if(phoromatic_native_suites::ready())
		{
			$offer = phoromatic_native_suites::offer($_SESSION['AccountID']);
			$pinned = phoromatic_catalog::ready() ? phoromatic_catalog_sched::withdrawn_pins($_SESSION['AccountID']) : array('suites' => array());
			if(!PHOROMATIC_USER_IS_VIEWER && !empty($pinned['suites']))
			{
				$names = array();
				foreach($pinned['suites'] as $sid => $w)
				{
					$names[] = '<a href="#native-' . (int)$sid . '">' . $h($w['title']) . '</a>';
				}
				$notes .= phoromatic_ui::message('warn', '<strong>' . count($names) . (count($names) == 1 ? ' suite uses' : ' suites use') . ' a withdrawn test version:</strong> ' . implode(', ', $names) . '.', '', null, false);
			}
			foreach(phoromatic_native_suites::all($_SESSION['AccountID']) as $ns)
			{
				$suite_count++;
				$members = phoromatic_native_suites::members($_SESSION['AccountID'], (int)$ns['SuiteID']);
				$used = phoromatic_native_suites::used_by($_SESSION['AccountID'], (int)$ns['SuiteID']);
				$cards .= '<section class="bx-card bx-suite" aria-labelledby="native-h-' . (int)$ns['SuiteID'] . '"><a name="native-' . (int)$ns['SuiteID'] . '"></a><div class="bx-card__head"><h2 class="bx-h2" id="native-h-' . (int)$ns['SuiteID'] . '">' . $h($ns['Title']) . ' [native suite ' . (int)$ns['SuiteID'] . ']</h2>' . phoromatic_ui::pill('info', 'Native', true) . '</div>';
				$cards .= '<p><strong>Engine:</strong> Native &middot; revision ' . (int)$ns['Revision'] . ' &middot; ' . count($members) . ' test' . (count($members) == 1 ? '' : 's') . ' &middot; ' .
					$h(phoromatic_native_suites::platform_text(phoromatic_native_suites::suite_platforms($offer, array_map(function($x) { return array('ref' => $x['Ref'], 'version' => $x['Version']); }, $members)))) . '</p>';
				if(trim((string)$ns['Description']) !== '')
				{
					$cards .= '<p><em>' . $h($ns['Description']) . '</em></p>';
				}
				$phrases = phoromatic_native_suites::admin_phrases($_SESSION['AccountID'], $offer, $members);
				if(!empty($phrases))
				{
					$cards .= phoromatic_ui::message('warn', '<strong>Administrator rights:</strong> ' . $h(implode('; ', $phrases)) . '. ' . $h((string)phoromatic_native_suites::confirmation_text($_SESSION['AccountID'], phoromatic_native_suites::get($_SESSION['AccountID'], (int)$ns['SuiteID']))), '', null, false);
				}
				$cards .= '<p class="bx-muted">' . (empty($used) ? 'Not used by any schedule.' : 'Used by ' . $h(implode(', ', array_values($used))) . '.') . '</p>';
				if(!PHOROMATIC_USER_IS_VIEWER)
				{
					$cards .= '<div class="bx-actions bx-suite__actions"><a class="bx-btn" href="?build_suite/native/' . (int)$ns['SuiteID'] . '">Edit Suite</a>' . '<a class="bx-btn bx-btn--danger" href="?local_suites/delete-native/' . (int)$ns['SuiteID'] . '/confirm">Delete Suite</a>' . '</div>';
				}
				$cards .= '<details class="bx-suite__tests"><summary>Tests in this suite <span class="bx-count">' . count($members) . '</span></summary><div class="bx-suite__list">';
				foreach($members as $at => $m)
				{
					$labels = phoromatic_catalog::ready() ? phoromatic_catalog_sched::labels($_SESSION['AccountID'], $m['Ref'], $m['Version']) : array('known' => false);
					$opts = phoromatic_native_suites::options_text($offer, $m['Ref'], $m['Version'], $m['OptionsJSON']);
					$cards .= '<h3>' . $h(phoromatic_native_suites::title_of($offer, $m['Ref'])) . ' [' . $h($m['Ref']) . ']</h3><p class="bx-muted">' . ($m['Version'] !== null ? 'Pinned to ' . $h($m['Version']) : 'Not pinned') .
						($labels['known'] ? ' - ' . $h($labels['tier']) : '') . ($opts !== '' ? ' - ' . $h($opts) : '') . '</p>';
					if($m['Version'] !== null && phoromatic_catalog::ready() && ($why = phoromatic_catalog_sched::withdrawn($_SESSION['AccountID'], $m['Ref'], $m['Version'])) !== null)
					{
						$cards .= '<p style="color: var(--ph-bad);">' . $h($m['Ref'] . ' ' . $m['Version']) . ' was withdrawn: ' . $h($why) . '. Pick another version.' . (PHOROMATIC_USER_IS_VIEWER ? '' : phoromatic_native_admin::switch_member_form($_SESSION['AccountID'], (int)$ns['SuiteID'], $at, $m['Ref'], $m['Version'], 'list')) . '</p>';
					}
				}
				$cards .= '</div></details></section>';
			}
		}
		foreach(pts_file_io::glob($suite_dir . '*/suite-definition.xml') as $xml_path)
		{
			$suite_count++;
			$id = basename(dirname($xml_path));
			$test_suite = new pts_test_suite($xml_path);

			$cards .= '<section class="bx-card bx-suite" aria-labelledby="pts-h-' . $h(md5($id)) . '"><a name="' . $h($id) . '"></a><div class="bx-card__head"><h2 class="bx-h2" id="pts-h-' . $h(md5($id)) . '">' . $h($test_suite->get_title()) . ' [' . $h($id) . ']</h2>' . phoromatic_ui::pill('neutral', 'Phoronix', true) . '</div>';
			$cards .= '<p><strong>Engine:</strong> Phoronix</p><p><strong>' . $h($test_suite->get_maintainer()) . '</strong></p>';
			$cards .= '<p><em>' . $h($test_suite->get_description()) . '</em></p>';
			if(!PHOROMATIC_USER_IS_VIEWER)
			{
				$cards .= '<div class="bx-actions bx-suite__actions"><a class="bx-btn" href="?build_suite/' . rawurlencode($id) . '">Edit Suite</a>' . '<a class="bx-btn bx-btn--danger" href="?local_suites/delete/' . rawurlencode($id) . '/confirm">Delete Suite</a></div>';
			}
			$test_suite->sort_contained_tests();
			$tros = $test_suite->get_contained_test_result_objects();
			$cards .= '<details class="bx-suite__tests"><summary>Tests in this suite <span class="bx-count">' . count($tros) . '</span></summary><div class="bx-suite__list">';
			foreach($tros as $tro)
			{
				$cards .= '<h3>' . $h($tro->test_profile->get_title()) . ' [' . $h($tro->test_profile->get_identifier()) . ']</h3>';
				$cards .= '<p class="bx-muted">' . $h($tro->get_arguments_description()) . '</p>';
			}
			$cards .= '</div></details></section>';
		}

		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Local suites</h1><p class="bx-lede">These are test suites created by you or another account within your group. Suites are an easy collection of test profiles. New suites can be trivially made via the <a href="/?build_suite">build suite</a> page.</p></div>' .
			(PHOROMATIC_USER_IS_VIEWER ? '' : '<div class="bx-actions"><a class="bx-btn bx-btn--primary" href="/?build_suite">Build a suite</a></div>') . '</div>' . $notes;
		if($suite_count == 0)
		{
			$main .= '<div class="bx-empty"><p class="bx-empty__title">No Test Suites Found</p><p>A suite saves a set of tests and their settings under one name, so a schedule can run them together.</p>' .
				(PHOROMATIC_USER_IS_VIEWER ? '' : '<p><a class="bx-btn bx-btn--primary" href="/?build_suite">Build a suite</a></p>') . '</div>';
		}

		echo phoromatic_webui_header_logged_in();
		echo phoromatic_webui_bare($main . $cards);
		echo phoromatic_webui_footer();
	}
}

?>
