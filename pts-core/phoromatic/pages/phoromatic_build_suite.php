<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2015 - 2022, Phoronix Media
	Copyright (C) 2015 - 2022, Michael Larabel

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

// One page builds both kinds of suite (Benchy 0.10.0, catalog suites CS1): an engine switch at the top, locked once the draft holds a test. The Phoronix half keeps its fields and its
// handler (the form posts suite_title, suite_version, test_add[] ... and the same suite-definition.xml is written); the native half posts to its own handler below, which takes native refs only.

class phoromatic_build_suite implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Build Custom Test Suite';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	// JSON for a script element: no text from an index or a report can close it
	public static function json($data)
	{
		return json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
	}
	// The native engine's offer in the shape the page's script reads
	protected static function native_items($account_id, $offer)
	{
		$items = array();
		foreach($offer['catalog'] as $ref => $c)
		{
			$versions = array();
			foreach($c['versions'] as $v => $info)
			{
				$versions[$v] = array('plat' => $info['platforms'], 'opts' => self::options($info['options']), 'install' => $info['install'], 'elevated' => $info['elevated'], 'min' => $info['min_engine']);
			}
			$labels = phoromatic_catalog_sched::labels($account_id, $ref, $c['order'][0]);
			$newest = $c['versions'][$c['order'][0]];
			$items[] = array('ref' => $ref, 'title' => $c['title'], 'src' => $c['free'] ? 'free' : 'nonfree', 'label' => $labels['known'] ? $labels['tier'] : '', 'desc' => $c['description'], 'ver' => $c['order'][0], 'order' => $c['order'],
				'versions' => $versions, 'plat' => $newest['platforms'], 'install' => $newest['install'], 'elevated' => $newest['elevated'], 'admin' => $c['admin'], 'block' => $c['block'], 'opts' => self::options($newest['options']),
				'cat' => $c['cat'], 'tags' => $c['tags'], 'len' => $c['len']);
		}
		foreach($offer['reported'] as $ref => $t)
		{
			$names = array_slice($t['systems'], 0, 3);
			$items[] = array('ref' => $ref, 'title' => $t['title'], 'src' => 'builtin', 'label' => '', 'desc' => $t['description'], 'ver' => null, 'order' => array(), 'versions' => new stdClass(), 'plat' => $t['platforms'], 'install' => null, 'elevated' => false, 'admin' => $t['admin'],
				'block' => $t['block'], 'opts' => self::options($t['options']), 'cat' => $t['cat'], 'tags' => $t['tags'], 'len' => $t['len'],
				'reported' => implode(', ', $names) . (count($t['systems']) > 3 ? ' and ' . (count($t['systems']) - 3) . ' more' : ''));
		}
		return $items;
	}
	// An option list the page can draw: choice (a menu) and number or text (a field)
	protected static function options($list)
	{
		$out = array();
		foreach(is_array($list) ? $list : array() as $o)
		{
			if(!is_array($o) || !isset($o['key']) || !is_string($o['key']) || preg_match('/^[A-Za-z0-9_.-]{1,64}\z/', $o['key']) !== 1)
			{
				continue;
			}
			$choices = array();
			foreach(isset($o['choices']) && is_array($o['choices']) ? $o['choices'] : array() as $c)
			{
				if(is_array($c) && isset($c['key']))
				{
					$choices[] = array((string)$c['key'], phoromatic_catalog_sched::clean(isset($c['label']) ? $c['label'] : $c['key'], 120));
				}
			}
			$out[] = array('key' => $o['key'], 'label' => phoromatic_catalog_sched::clean(isset($o['label']) ? $o['label'] : $o['key'], 80), 'kind' => isset($o['kind']) && $o['kind'] === 'choice' ? 'choice' : 'text',
				'def' => isset($o['default']) && (is_string($o['default']) || is_int($o['default'])) ? (string)$o['default'] : '', 'choices' => $choices);
		}
		return $out;
	}
	// The Phoronix engine's offer: the server's local/ profiles ("Private repository") and OpenBenchmarking.org, with a title and description only where the index cache already has them
	// ?build_suite/<folder> of a Phoronix suite that exists: saving it under another version makes a new folder and is still an edit
	protected static function editing_pts_suite($path)
	{
		if(!isset($path[0]) || $path[0] === 'native' || ($folder = phoromatic_tenant_path::uri_segment($path[0], 255)) === false)
		{
			return false;
		}
		return is_file(phoromatic_server::phoromatic_account_suite_path($_SESSION['AccountID'], $folder) . '/suite-definition.xml');
	}
	protected static function pts_items()
	{
		$meta = array();
		foreach(pts_openbenchmarking::linked_repositories() as $repo)
		{
			$index = pts_openbenchmarking::read_repository_index($repo);
			foreach(isset($index['tests']) && is_array($index['tests']) ? $index['tests'] : array() as $id => $t)
			{
				$meta[$repo . '/' . $id] = array(isset($t['title']) && is_string($t['title']) ? $t['title'] : null, isset($t['description']) && is_string($t['description']) ? $t['description'] : '');
			}
		}
		$items = array();
		$dc = pts_client::download_cache_path();
		$dc_exists = is_file($dc . 'pts-download-cache.json');
		$cache_json = $dc_exists ? json_decode(file_get_contents($dc . 'pts-download-cache.json'), true) : null;
		$tests = array();
		foreach(pts_tests::local_tests() as $t)
		{
			$tests[$t] = 'private';
		}
		foreach(pts_openbenchmarking::available_tests(false, isset($_COOKIE['list_show_all_test_versions']) && $_COOKIE['list_show_all_test_versions']) as $t)
		{
			$tests[$t] = 'ob';
		}
		foreach($tests as $test => $src)
		{
			if(phoromatic_server::read_setting('show_local_tests_only'))
			{
				$cache_checked = false;
				if($dc_exists && $cache_json && isset($cache_json['phoronix-test-suite']['cached-tests']))
				{
					$cache_checked = true;
					if(!in_array($test, $cache_json['phoronix-test-suite']['cached-tests']))
					{
						continue;
					}
				}
				if(!$cache_checked && pts_test_install_request::test_files_available_on_local_system($test) == false)
				{
					continue;
				}
			}
			$base = preg_match('/^(.+)-[0-9][0-9.]*\z/', $test, $m) === 1 ? $m[1] : $test;
			$title = isset($meta[$base]) && $meta[$base][0] !== null ? phoromatic_catalog_sched::clean($meta[$base][0], 120) : $test;
			$items[] = array('ref' => (string)$test, 'title' => $title, 'src' => $src, 'desc' => isset($meta[$base]) ? phoromatic_catalog_sched::clean($meta[$base][1], 300) : '');
		}
		return $items;
	}
	// The Baseline mode fields as they were posted (strings, for the final check to post again and for the builder to show again after a refusal)
	protected static function loop_post()
	{
		$out = array();
		foreach(array('loop_on', 'loop_iterations', 'loop_restart', 'loop_settle_min', 'loop_cooldown_min') as $k)
		{
			if(isset($_POST[$k]) && is_string($_POST[$k]) && strlen($_POST[$k]) <= 8)
			{
				$out[$k] = $_POST[$k];
			}
		}
		return $out;
	}
	// What the Baseline mode box shows: array(on, iterations, restart, settle, cooldown) as text, from the posted form after a refusal or Back, else from the suite being edited, else the defaults
	protected static function loop_form($posted, $suite)
	{
		if($posted !== null)
		{
			return array('on' => isset($posted['loop_on']) && $posted['loop_on'] === '1', 'iterations' => isset($posted['loop_iterations']) ? $posted['loop_iterations'] : '', 'restart' => isset($posted['loop_restart']) && $posted['loop_restart'] === '1',
				'settle' => isset($posted['loop_settle_min']) ? $posted['loop_settle_min'] : '10', 'cooldown' => isset($posted['loop_cooldown_min']) ? $posted['loop_cooldown_min'] : '1');
		}
		$l = $suite === null ? null : phoromatic_native_suites::loop_of($suite);
		return $l === null ? array('on' => false, 'iterations' => '', 'restart' => false, 'settle' => '10', 'cooldown' => '1') :
			array('on' => true, 'iterations' => (string)$l['iterations'], 'restart' => (bool)$l['restart'], 'settle' => (string)$l['settle_min'], 'cooldown' => (string)$l['cooldown_min']);
	}
	// The Baseline mode box (design section 2): off by default, so a suite left alone works as before. Offered only where the server has the tables. The restarts tick is for account administrators (level 1) only.
	protected static function loop_box($f)
	{
		$h = function($t) { return phoromatic_ui::h($t); };
		$admin = phoromatic_catalog_sched::level_one();
		$restart = $f['restart'];
		$iterations = $f['iterations'] !== '' ? $f['iterations'] : '3';
		$o = '<div class="lp-box" id="lp-box"><label class="bx-check"><input type="checkbox" name="loop_on" value="1" id="lp-on"' . ($f['on'] ? ' checked="checked"' : '') . ' /> Baseline mode</label>' .
			'<p class="bx-help">Run the suite several times in a row to get numbers you can compare.</p><div class="lp-in" id="lp-in"' . ($f['on'] ? '' : ' hidden="hidden"') . '>' .
			'<div class="lp-row"><label for="lp-iter">Iterations</label><input type="text" inputmode="numeric" name="loop_iterations" id="lp-iter" value="' . $h($iterations) . '" size="3" maxlength="3" /><span>1 to 20</span></div>' .
			'<div class="lp-row"><label for="lp-cool">Cooldown between tests</label><input type="text" inputmode="numeric" name="loop_cooldown_min" id="lp-cool" value="' . $h($f['cooldown']) . '" size="3" maxlength="3" /><span>minutes</span></div>';
		if($admin || $restart)
		{
			$o .= '<div class="lp-restart"><label class="bx-check"><input type="checkbox" name="loop_restart" value="1" id="lp-restart"' . ($restart ? ' checked="checked"' : '') . ($admin ? '' : ' disabled="disabled"') . ' /> Restart before each iteration</label>' .
				($admin ? '' : '<p class="bx-help">Only an account administrator can change this.</p>') . '</div>' .
				'<div class="lp-in" id="lp-restarts"' . ($restart ? '' : ' hidden="hidden"') . '><div class="lp-row"><label for="lp-settle">Wait after a restart</label><input type="text" inputmode="numeric" name="loop_settle_min" id="lp-settle" value="' . $h($f['settle']) . '" size="3" maxlength="3" /><span>minutes</span></div>' .
				'<p class="bx-help">Windows is busy right after it starts, so the tests wait. 5 to 30 minutes. The wait starts again after an update of Benchy or a wake from sleep.</p>' .
				phoromatic_ui::message('warn', '<strong>This suite restarts PCs.</strong> It needs Windows. Each restart needs someone to sign in. A schedule can start it on a PC where Benchy may restart it.', '', null, false) . '</div>';
		}
		$o .= '<p class="bx-help" id="lp-by-hand"' . ($restart ? ' hidden="hidden"' : '') . '>Without restarts the runs go one after another. To compare, restart the PC by hand before each loop and run it the same way each time.</p>' .
			'<p class="bx-help">Stops after two failed iterations in a row, or after 24 hours.</p>' .
			'<p class="bx-help">With restarts, a schedule starts the loop at the PC. Without them, a schedule runs this suite once, like any other suite.</p></div></div>';
		return $o;
	}
	protected static function native_save($account_id)
	{
		// array(message html or null, error text or null, draft or null, final check or null)
		if(PHOROMATIC_USER_IS_VIEWER || !phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
		{
			return array(null, 'Nothing was saved: the form could not be verified (it may have been open too long, or came from another site). Build the suite again from this page.', null, null);
		}
		$members = phoromatic_native_suites::posted_members(isset($_POST['m']) ? $_POST['m'] : null);
		$suite_id = isset($_POST['ns_id']) && is_string($_POST['ns_id']) && ctype_digit($_POST['ns_id']) && strlen($_POST['ns_id']) <= 9 ? (int)$_POST['ns_id'] : null;
		$title = isset($_POST['ns_title']) && is_string($_POST['ns_title']) ? $_POST['ns_title'] : '';
		$description = isset($_POST['ns_description']) && is_string($_POST['ns_description']) ? $_POST['ns_description'] : '';
		$draft = array('id' => $suite_id, 'title' => $title, 'description' => $description, 'members' => array_map(function($m) { return array('ref' => $m['ref'], 'version' => $m['version'], 'opts' => (object)$m['options']); }, $members));
		if($suite_id !== null && phoromatic_native_suites::get($account_id, $suite_id) === null)
		{
			return array(null, 'No such suite; nothing was saved.', $draft, null);
		}
		// "Back" on the final check: the builder again, with the draft as it was
		if(isset($_POST['ns_back']))
		{
			return array(null, null, $draft, null);
		}
		// the Baseline mode box: a refusal (a number out of range) keeps the draft and says why; null is "off"
		list($loop_error, $loop) = phoromatic_loops::settings_from_form($_POST);
		if($loop_error !== null)
		{
			return array(null, $loop_error . ' Nothing was saved.', $draft, null);
		}
		$new_id = null;
		// the revision the person confirmed on the final check; the model refuses an administrator suite without it, and says so when that is all that was missing
		$confirm = isset($_POST['ns_confirm']) && is_string($_POST['ns_confirm']) && ctype_digit($_POST['ns_confirm']) && strlen($_POST['ns_confirm']) <= 9 ? (int)$_POST['ns_confirm'] : null;
		$needs = false;
		$e = phoromatic_native_suites::save($account_id, $suite_id, $title, $description, $members, phoromatic_native_admin::actor_of(), $new_id, $confirm, $needs, $loop);
		if($e !== null)
		{
			$final = $needs ? phoromatic_native_suites::final_check($account_id, $suite_id, $title, $description, $members) : null;
			return array(null, $final === null ? $e : null, $draft, $final === null ? null : array('kind' => 'save', 'check' => $final, 'members' => $members, 'id' => $suite_id, 'description' => $description, 'loop_post' => self::loop_post()));
		}
		return array('Saved &ldquo;' . htmlspecialchars(trim($title), ENT_QUOTES) . '&rdquo; with ' . count($members) . ' test' . (count($members) == 1 ? '' : 's') . '. Add it to a schedule from the schedule\'s Native Tests box.', null, null, null);
	}
	public static function render_page_process($PATH)
	{
		$account_id = $_SESSION['AccountID'];
		$native_message = null;
		$native_error = null;
		$draft = null;
		$final = null;
		$pts_notes = '';
		if(isset($_POST['native_suite_save']))
		{
			list($native_message, $native_error, $draft, $final) = self::native_save($account_id);
			if($native_message !== null)
			{
				phoromatic_add_activity_stream_event('suite', 'native', 'added');
			}
		}
		else if(isset($_POST['native_suite_update']) && !PHOROMATIC_USER_IS_VIEWER)
		{
			if(!phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
			{
				$native_error = 'Nothing was changed: the form could not be verified. Open the suite again from Local Suites.';
			}
			else
			{
				$only = isset($_POST['ns_member']) && is_string($_POST['ns_member']) && ctype_digit($_POST['ns_member']) ? (int)$_POST['ns_member'] : null;
				$update_id = isset($_POST['ns_id']) && is_string($_POST['ns_id']) && ctype_digit($_POST['ns_id']) && strlen($_POST['ns_id']) <= 9 ? (int)$_POST['ns_id'] : 0;
				$confirm = isset($_POST['ns_confirm']) && is_string($_POST['ns_confirm']) && ctype_digit($_POST['ns_confirm']) && strlen($_POST['ns_confirm']) <= 9 ? (int)$_POST['ns_confirm'] : null;
				$switch = isset($_POST['ns_switch']) && $_POST['ns_switch'] === '1' && $only !== null;
				list($e, $moved, $refused, $check) = phoromatic_native_suites::update($account_id, $update_id, $only, phoromatic_native_admin::actor_of(), $confirm, $switch);
				if($check !== null)
				{
					// a move of an administrator test: nothing was changed; the final check comes first
					$final = array('kind' => 'update', 'check' => $check, 'id' => $update_id, 'only' => $only, 'refused' => $refused, 'switch' => $switch, 'back' => isset($_POST['ns_back']) && is_string($_POST['ns_back']) ? $_POST['ns_back'] : '');
					$e = null;
				}
				else if($switch)
				{
					// the Switch to button: post/redirect/get, back to the page it was pressed on
					phoromatic_ui::flash($e === null && $moved > 0 ? 'ok' : 'error', $e !== null ? $e : ($moved > 0 ? 'Switched to the newest version of that series.' : 'Nothing was changed.' . (empty($refused) ? '' : ' ' . implode('; ', $refused) . '.')));
					$back = isset($_POST['ns_back']) && is_string($_POST['ns_back']) ? $_POST['ns_back'] : '';
					header('Location: ' . (preg_match('/^sched:([0-9]{1,9})\z/', $back, $bm) === 1 ? '?schedules/' . (int)$bm[1] : ($back === 'list' ? '?local_suites#native-' . $update_id : '?build_suite/native/' . $update_id)));
					return;
				}
				$native_error = $e;
				$native_message = $e === null ? ($moved > 0 ? 'Moved ' . $moved . ' test' . ($moved == 1 ? '' : 's') . ' to the newest version.' : 'Nothing could be moved.') : null;
				if(!empty($refused))
				{
					$native_message = ($native_message !== null ? $native_message . ' ' : '') . 'These stayed where they were: ' . htmlspecialchars(implode('; ', $refused));
				}
			}
		}
		else if(isset($_POST['suite_title']) && (PHOROMATIC_USER_IS_VIEWER || !phoromatic_private_repo_web::origin_ok() || !verify_submission_token()))
		{
			$pts_notes .= phoromatic_ui::message('error', 'Nothing was saved: the form could not be verified (it may have been open too long, or came from another site). Build the suite again from this page.', '', null, true);
		}
		else if(isset($_POST['suite_title']))
		{
			phoromatic_quit_if_invalid_input_found(array('suite_title', 'test_add', 'suite_version', 'suite_description'));
			$proceed = true;

			if(strlen($_POST['suite_title']) < 3 || pts_strings::keep_in_string($_POST['suite_title'], pts_strings::CHAR_LETTER | pts_strings::CHAR_NUMERIC | pts_strings::CHAR_DASH) != $_POST['suite_title'])
			{
				$pts_notes .= phoromatic_ui::message('error', 'Suite title must be at least three characters and contain just alpha-numeric characters and dashes allowed.', '', null, true);
				$proceed = false;
			}
			if(!isset($_POST['suite_version']) || empty($_POST['suite_version']) || !pts_strings::is_version($_POST['suite_version']))
			{
				$pts_notes .= phoromatic_ui::message('error', 'Suite version must be valid numeric version format X.Y.Z.', '', null, true);
				$proceed = false;
			}

			$tests = array();

			foreach($_POST['test_add'] as $i => $test_identifier)
			{
				$test_prefix = $_POST['test_prefix'][$i];
				$args = array();
				$args_name = array();

				foreach($_POST as $i => $v)
				{
					if(strpos($i, $test_prefix) !== false && substr($i, -9) != '_selected')
					{
						phoromatic_quit_if_invalid_input_found(array($i, $i . '_selected'));
						if(strpos($v, '||') !== false)
						{
							$opts = explode('||', $v);
							$a = array();
							$d = array();
							foreach($opts as $opt)
							{
								$t = explode('::', $opt);
								$a[] = $t[1];
								$d[] = $t[0];
							}
							$args[] = $a;
							$args_name[] = $d;
						}
						else
						{
							$args[] = array($v);
							$args_name[] = array($_POST[$i . '_selected']);
						}
					}
				}

				$test_args = array();
				$test_args_description = array();
				pts_test_run_options::compute_all_combinations($test_args, null, $args, 0);
				pts_test_run_options::compute_all_combinations($test_args_description, null, $args_name, 0, ' - ');

				foreach(array_keys($test_args) as $i)
				{
					$tests[] = array('test' => $test_identifier, 'description' => $test_args_description[$i], 'args' => $test_args[$i]);
				}
			}

			if(count($tests) < 1)
			{
				$pts_notes .= phoromatic_ui::message('error', 'You must add at least one test to the suite.', '', null, true);
				$proceed = false;
			}

			if($proceed)
			{
				$new_suite = new pts_test_suite();
				$version_bump = 0;

			//	do
			//	{
					//$suite_version = '1.' . $version_bump . '.0';
					$suite_version = $_POST['suite_version'];
					$suite_id = $new_suite->clean_save_name_string($_POST['suite_title']) . '-' . $suite_version;
					$suite_folder = phoromatic_tenant_path::segment($suite_id, 255);
					if($suite_folder === false)
					{
						$pts_notes .= phoromatic_ui::message('error', 'The suite title and version cannot be used as a folder name.', '', null, true);
						$proceed = false;
					}
					else
					{
						$suite_dir = phoromatic_server::phoromatic_account_suite_path($_SESSION['AccountID'], $suite_folder);
				//		$version_bump++;
				//	}
				//	while(is_dir($suite_dir));
					$save_to = $suite_dir . '/suite-definition.xml';
					// The Phoronix engine is frozen: a suite that exists is still saved (a new version of it too), a new one only when the server offers it
					if(!phoromatic_server::pts_engine_offered() && phoromatic_native_suites::ready() && !is_file($save_to) && !self::editing_pts_suite($PATH))
					{
						$pts_notes .= phoromatic_ui::message('error', 'New Phoronix suites are no longer offered; nothing was saved. A server administrator can change that under Server settings.', '', null, true);
					}
					else
					{
					pts_file_io::mkdir($suite_dir);

					$new_suite->set_title($_POST['suite_title']);
					$new_suite->set_version($suite_version); // $suite_version
					$new_suite->set_maintainer($_SESSION['UserName']);
					$new_suite->set_suite_type('System');
					$new_suite->set_description($_POST['suite_description']);

					foreach($tests as $m)
					{
						$new_suite->add_to_suite($m['test'], $m['args'], $m['description']);
					}

					$new_suite->save_xml(null, $save_to);
					$pts_notes .= phoromatic_ui::message('ok', 'Saved As ' . phoromatic_ui::h($suite_id), '', null, true);
					phoromatic_add_activity_stream_event('suite', $suite_id, 'added');
					}
					}
			}
		}
		echo phoromatic_webui_header_logged_in();

		if($final !== null && !PHOROMATIC_USER_IS_VIEWER)
		{
			echo '<div class="bx-page">' . self::final_check_html($final) . '</div>';
			echo phoromatic_webui_footer();
			return;
		}
		if(PHOROMATIC_USER_IS_VIEWER)
		{
			echo phoromatic_webui_bare($pts_notes . '<div class="bx-pagehead"><div><h1 class="bx-title">Local suites</h1><p class="bx-lede">Find already created local test suites by your account/group via the <a href="/?local_suites">local suites</a> page.</p></div></div>');
			echo phoromatic_webui_footer();
			return;
		}

		// Which suite is open: ?build_suite/native/<SuiteID> is a native suite, ?build_suite/<folder> a Phoronix suite (a folder name always ends in -<version>, so it is never "native")
		$kind = 'native';
		$native_suite = null;
		$pts_file = null;
		if(isset($PATH[0]) && $PATH[0] === 'native' && isset($PATH[1]) && ctype_digit($PATH[1]) && strlen($PATH[1]) <= 9)
		{
			$native_suite = phoromatic_native_suites::get($account_id, (int)$PATH[1]);
		}
		else if(isset($PATH[0]) && $PATH[0] !== 'native' && ($suite_folder = phoromatic_tenant_path::uri_segment($PATH[0], 255)) !== false)
		{
			$f = phoromatic_server::phoromatic_account_suite_path($_SESSION['AccountID'], $suite_folder) . '/suite-definition.xml';
			if(is_file($f))
			{
				$pts_file = $f;
				$kind = 'pts';
			}
		}
		$suite = new pts_test_suite($pts_file);
		$native_ready = phoromatic_native_suites::ready();
		if(!$native_ready)
		{
			$kind = 'pts';
		}

		$pts_offered = !$native_ready || $pts_file !== null || phoromatic_server::pts_engine_offered();
		$offer = $native_ready ? phoromatic_native_suites::offer($account_id) : array('catalog' => array(), 'reported' => array(), 'has_catalog' => false);
		$data = array('kind' => $kind, 'nativeReady' => $native_ready, 'hasCatalog' => $offer['has_catalog'], 'native' => self::native_items($account_id, $offer), 'pts' => $pts_offered ? self::pts_items() : array(), 'taxonomy' => phoromatic_native_taxonomy::lists(), 'editing' => $native_suite !== null || $pts_file !== null,
			'draft' => null, 'confirmation' => null, 'error' => $native_error, 'saved' => $draft === null ? null : $native_message, 'updates' => array(), 'revision' => null, 'usedBy' => array());
		if($draft !== null)
		{
			$data['draft'] = $draft;
			$data['kind'] = 'native';
		}
		else if($native_suite !== null)
		{
			$members = array();
			foreach($native_suite['members'] as $i => $m)
			{
				$members[] = array('ref' => $m['Ref'], 'version' => $m['Version'], 'opts' => (object)(json_decode($m['OptionsJSON'], true) ?: array()));
				$st = phoromatic_native_suites::pin_state($account_id, $offer, $m);
				if(in_array($st['state'], array('superseded', 'withdrawn', 'dropped'), true))
				{
					$data['updates'][] = array('pos' => $i, 'state' => $st['state'], 'newest' => $st['newest'], 'switch' => $st['state'] === 'withdrawn' ? phoromatic_catalog_sched::switch_target($account_id, $m['Ref'], $m['Version']) : null, 'older' => $st['state'] === 'withdrawn' && ($sw = phoromatic_catalog_sched::switch_target($account_id, $m['Ref'], $m['Version'])) !== null && phoromatic_catalog_sched::compare($sw, $m['Version']) < 0, 'locked' => $st['state'] === 'withdrawn' && phoromatic_catalog_sched::is_admin_ref($account_id, $m['Ref']) && !phoromatic_catalog_sched::level_one(), 'why' => $st['why'] === null ? null : phoromatic_catalog_sched::clean($st['why']), 'ref' => $m['Ref'], 'version' => $m['Version']);
				}
			}
			$data['draft'] = array('id' => (int)$native_suite['SuiteID'], 'title' => $native_suite['Title'], 'description' => (string)$native_suite['Description'], 'members' => $members);
			$data['revision'] = (int)$native_suite['Revision'];
			$data['confirmation'] = phoromatic_native_suites::confirmation_text($account_id, $native_suite);
			$data['usedBy'] = array_values(phoromatic_native_suites::used_by($account_id, (int)$native_suite['SuiteID']));
		}
		$data['ptsOffered'] = $pts_offered;
		$data['catalogText'] = 'This server has no signed catalog yet. A server administrator imports it on the Test catalog page.';
		$data['updateToken'] = isset($_SESSION['Token']) && is_string($_SESSION['Token']) ? $_SESSION['Token'] : '';
		$data['action'] = $_SERVER['REQUEST_URI'];

		$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="/?tests">Tests</a><a href="/?local_suites">Local suites</a><span aria-current="page">Build a suite</span></nav>';
		$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">Build a suite</h1><p class="bx-lede">A suite is a set of tests with their settings, saved under one name so a schedule can run them together. Find tests below, add them, then set each one\'s version and options under <strong>This suite</strong>.</p></div></div>' . $pts_notes;
		if($native_message !== null && $draft === null)
		{
			$main .= phoromatic_ui::message('ok', $native_message, '', null, true);
		}
		// the Baseline mode box: what was posted when the builder comes back with a draft, else the suite being edited; none where the server has no loop tables
		$loop_box = $native_ready && phoromatic_loops::ready() ? self::loop_box(self::loop_form($draft !== null && isset($_POST['native_suite_save']) ? self::loop_post() : null, $native_suite)) : '';
		$main .= self::markup($suite, $native_ready, $loop_box, $pts_offered);
		$main .= '<script type="application/json" id="bs-data">' . self::json($data) . '</script>';
		$main .= '<script type="text/javascript">' . self::script() . '</script>';
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
	// The final check (ES-S2): shown before a suite with a test that needs administrator rights is saved, or before Update moves one. Nothing is written until the box is ticked and this form comes back.
	// $final is array(kind ('save' or 'update'), check (phoromatic_native_suites::final_check), and for a save the members, id and description of the draft, for an update the id, only and refused).
	protected static function final_check_html($final)
	{
		$h = function($t) { return htmlspecialchars((string)$t, ENT_QUOTES); };
		$check = $final['check'];
		$rights = array('elevated_run' => 'runs as administrator', 'machine_install' => 'installs for all users', 'both' => 'runs as administrator; installs for all users');
		$admin = array();
		$install = false;
		$rows = '';
		foreach($check['members'] as $m)
		{
			if($m['admin'] !== null)
			{
				$admin[] = $m;
				$install = $install || $m['admin'] !== 'elevated_run';
			}
			$notes = array();
			if(!$m['signed'])
			{
				// K5: a member the signed catalog doesn't hold runs as the person with no signature checked
				$notes[] = 'Reported by your systems, not in the signed catalog: no signature is checked' . ($m['admin'] === null ? '; it runs as the signed-in user.' : '.');
			}
			$rows .= '<tr><td>' . $h($m['title']) . '</td><td class="bx-trunc"><code>' . $h($m['ref'] . ($m['version'] !== null ? ' ' . $m['version'] : '')) . '</code>' . ($m['options_text'] !== '' ? '<br /><span class="bx-muted">' . $h($m['options_text']) . '</span>' : '') . '</td>' .
				'<td>' . ($m['admin'] !== null ? phoromatic_ui::pill('warn', $h($rights[$m['admin']]), false, true) : phoromatic_ui::pill('neutral', 'runs as the signed-in user', false, true)) . ($notes ? '<br /><span class="bx-note-warn">' . $h(implode(' ', $notes)) . '</span>' : '') . '</td></tr>';
		}
		$names = array_map(function($m) { return $m['title']; }, $admin);
		$list = count($names) <= 1 ? implode('', $names) : implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[count($names) - 1];
		$pins = array_map(function($m) { return $m['title'] . ($m['version'] !== null ? ' ' . $m['version'] : ''); }, $admin);
		$verb = count($names) == 1 ? 'runs' : 'run';
		// install-only members don't run as administrator: they install for all users
		$kinds = array_unique(array_map(function($m) { return $m['admin']; }, $admin));
		$install_only = $kinds === array('machine_install');
		$what = $install_only ? ($verb === 'runs' ? 'installs' : 'install') . ' for all users' : (in_array('machine_install', $kinds, true) && in_array('elevated_run', $kinds, true) ? 'need' . ($verb === 'runs' ? 's' : '') . ' administrator rights' : $verb . ' as administrator');
		$html = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="/?tests">Tests</a><a href="/?build_suite">Build a suite</a><span aria-current="page">Final check</span></nav>';
		$html .= '<section class="bx-confirm bx-confirm--wide" aria-labelledby="fc-h"><h1 class="bx-title" id="fc-h">' . ($final['kind'] === 'update' ? 'Update' : 'Save') . ' &ldquo;' . phoromatic_ui::title($check['title']) . '&rdquo;?</h1>';
		$html .= phoromatic_ui::message('warn', $h($list) . ' ' . $what . ' on every machine this suite is scheduled on.' . (count($admin) < count($check['members']) ? ' The other tests in the suite run as the signed-in user, as they do on their own.' : ''), 'Administrator test.', null, false);
		if(!empty($check['used']))
		{
			$html .= '<p>This suite is used by ' . $h(implode(', ', $check['used'])) . '; the change applies to all of them.</p>';
		}
		$html .= '<div class="bx-table-wrap" role="region" aria-label="Tests in this suite" tabindex="0"><table class="bx-table"><thead><tr><th>Test</th><th>Ref and version</th><th>Rights</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
		$html .= '<p>At each machine, someone has to accept ' . $h(implode(', ', $pins)) . ' once. At the desk, each run asks first and then shows one Windows prompt' . ($install ? ' (two the first time, while a test installs)' : '') . '. Unattended machines run it without asking.</p>';
		$html .= '<p>Only put tests you trust in a suite with an administrator test.</p>';
		$html .= '<form method="post" action="' . $h($_SERVER['REQUEST_URI']) . '" id="fc-form">' . write_token_in_form();
		if($final['kind'] === 'update')
		{
			$html .= '<input type="hidden" name="native_suite_update" value="1" /><input type="hidden" name="ns_id" value="' . (int)$final['id'] . '" />' . ($final['only'] !== null ? '<input type="hidden" name="ns_member" value="' . (int)$final['only'] . '" />' : '') .
				(!empty($final['switch']) ? '<input type="hidden" name="ns_switch" value="1" /><input type="hidden" name="ns_back" value="' . $h($final['back']) . '" />' : '');
			if(!empty($final['refused']))
			{
				$html .= '<p class="bx-muted-line">These stay where they are: ' . $h(implode('; ', $final['refused'])) . '</p>';
			}
		}
		else
		{
			$html .= '<input type="hidden" name="native_suite_save" value="1" />' . ($final['id'] !== null ? '<input type="hidden" name="ns_id" value="' . (int)$final['id'] . '" />' : '') .
				'<input type="hidden" name="ns_title" value="' . phoromatic_ui::title($check['title']) . '" /><input type="hidden" name="ns_description" value="' . $h($final['description']) . '" />';
			foreach(isset($final['loop_post']) && is_array($final['loop_post']) ? $final['loop_post'] : array() as $k => $v)
			{
				$html .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '" />';
			}
			foreach(array_values($final['members']) as $i => $m)
			{
				$html .= '<input type="hidden" name="m[' . $i . '][ref]" value="' . $h($m['ref']) . '" /><input type="hidden" name="m[' . $i . '][version]" value="' . $h($m['version'] === null ? '' : $m['version']) . '" />';
				foreach($m['options'] as $k => $v)
				{
					if(is_scalar($v))
					{
						$html .= '<input type="hidden" name="m[' . $i . '][opt][' . $h($k) . ']" value="' . $h($v) . '" />';
					}
				}
			}
		}
		$html .= '<p><label class="bx-check"><input type="checkbox" name="ns_confirm" value="' . (int)$check['revision'] . '" required="required" id="fc-confirm" /> <strong>' . ($install_only ? 'Install ' . $h($list) . ' for all users' : 'Run ' . $h($list) . ' with administrator rights') . ' inside this suite.</strong></label></p>';
		$html .= '<div class="bx-actions">' . ($final['kind'] === 'save' ? '<input type="submit" name="ns_back" value="Cancel" class="bx-btn" formnovalidate="formnovalidate" />' : '<a class="bx-btn" href="' . $h($_SERVER['REQUEST_URI']) . '">Cancel</a>') . '<input type="submit" value="' . ($final['kind'] === 'update' ? 'Update' : 'Save') . '" class="bx-btn bx-btn--primary" id="fc-save" aria-describedby="fc-hint" /><span class="bx-help" id="fc-hint">Tick the box to continue.</span></div>';
		// Save stays off until the box is ticked. Without script the button works and the box is still required; the server refuses a save without it either way.
		$html .= '</form><script type="text/javascript">(function(){var c=document.getElementById("fc-confirm"),b=document.getElementById("fc-save");if(!c||!b){return;}function s(){b.disabled=!c.checked;}c.addEventListener("change",s);s();})();</script></section>';
		return $html;
	}
	protected static function markup($suite, $native_ready, $loop_box = '', $pts_offered = true)
	{
		$h = function($t) { return htmlspecialchars((string)$t, ENT_QUOTES); };
		$pts_script = '';
		foreach($suite->get_contained_test_result_objects() as $obj)
		{
			$pts_script .= 'phoromatic_ajax_append_element("r_add_test_build_suite_details/&tp=' . rawurlencode($obj->test_profile->get_identifier()) . '&tpa=' . rawurlencode($obj->get_arguments_description()) . '", "test_details");' . PHP_EOL;
		}
		$html = '<div id="bs">';
		$html .= '<div class="bs-kind" role="group" aria-labelledby="bs-kind-label"><h3 id="bs-kind-label" class="bs-sr">Engine</h3><div class="bs-seg">' .
			'<input type="radio" name="bs_kind" id="bs-kind-native" value="native"' . ($native_ready ? '' : ' disabled="disabled"') . ' /><label for="bs-kind-native">Native engine</label>' .
			'<input type="radio" name="bs_kind" id="bs-kind-pts" value="pts"' . ($pts_offered ? '' : ' style="display: none;" disabled="disabled"') . ' /><label for="bs-kind-pts"' . ($pts_offered ? '' : ' style="display: none;"') . '>Phoronix engine</label></div>' .
			'<p class="bs-kind-text" id="bs-kind-text"></p><p class="bs-kind-lock" id="bs-kind-lock" hidden="hidden"></p></div>';
		$html .= '<div class="bs-layout"><section aria-labelledby="bs-find-h"><h2 id="bs-find-h" class="bs-sr">Find tests</h2>' .
			'<div class="bs-searchbar"><label for="bs-q" class="bs-sr">Search tests</label><input type="search" id="bs-q" placeholder="Search by name, ref, platform or what it measures" autocomplete="off" /></div>' .
			'<a class="bs-jump" id="bs-jump" href="#bs-suite-h">This suite</a><div class="bs-chips" id="bs-chips" role="group" aria-label="Sources to search"></div><div class="bs-facets" id="bs-facets" aria-label="Filters"></div><div id="bs-cross" class="bs-cross" hidden="hidden"></div><div id="bs-results" aria-live="polite"></div></section>';
		$html .= '<aside class="bs-suite" aria-labelledby="bs-suite-h"><div class="bs-suite-head"><h2 id="bs-suite-h">This suite</h2><span class="bs-tag" id="bs-suite-kind"></span></div>';
		// the native half: a form of its own, filled by the script when it is sent
		$html .= '<div id="bs-pane-native"><form action="' . $h($_SERVER['REQUEST_URI']) . '" method="post" id="bs-native-form">' . write_token_in_form() . '<input type="hidden" name="native_suite_save" value="1" /><div id="bs-native-fields"></div>' .
			'<fieldset class="bx-fieldset bs-fieldset"><legend>Suite details</legend><div class="bx-field"><label class="bx-label" for="bs-title">Title</label><input type="text" id="bs-title" maxlength="100" /></div><div class="bx-field"><label class="bx-label" for="bs-desc">Description <span class="bx-req">(optional)</span></label><textarea id="bs-desc" rows="2" maxlength="500"></textarea></div></fieldset>' .
			'<fieldset class="bx-fieldset bs-tests"><legend>Tests in this suite</legend><p class="bs-runs-on" id="bs-runs-on"></p><div id="bs-callouts"></div><div class="bs-members" id="bs-members"></div><div class="bs-suite-empty" id="bs-suite-empty" hidden="hidden">No tests yet. Use <strong>Add</strong> beside a test to put it here.</div></fieldset>' . $loop_box .
			'<div id="bs-save-msg"></div><div class="bs-save-row"><span class="bs-why" id="bs-why"></span><input type="submit" class="bs-btn bs-big" id="bs-save" value="Save suite" /></div></form><div id="bs-updates"></div></div>';
		// the Phoronix half: today's form and fields, unchanged
		$html .= '<div id="bs-pane-pts"><form action="' . $h($_SERVER['REQUEST_URI']) . '" name="build_suite" id="build_suite" method="post">' . write_token_in_form() . '
			<fieldset class="bx-fieldset bs-fieldset"><legend>Suite details</legend><div class="bx-field"><label class="bx-label" for="suite_title">Title</label><input type="text" name="suite_title" id="suite_title" value="' . $h($suite->get_title()) . '" /></div>
			<div class="bx-field"><label class="bx-label" for="suite_version">Suite version</label><input type="text" name="suite_version" id="suite_version" value="' . $h($suite->get_version() == null ? '1.0.0' : $suite->get_version()) . '" /></div>
			<div class="bx-field"><label class="bx-label" for="suite_description">Description</label><textarea name="suite_description" id="suite_description" cols="60" rows="2">' . $h($suite->get_description()) . '</textarea></div></fieldset>
			<fieldset class="bx-fieldset bs-tests"><legend>Tests in this suite</legend><p class="bs-runs-on" id="bs-runs-on-pts"></p>
			<div id="test_details"></div>
			<div class="bs-suite-empty" id="bs-pts-empty">No tests yet. Use <strong>Add</strong> beside a test to put it here.</div></fieldset>
			<div class="bs-small">' . phoromatic_ui::cookie_toggle('list_show_all_test_versions', 'Show all available test profile versions.') . '</div>
			<div class="bs-save-row"><input name="submit" value="' . ($suite->get_title() != null ? 'Edit' : 'Create') . ' Suite" type="submit" class="bs-btn bs-big" /></div></form>
			<script type="text/javascript">' . $pts_script . '</script></div>';
		$html .= '</aside></div></div>';
		return $html;
	}
	protected static function script()
	{
		return <<<'JS'
(function () {
  "use strict";
  var D = JSON.parse(document.getElementById("bs-data").textContent);
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }
  var PNAME = { linux: "Linux", windows: "Windows", macos: "macOS" };
  function pname(p) { return PNAME[p] || p; }
  function pnames(a) { return a.map(pname); }
  function joinNames(a) { return a.length <= 1 ? (a[0] || "") : a.slice(0, -1).join(", ") + " and " + a[a.length - 1]; }
  function union(items) { var u = []; items.forEach(function (t) { t.plat.forEach(function (p) { if (u.indexOf(p) === -1) u.push(p); }); }); return u; }

  var NI = {}; D.native.forEach(function (t) { NI[t.ref] = t; });
  var PI = {}; D.pts.forEach(function (t) { PI[t.ref] = t; });

  var KIND_TEXT = {
    native: "Runs on systems with the Benchy native agent. Tests come from the signed catalog and from what your systems report. Add the suite to a schedule to run it; benchmark tickets don't run native suites yet.",
    pts: "Runs on systems with the Phoronix Test Suite engine, as suites always have. Tests come from your private repository and OpenBenchmarking.org."
  };
  function sources(kind) {
    if (kind === "native") {
      var out = [];
      [["free", "Free tests", false], ["nonfree", "Non-free tests", true]].forEach(function (g) {
        var items = D.native.filter(function (t) { return t.src === g[0]; });
        if (items.length) out.push({ id: g[0], chip: g[1], head: g[1], sub: "Signed catalog. " + joinNames(pnames(union(items))) + (g[2] ? "; you bring the license." : ".") });
      });
      if (D.native.some(function (t) { return t.src === "builtin"; })) out.push({ id: "builtin", chip: "Reported by your systems", head: "Other native tests", sub: "Built into the agent and reported by your systems. Not in this server's catalog, so each system runs its own version." });
      return out;
    }
    var o = [];
    if (D.pts.some(function (t) { return t.src === "private"; })) o.push({ id: "private", chip: "Private repository", head: "Private repository", sub: "Test profiles in this server's local folder." });
    o.push({ id: "ob", chip: "OpenBenchmarking", head: "OpenBenchmarking.org", sub: "Phoronix test profiles." });
    return o;
  }
  function items(kind) { return kind === "native" ? D.native : D.pts; }

  /* ---------- state ---------- */
  var S = { kind: D.kind === "pts" ? "pts" : "native", q: "", on: { free: true, nonfree: true, builtin: true, "private": true, ob: true }, members: [], refusal: null, id: null, uid: 0, f: { tag: {}, plat: {}, len: {}, admin: false } };
  var TAX = D.taxonomy || { cats: [], tagLabels: {} };
  var LENS = [["short", "Short", "up to 5 min"], ["medium", "Medium", "5 to 20 min"], ["long", "Long", "over 20 min"]];
  function tlabel(k) { return Object.prototype.hasOwnProperty.call(TAX.tagLabels, k) ? TAX.tagLabels[k] : k; }
  function clabel(k) { for (var i = 0; i < TAX.cats.length; i++) if (TAX.cats[i][0] === k) return TAX.cats[i][1]; return "Other"; }
  function picked(m) { return Object.keys(m).filter(function (k) { return m[k]; }); }
  // chips of one facet combine with OR, facets with AND; a test with no estimate matches no length chip (categories.md 6, 7)
  function facetOk(t) {
    if (S.kind !== "native") return true;
    var f = S.f, a = picked(f.tag), b = picked(f.plat), c = picked(f.len);
    if (a.length && !(t.tags || []).some(function (x) { return f.tag[x]; })) return false;
    if (b.length && !(t.plat || []).some(function (x) { return f.plat[x]; })) return false;
    if (c.length && !f.len[t.len]) return false;
    if (f.admin && !t.admin && !t.block && !t.install && !t.elevated) return false;
    return true;
  }
  function facetsOn() { var f = S.f; return picked(f.tag).length + picked(f.plat).length + picked(f.len).length > 0 || f.admin; }
  function defaults(opts) {
    var o = {};
    opts.forEach(function (x) { o[x.key] = x.def !== "" ? x.def : (x.kind === "choice" && x.choices.length ? x.choices[0][0] : ""); });
    return o;
  }
  function optsFor(t, version) {
    if (t.src === "builtin") return t.opts;
    var v = version || t.ver;
    return t.versions[v] ? t.versions[v].opts : t.opts;
  }
  function newMember(ref, version, opts) { return { id: ++S.uid, ref: ref, version: version, opts: opts, err: null }; }
  function addMember(t) { S.members.push(newMember(t.ref, t.ver, defaults(optsFor(t, t.ver)))); }
  if (D.draft && S.kind === "native") {
    S.id = D.draft.id;
    D.draft.members.forEach(function (m) {
      var o = {}; for (var k in m.opts) { if (Object.prototype.hasOwnProperty.call(m.opts, k)) o[k] = String(m.opts[k]); }
      S.members.push(newMember(m.ref, m.version, o));
    });
  }
  $("bs-title").value = D.draft ? D.draft.title : "";
  $("bs-desc").value = D.draft ? D.draft.description : "";

  function memPlat(m) {
    var t = NI[m.ref];
    if (!t) return ["linux", "windows", "macos"];
    if (t.src === "builtin") return t.plat;
    var v = m.version || t.ver;
    return t.versions[v] ? t.versions[v].plat : t.plat;
  }
  function suitePlat(members) {
    var set = null;
    members.forEach(function (m) { var p = memPlat(m); set = set === null ? p.slice() : set.filter(function (x) { return p.indexOf(x) !== -1; }); });
    return set === null ? ["linux", "windows", "macos"] : set;
  }
  function tryPlat(candidate, members, t) {
    // the suite's platforms with the candidate member set; "" when it works, else the refusal text
    var pl = suitePlat(members.concat([candidate]));
    if (pl.length) return "";
    var names = []; members.forEach(function (m) { var n = NI[m.ref] ? NI[m.ref].title : m.ref; if (names.indexOf(n) === -1) names.push(n); });
    var cur = suitePlat(members);
    return "<b>" + esc(t.title) + " can't " + (candidate.joining ? "join this suite" : "use that version") + ".</b> It runs on " + esc(joinNames(pnames(memPlat(candidate)))) + " only, and " + esc(joinNames(names.slice(0, 3))) + (names.length > 3 ? " and others" : "") +
      " run on " + esc(joinNames(pnames(cur))) + " only. A suite runs on one machine at a time, so it would run nowhere. Build a separate " + esc(pname(memPlat(candidate)[0])) + " suite for it; a schedule can hold both.";
  }

  /* ---------- search ---------- */
  function hay(t) {
    return [t.title, t.ref, t.desc || "", (t.plat || []).map(pname).join(" "), t.label || "", t.install ? "installs for all users " + t.install : "", t.elevated ? "runs as administrator" : "",
      t.src === "nonfree" ? "non-free nonfree" : "", t.src === "free" ? "free" : "", t.src === "builtin" ? "reported by your systems" : "", t.src === "private" ? "private repository" : "", t.src === "ob" ? "openbenchmarking" : "", t.cat ? clabel(t.cat) : "", (t.tags || []).map(tlabel).join(" ")].join(" ").toLowerCase();
  }
  function matches(t, q) {
    var words = q.toLowerCase().split(/\s+/).filter(Boolean);
    if (!words.length) return true;
    var h = hay(t);
    return words.every(function (w) { return h.indexOf(w) !== -1; });
  }
  function ptsCount() { return document.querySelectorAll("#test_details input[name='test_add[]']").length; }
  function locked() { return S.kind === "native" ? S.members.length > 0 : ptsCount() > 0; }
  function countIn(ref) { return S.members.filter(function (m) { return m.ref === ref; }).length; }

  /* ---------- rendering ---------- */
  function renderKind() {
    $("bs-kind-native").checked = S.kind === "native";
    $("bs-kind-pts").checked = S.kind === "pts";
    $("bs-kind-text").textContent = KIND_TEXT[S.kind];
    var lk = locked();
    if (D.nativeReady) { $("bs-kind-native").disabled = lk && S.kind !== "native"; }
    $("bs-kind-pts").disabled = D.ptsOffered ? lk && S.kind !== "pts" : true;
    var lock = $("bs-kind-lock");
    lock.hidden = !lk;
    if (lk) lock.textContent = S.kind === "native"
      ? "This suite has native tests, so it stays a native suite. Each engine runs only its own tests, so a suite can't hold both. Save this one, then start a new suite for Phoronix profiles."
      : "This suite has Phoronix profiles, so it stays a Phoronix suite. Each engine runs only its own tests, so a suite can't hold both. Save this one, then start a new suite for native tests.";
    var n = S.kind === "native" ? S.members.length : ptsCount();
    $("bs-jump").textContent = "Go to this suite (" + n + " test" + (n === 1 ? "" : "s") + ")";
    $("bs-suite-kind").textContent = S.kind === "native" ? "Native suite" : "Phoronix suite";
    $("bs-pane-native").hidden = S.kind !== "native";
    $("bs-pane-pts").hidden = S.kind !== "pts";
  }
  function renderChips() {
    $("bs-chips").innerHTML = sources(S.kind).map(function (s) {
      var n = items(S.kind).filter(function (t) { return t.src === s.id && matches(t, S.q) && facetOk(t); }).length;
      return '<button type="button" class="bs-chip" data-src="' + s.id + '" aria-pressed="' + (S.on[s.id] ? "true" : "false") + '">' + esc(s.chip) + '<span class="bs-n">' + n + "</span></button>";
    }).join("");
  }
  function renderFacets() {
    var box = $("bs-facets");
    if (S.kind !== "native") { box.innerHTML = ""; return; }
    var all = D.native, tags = [], plats = [], lens = {}, admin = false;
    all.forEach(function (t) {
      (t.tags || []).forEach(function (x) { if (tags.indexOf(x) === -1) tags.push(x); });
      (t.plat || []).forEach(function (x) { if (plats.indexOf(x) === -1) plats.push(x); });
      if (t.len) lens[t.len] = true;
      if (t.admin || t.block || t.install || t.elevated) admin = true;
    });
    tags.sort(function (a, b) { return tlabel(a).localeCompare(tlabel(b)); });
    function chip(kind, key, text, on, hint) {
      return '<button type="button" class="bs-chip" data-f="' + kind + '" data-k="' + esc(key) + '" aria-pressed="' + (on ? "true" : "false") + '"' + (hint ? ' title="' + esc(hint) + '"' : "") + ">" + esc(text) + "</button>";
    }
    var rows = [];
    if (tags.length) rows.push(["Tags", tags.map(function (x) { return chip("tag", x, tlabel(x), S.f.tag[x]); })]);
    if (plats.length > 1) rows.push(["Platform", plats.map(function (x) { return chip("plat", x, pname(x), S.f.plat[x]); })]);
    var ls = LENS.filter(function (l) { return lens[l[0]]; });
    if (ls.length) rows.push(["Run length", ls.map(function (l) { return chip("len", l[0], l[1], S.f.len[l[0]], l[2]); })]);
    if (admin) rows.push(["Rights", [chip("admin", "1", "Needs administrator", S.f.admin)]]);
    var html = rows.map(function (r) { return '<div class="bs-facet" role="group" aria-label="' + esc(r[0]) + '"><span class="bs-facet-name">' + esc(r[0]) + "</span>" + r[1].join("") + "</div>"; }).join("");
    if (rows.length && facetsOn()) html += '<p><button type="button" class="bs-btn bs-link" id="bs-clear-f">Clear filters</button></p>';
    box.innerHTML = html;
  }
  function rowHtml(t) {
    var tags = [];
    if (S.kind === "native") {
      var pl = t.plat || [];
      tags.push('<span class="bs-tag">' + esc(joinNames(pnames(pl))) + (pl.length === 1 ? " only" : "") + "</span>");
      if (t.ver) tags.push('<span class="bs-tag">' + esc(t.ver) + "</span>");
      (t.tags || []).forEach(function (x) { tags.push('<span class="bs-tag">' + esc(tlabel(x)) + "</span>"); });
      if (t.len) tags.push('<span class="bs-tag">' + esc(LENS.filter(function (l) { return l[0] === t.len; })[0][1]) + " run</span>");
      if (t.reported) tags.push('<span class="bs-tag">Reported by ' + esc(t.reported) + "</span>");
      if (t.install) tags.push('<span class="bs-tag bs-install">Installs ' + esc(t.install) + " for all users</span>");
      if (t.elevated) tags.push('<span class="bs-tag bs-admin">Runs as administrator</span>');
      if (t.admin && !t.elevated && !t.install) tags.push('<span class="bs-tag bs-admin">Needs administrator</span>');
    }
    var n = S.kind === "native" ? countIn(t.ref) : 0;
    var id = "bs-add-" + t.ref.replace(/[^a-z0-9]+/gi, "-");
    var act = '<div class="bs-row-act">' + (n ? '<span class="bs-insuite">In suite' + (n > 1 ? " &times;" + n : "") + "</span>" : "") +
      '<button type="button" class="bs-btn" id="' + id + '" data-add="' + esc(t.ref) + '"' + (t.block ? ' disabled="disabled" aria-describedby="' + id + '-why"' : "") + ">" + (n ? "Add again" : "Add") + "</button></div>";
    var extra = "";
    if (t.block) extra += '<p class="bs-reason" id="' + id + '-why"><b>Needs an account administrator.</b> ' + esc(t.block) + "</p>";
    if (S.refusal && S.refusal.ref === t.ref) extra += '<p class="bs-refuse" role="alert">' + S.refusal.html + "</p>";
    return '<div class="bs-row"><div class="bs-row-main"><div class="bs-row-title">' + esc(t.title) + " <code>" + esc(t.ref) + '</code></div>' + (t.desc ? '<p class="bs-row-desc">' + esc(t.desc) + "</p>" : "") +
      '<div class="bs-tags">' + tags.join("") + "</div></div>" + act + extra + "</div>";
  }
  function renderResults() {
    var html = "", shown = 0, srcs = sources(S.kind);
    if (S.kind === "native" && !D.hasCatalog) html += '<p class="bs-callout">' + esc(D.catalogText) + "</p>";
    if (S.kind === "native") {
      // by category in the fixed order, then Other; rows by title inside a group (categories.md 7)
      var live = D.native.filter(function (t) { return S.on[t.src] && matches(t, S.q) && facetOk(t); });
      var order = TAX.cats.map(function (c) { return c[0]; }).concat(["other"]);
      order.forEach(function (k) {
        var rows = live.filter(function (t) { return (t.cat || "other") === k; });
        if (!rows.length) return;
        rows.sort(function (a, b) { return a.title.toLowerCase() < b.title.toLowerCase() ? -1 : (a.title.toLowerCase() > b.title.toLowerCase() ? 1 : 0); });
        shown += rows.length;
        html += '<section class="bs-group"><div class="bs-group-head"><h2>' + esc(clabel(k)) + ' <span class="bs-muted">(' + rows.length + ')</span></h2></div>' + rows.map(rowHtml).join("") + "</section>";
      });
    } else srcs.forEach(function (s) {
      if (!S.on[s.id]) return;
      var rows = items(S.kind).filter(function (t) { return t.src === s.id && matches(t, S.q); });
      if (!rows.length) return;
      shown += rows.length;
      html += '<section class="bs-group"><div class="bs-group-head"><h2>' + esc(s.head) + ' <span class="bs-muted">(' + rows.length + ')</span></h2><span class="bs-muted">' + esc(s.sub) + '</span></div>' + rows.map(rowHtml).join("") + "</section>";
    });
    if (!shown) {
      var off = srcs.filter(function (s) { return !S.on[s.id]; }).map(function (s) { return { s: s, n: items(S.kind).filter(function (t) { return t.src === s.id && matches(t, S.q) && facetOk(t); }).length }; }).filter(function (x) { return x.n; });
      var anyOn = srcs.some(function (s) { return S.on[s.id]; });
      html += '<div class="bs-empty">';
      if (!srcs.length) html += "<p><strong>Nothing to add.</strong></p><p>There are no tests to offer here yet.</p>";
      else if (!anyOn) html += "<p><strong>Every source is turned off.</strong></p><p>Turn on a source above to see its tests.</p>";
      else if (S.kind === "native" && facetsOn() && !off.length) html += "<p><strong>No tests match the filters</strong>" + (S.q ? " and &ldquo;" + esc(S.q) + "&rdquo;" : "") + ' in the sources you picked.</p><p><button type="button" class="bs-btn bs-ghost" id="bs-clear-f2">Clear filters</button></p>';
      else {
        html += "<p><strong>No tests match" + (S.q ? " &ldquo;" + esc(S.q) + "&rdquo;" : "") + "</strong> in the sources you picked.</p>";
        if (off.length) html += "<p>" + off.map(function (x) { return x.n + " in " + esc(x.s.chip); }).join(", ") + ", which " + (off.length > 1 ? "are" : "is") + ' turned off. <button type="button" class="bs-btn bs-link" id="bs-all-src">Search every source</button></p>';
        else if (S.q) html += "<p>Try a shorter word, a test ref such as <code>benchy/x265</code>, or a platform such as <em>Windows</em>.</p>";
        if (S.q) html += '<p><button type="button" class="bs-btn bs-ghost" id="bs-clear-q">Clear the search</button></p>';
      }
      html += "</div>";
    }
    $("bs-results").innerHTML = html;
    var otherKind = S.kind === "native" ? "pts" : "native";
    var other = S.q.trim() ? items(otherKind).filter(function (t) { return matches(t, S.q); }) : [];
    var cross = $("bs-cross");
    cross.hidden = !other.length;
    if (other.length) {
      var names = other.slice(0, 3).map(function (t) { return "<code>" + esc(t.ref) + "</code>"; }).join(", ") + (other.length > 3 ? " and " + (other.length - 3) + " more" : "");
      var noun = otherKind === "native" ? "native test" : "Phoronix profile";
      cross.innerHTML = other.length + " " + noun + (other.length > 1 ? "s" : "") + " also match" + (other.length > 1 ? "" : "es") + ": " + names + ". " +
        (locked() || (otherKind === "native" && !D.nativeReady) ? "They go in a separate suite, because a suite runs on one engine." : '<button type="button" class="bs-btn bs-link" id="bs-switch">Build a ' + (otherKind === "native" ? "native" : "Phoronix") + " suite instead</button>");
    }
  }
  function memberErrors() {
    var errs = {}, seen = {};
    S.members.forEach(function (m, i) {
      var k = m.ref + "|" + JSON.stringify(m.opts, Object.keys(m.opts).sort());
      if (seen[k]) errs[m.id] = "Already in this suite with the same options (test " + seen[k] + "). A suite holds one version of each test setting, so change an option or remove one.";
      else seen[k] = i + 1;
    });
    return errs;
  }
  function stateOf(m) {
    for (var i = 0; i < D.updates.length; i++) if (D.updates[i].ref === m.ref && D.updates[i].version === m.version) return D.updates[i];
    return null;
  }
  function optControl(m, x, p) {
    var cur = m.opts[x.key] !== undefined ? m.opts[x.key] : "";
    if (x.kind === "choice" && x.choices.length) {
      return '<div><label for="' + p + "-" + esc(x.key) + '">' + esc(x.label) + '</label><select id="' + p + "-" + esc(x.key) + '" data-m="' + m.id + '" data-k="' + esc(x.key) + '">' +
        x.choices.map(function (c) { return '<option value="' + esc(c[0]) + '"' + (cur === c[0] ? " selected" : "") + ">" + esc(c[1]) + "</option>"; }).join("") + "</select></div>";
    }
    return '<div><label for="' + p + "-" + esc(x.key) + '">' + esc(x.label) + '</label><input type="text" maxlength="200" id="' + p + "-" + esc(x.key) + '" data-m="' + m.id + '" data-k="' + esc(x.key) + '" value="' + esc(cur) + '" /></div>';
  }
  function renderSuite() {
    if (S.kind !== "native") { renderPts(); return; }
    var errs = memberErrors(), box = $("bs-members");
    $("bs-suite-empty").hidden = S.members.length > 0;
    box.innerHTML = S.members.map(function (m, i) {
      var t = NI[m.ref] || { ref: m.ref, title: m.ref, src: "builtin", opts: [], versions: {}, order: [], ver: null, plat: [] }, p = "bs-m" + m.id, cfg = "", notes = [];
      if (t.src !== "builtin") {
        var vs = t.order.map(function (v, j) { return '<option value="' + esc(v) + '"' + (m.version === v ? " selected" : "") + ">" + esc(v) + (j === 0 ? " (newest, pinned)" : "") + (t.versions[v].min && t.versions[v].min !== "" ? "" : "") + "</option>"; }).join("");
        var gone = m.version && !t.versions[m.version] ? '<option value="' + esc(m.version) + '" selected disabled>' + esc(m.version) + " (not offered any more)</option>" : "";
        cfg += '<div><label for="' + p + '-ver">Version</label><select id="' + p + '-ver" data-m="' + m.id + '" data-k="__ver">' + gone + vs + '<option value=""' + (m.version ? "" : " selected") + ">Not pinned (each system runs its own newest)</option></select></div>";
        if (!m.version) notes.push("Not pinned: each system runs the newest version it has (now " + esc(t.ver) + " in the catalog). A new catalog release changes what this measures.");
        var st = stateOf(m);
        if (st && st.state === "withdrawn") notes.push('<span class="bs-m-err">' + esc(m.version) + " was withdrawn" + (st.why ? ": " + esc(st.why) : "") + ". Pick another version.</span>");
        else if (st && st.state === "dropped") notes.push('<span class="bs-m-err">' + esc(m.version) + " is no longer in this server's catalog. Pick another version.</span>");
        else if (m.version && t.versions[m.version] && t.ver !== m.version) notes.push(esc(t.ver) + " is available (this one stays at " + esc(m.version) + " until you update it).");
        if (m.version && t.versions[m.version] && t.versions[m.version].min && t.versions[m.version].min !== "0.6.0") notes.push("Needs engine " + esc(t.versions[m.version].min) + " or later; a system on an older engine holds the schedule.");
      } else cfg += '<div><span class="bs-muted">Version: each system runs its own</span></div>';
      var o = optsFor(t, m.version);
      o.forEach(function (x) { cfg += optControl(m, x, p); });
      if (!o.length) cfg += '<div><span class="bs-muted">No options</span></div>';
      var e = errs[m.id] || m.err;
      return '<div class="bs-member"><div class="bs-m-top"><span class="bs-m-num">' + (i + 1) + '</span><div class="bs-m-name"><strong>' + esc(t.title) + "</strong><code>" + esc(t.ref) + '</code></div><div class="bs-m-btns">' +
        '<button type="button" id="' + p + '-up" data-up="' + m.id + '" aria-label="Move ' + esc(t.title) + ' up"' + (i === 0 ? " disabled" : "") + ">Up</button>" +
        '<button type="button" id="' + p + '-rm" data-rm="' + m.id + '" aria-label="Remove ' + esc(t.title) + '">Remove</button></div></div><div class="bs-m-cfg">' + cfg + "</div>" +
        notes.map(function (n) { return '<p class="bs-m-note">' + n + "</p>"; }).join("") + (e ? '<p class="bs-m-err" role="alert">' + (errs[m.id] ? esc(e) : e) + "</p>" : "") + "</div>";
    }).join("");
    var ro = $("bs-runs-on");
    if (!S.members.length) ro.innerHTML = "";
    else ro.innerHTML = '<span class="bs-muted">Runs on:</span> <b>' + esc(joinNames(pnames(suitePlat(S.members)))) + '</b> <span class="bs-muted">systems with the native agent - ' + S.members.length + " test" + (S.members.length > 1 ? "s" : "") + "</span>";
    var why = "", title = $("bs-title").value.trim();
    if (!S.members.length) why = "Add at least one test.";
    else if (Object.keys(errs).length) why = "Fix the duplicate test first.";
    else if (!title) why = "Give the suite a title.";
    else if (!suitePlat(S.members).length) why = "These tests have no platform in common.";
    $("bs-save").disabled = !!why;
    $("bs-why").textContent = why;
    var html = "";
    if (D.error) html += '<p class="bs-callout bs-err" role="alert">' + esc(D.error) + "</p>";
    if (D.saved) html += '<p class="bs-callout bs-ok" role="status">' + D.saved + "</p>";
    if (D.revision) html += '<p class="bs-muted">Revision ' + D.revision + (D.usedBy.length ? ". Used by " + esc(D.usedBy.join(", ")) + "; a saved change applies to all of them." : ".") + (D.confirmation ? " " + esc(D.confirmation) : "") + "</p>";
    $("bs-save-msg").innerHTML = html;
    renderUpdates();
  }
  function renderUpdates() {
    var el = $("bs-updates");
    if (!D.updates.length || S.id === null) { el.innerHTML = ""; return; }
    var parts = ['<h3>Updates</h3><p class="bs-muted">Save your changes first; these act on the saved suite.</p>'], any = 0;
    D.updates.forEach(function (u) {
      var t = NI[u.ref], title = t ? t.title : u.ref;
      if (u.state === "superseded") {
        any++;
        parts.push('<form method="post" action="' + esc(D.action) + '" class="bs-upd"><input type="hidden" name="token_submit" value="' + esc(D.updateToken) + '" /><input type="hidden" name="native_suite_update" value="1" /><input type="hidden" name="ns_id" value="' + S.id + '" /><input type="hidden" name="ns_member" value="' + u.pos + '" />' +
          esc(title) + " " + esc(u.version) + ": " + esc(u.newest) + ' is available. <input type="submit" class="bs-btn" value="Update to ' + esc(u.newest) + '" /></form>');
      } else if (u.state === "withdrawn" && u.switch) {
        parts.push('<form method="post" action="' + esc(D.action) + '" class="bs-upd"><input type="hidden" name="token_submit" value="' + esc(D.updateToken) + '" /><input type="hidden" name="native_suite_update" value="1" /><input type="hidden" name="ns_switch" value="1" /><input type="hidden" name="ns_id" value="' + S.id + '" /><input type="hidden" name="ns_member" value="' + u.pos + '" />' +
          '<span class="bs-m-err">' + esc(title) + " " + esc(u.version) + " was withdrawn" + (u.why ? ": " + esc(u.why) : "") + '.</span> <input type="submit" class="bs-btn" value="Switch to ' + esc(u.switch) + (u.older ? " (older)" : "") + '"' + (u.locked ? " disabled" : "") + ' /></form>');
      } else parts.push("<p class=\"bs-m-err\">" + esc(title) + " " + esc(u.version) + (u.state === "withdrawn" ? " was withdrawn" + (u.why ? ": " + esc(u.why) : "") : " is no longer in this server's catalog") + ". Pick another version.</p>");
    });
    if (any > 1) parts.push('<form method="post" action="' + esc(D.action) + '"><input type="hidden" name="token_submit" value="' + esc(D.updateToken) + '" /><input type="hidden" name="native_suite_update" value="1" /><input type="hidden" name="ns_id" value="' + S.id + '" /><input type="submit" class="bs-btn bs-ghost" value="Update all" /></form>');
    el.innerHTML = parts.join("");
  }
  function renderPts() {
    var n = ptsCount();
    $("bs-pts-empty").hidden = n > 0;
    $("bs-runs-on-pts").innerHTML = n ? '<span class="bs-muted">Runs on:</span> <b>systems with the Phoronix engine</b>' : "";
  }
  function render() { renderKind(); renderChips(); renderFacets(); renderResults(); renderSuite(); }

  /* ---------- actions ---------- */
  function tryAdd(ref) {
    if (S.kind === "pts") {
      phoromatic_ajax_append_element("r_add_test_build_suite_details/&tp=" + encodeURIComponent(ref), "test_details");
      return;
    }
    var t = NI[ref];
    D.saved = null; D.error = null;
    if (!t || t.block) return;
    var cand = newMember(t.ref, t.ver, defaults(optsFor(t, t.ver))); cand.joining = true; S.uid--;
    if (S.members.length) {
      var bad = tryPlat(cand, S.members, t);
      if (bad) { S.refusal = { ref: ref, html: bad }; render(); return; }
    }
    S.refusal = null;
    addMember(t);
    render();
  }
  function setKind(k) {
    if (k === S.kind) return;
    if (locked() || (k === "native" && !D.nativeReady)) { renderKind(); return; }
    S.kind = k; S.refusal = null; D.saved = null;
    render();
  }
  document.addEventListener("click", function (e) {
    var b = e.target.closest ? e.target.closest("#bs button") : null;
    if (!b) return;
    if (b.dataset.add) { tryAdd(b.dataset.add); return; }
    if (b.dataset.src) { S.on[b.dataset.src] = !S.on[b.dataset.src]; renderChips(); renderResults(); return; }
    if (b.dataset.f) {
      if (b.dataset.f === "admin") S.f.admin = !S.f.admin; else S.f[b.dataset.f][b.dataset.k] = !S.f[b.dataset.f][b.dataset.k];
      renderChips(); renderFacets(); renderResults(); return;
    }
    if (b.id === "bs-clear-f" || b.id === "bs-clear-f2") { S.f = { tag: {}, plat: {}, len: {}, admin: false }; renderChips(); renderFacets(); renderResults(); return; }
    if (b.dataset.rm) {
      var i = S.members.findIndex(function (m) { return m.id === +b.dataset.rm; });
      S.members.splice(i, 1); S.refusal = null; D.saved = null; render();
      var next = S.members[Math.min(i, S.members.length - 1)], f = $(next ? "bs-m" + next.id + "-rm" : "bs-q"); if (f) f.focus();
      return;
    }
    if (b.dataset.up) {
      var j = S.members.findIndex(function (m) { return m.id === +b.dataset.up; });
      if (j > 0) { var x = S.members[j]; S.members[j] = S.members[j - 1]; S.members[j - 1] = x; }
      render(); var u = $("bs-m" + b.dataset.up + "-up"); if (u && !u.disabled) u.focus(); else { var r = $("bs-m" + b.dataset.up + "-rm"); if (r) r.focus(); }
      return;
    }
    if (b.id === "bs-clear-q") { S.q = ""; $("bs-q").value = ""; render(); $("bs-q").focus(); return; }
    if (b.id === "bs-all-src") { sources(S.kind).forEach(function (s) { S.on[s.id] = true; }); render(); return; }
    if (b.id === "bs-switch") { setKind(S.kind === "native" ? "pts" : "native"); return; }
  });
  document.addEventListener("change", function (e) {
    var el = e.target;
    if (el.name === "bs_kind") { setKind(el.value); return; }
    if (el.dataset && el.dataset.m) {
      var m = S.members.filter(function (x) { return x.id === +el.dataset.m; })[0], t = NI[m.ref];
      D.saved = null; D.error = null; m.err = null;
      if (el.dataset.k === "__ver") {
        var nv = el.value === "" ? null : el.value;
        var cand = { id: m.id, ref: m.ref, version: nv, opts: m.opts };
        var others = S.members.filter(function (x) { return x !== m; });
        var bad = others.length ? tryPlat(cand, others, t) : "";
        if (bad) m.err = bad;
        else {
          var o = optsFor(t, nv), kept = {}, d = defaults(o), reset = [];
          o.forEach(function (x) {
            var ok = m.opts[x.key] !== undefined && (x.kind !== "choice" || x.choices.some(function (c) { return c[0] === m.opts[x.key]; }));
            kept[x.key] = ok ? m.opts[x.key] : d[x.key]; if (!ok) reset.push(x.label);
          });
          m.version = nv; m.opts = kept;
          if (reset.length) m.err = null;
        }
      } else m.opts[el.dataset.k] = el.value;
      var id = el.id; renderSuite(); var again = $(id); if (again) again.focus();
    }
  });
  document.addEventListener("input", function (e) {
    var el = e.target;
    if (el.id === "bs-q") { S.q = el.value; S.refusal = null; renderChips(); renderResults(); return; }
    if (el.id === "bs-title") { D.saved = null; D.error = null; renderSuite(); return; }
    if (el.dataset && el.dataset.m && el.tagName === "INPUT") {
      var m = S.members.filter(function (x) { return x.id === +el.dataset.m; })[0];
      m.opts[el.dataset.k] = el.value; D.saved = null; renderSuiteKeepFocus(el.id);
    }
  });
  function renderSuiteKeepFocus(id) {
    var el = $(id), pos = el ? el.selectionStart : 0;
    renderSuite(); var again = $(id); if (again) { again.focus(); try { again.setSelectionRange(pos, pos); } catch (x) { } }
  }
  $("bs-native-form").addEventListener("submit", function (e) {
    if ($("bs-save").disabled) { e.preventDefault(); return; }
    var box = $("bs-native-fields"); box.innerHTML = "";
    function hid(name, value) { var i = document.createElement("input"); i.type = "hidden"; i.name = name; i.value = value; box.appendChild(i); }
    if (S.id !== null) hid("ns_id", String(S.id));
    hid("ns_title", $("bs-title").value.trim());
    hid("ns_description", $("bs-desc").value);
    S.members.forEach(function (m, i) {
      hid("m[" + i + "][ref]", m.ref);
      hid("m[" + i + "][version]", m.version || "");
      Object.keys(m.opts).forEach(function (k) { hid("m[" + i + "][opt][" + k + "]", m.opts[k]); });
    });
  });
  var lpOn = $("lp-on");
  if (lpOn) {
    var lpRestart = $("lp-restart");
    function lpShow() {
      $("lp-in").hidden = !lpOn.checked;
      var r = !!lpRestart && lpRestart.checked;
      if ($("lp-restarts")) $("lp-restarts").hidden = !r;
      $("lp-by-hand").hidden = r;
    }
    lpOn.addEventListener("change", lpShow);
    if (lpRestart) lpRestart.addEventListener("change", lpShow);
  }
  var pd = $("test_details");
  if (window.MutationObserver) new MutationObserver(function () { renderKind(); renderChips(); renderResults(); renderPts(); }).observe(pd, { childList: true, subtree: true });
  $("bs-pane-pts").addEventListener("submit", function (e) {
    var t = $("suite_title").value;
    if (!ptsCount() || !/^[A-Za-z0-9-]{3,}$/.test(t)) {
      e.preventDefault();
      alert(!ptsCount() ? "You must add at least one test to the suite." : "Suite title must be at least three characters and contain just letters, numbers and dashes.");
    }
  });
  render();
})();
JS;
	}
}

?>
