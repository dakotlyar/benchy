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

class phoromatic_sched implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Test Scheduling';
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
		if(PHOROMATIC_USER_IS_VIEWER)
		{
			// the form and its save are for people who can change schedules; a viewer reads them on ?schedules/<id>
			echo phoromatic_webui_header_logged_in();
			echo phoromatic_webui_bare('<div class="bx-pagehead"><div><h1 class="bx-title">Schedules</h1><p class="bx-lede">Your account can view schedules but can\'t change them. <a href="?schedules">See the schedules</a>.</p></div></div>');
			echo phoromatic_webui_footer();
			return;
		}

		$is_new = true;
		$e_schedule = array();
		$env_var_edit = array();
		if(!empty($PATH[0]) && is_numeric($PATH[0]))
		{
			$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_schedules WHERE AccountID = :account_id AND ScheduleID = :schedule_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':schedule_id', $PATH[0]);
			$result = $stmt->execute();
			$e_schedule = $result->fetchArray();
			if(!empty($e_schedule) && phoromatic_tickets::is_backing($e_schedule))
			{
				// a ticket's schedule is changed only on the ticket's page: neither the form nor its save
				echo phoromatic_webui_header_logged_in();
				echo '<div class="bx-page"><div class="bx-empty"><p>' . phoromatic_tickets::refusal($e_schedule) . '</p></div></div>';
				echo phoromatic_webui_footer();
				return;
			}

			if(!empty($e_schedule))
			{
				$is_new = false;
			}
			if(!empty($e_schedule['EnvironmentVariables']))
			{
				$env_var_edit = pts_env::phoromatic_only(pts_strings::parse_value_string_vars($e_schedule['EnvironmentVariables']));
			}
		}

		if(isset($_POST['schedule_title']) && !empty($_POST['schedule_title']) && (!phoromatic_private_repo_web::origin_ok() || !verify_submission_token()))
		{
			// Saving a schedule stores uploaded scripts, so it takes the session's token like every other change
			phoromatic_error_page('Nothing Was Saved', 'The form could not be verified (it may have been open too long, or came from another site). Open the schedule page again and save it from there.');
			return false;
		}
		if(isset($_POST['schedule_title']) && !empty($_POST['schedule_title']))
		{
			$title = phoromatic_catalog_sched::strip_unsafe(phoromatic_get_posted_var('schedule_title'));
			$description = phoromatic_get_posted_var('schedule_description');
			$pre_install_set_context = phoromatic_get_posted_var('pre_install_set_context');
			$post_install_set_context = phoromatic_get_posted_var('post_install_set_context');
			$pre_run_set_context = phoromatic_get_posted_var('pre_run_set_context');
			$post_run_set_context = phoromatic_get_posted_var('post_run_set_context');

			$system_all = phoromatic_get_posted_var('system_all');
			$run_target_systems = phoromatic_get_posted_var('run_on_systems', array());
			$run_target_groups = phoromatic_get_posted_var('run_on_groups', array());
			if(!is_array($run_target_systems)) $run_target_systems = array();
			if(!is_array($run_target_groups)) $run_target_groups = array();
			$run_target_systems = implode(',', phoromatic_system_admin::live_system_ids($_SESSION['AccountID'], $run_target_systems));
			$run_target_groups = implode(',', $run_target_groups);
			$run_priority = phoromatic_get_posted_var('run_priority');
			$run_priority = is_numeric($run_priority) && $run_priority >= 0 ? $run_priority : 100;

			$schedule_hour = phoromatic_get_posted_var('schedule_hour');
			$schedule_minute = phoromatic_get_posted_var('schedule_minute');
			$days_active = phoromatic_get_posted_var('days_active');

			$env_rejected = pts_env::rejected_posted_options('phoromatic');
			if(!empty($env_rejected))
			{
				phoromatic_error_page('Nothing Was Saved', 'A test option value cannot contain a semicolon (' . htmlspecialchars(implode(', ', $env_rejected)) . '). Go back, change it and save again.');
				return false;
			}
			$context_files = array('SetContextPreInstall' => 'pre_install_set_context', 'SetContextPostInstall' => 'post_install_set_context', 'SetContextPreRun' => 'pre_run_set_context', 'SetContextPostRun' => 'post_run_set_context');
			// A script already on the schedule stays unless a new file is uploaded or its "remove" box is ticked
			foreach($context_files as $i => $context)
			{
				$$context = $is_new ? null : $e_schedule[$i];
				if(isset($_POST['clear_' . $context]) && $_POST['clear_' . $context] == 'yes')
				{
					$$context = null;
				}
			}
			foreach($context_files as $context)
			{
				if($_FILES[$context]['error'] == 0 && $_FILES[$context]['size'] > 0)
				{
					$sha1_hash = sha1_file($_FILES[$context]['tmp_name']);

					if(!is_file(phoromatic_server::phoromatic_account_path($_SESSION['AccountID']) . 'context_' . $sha1_hash))
					{
						move_uploaded_file($_FILES[$context]['tmp_name'], phoromatic_server::phoromatic_account_path($_SESSION['AccountID']) . 'context_' . $sha1_hash);
					}

					$$context = $sha1_hash;
				}
			}

			// Need a unique schedule ID
			if($is_new)
			{
				do
				{
					$schedule_id = rand(10, 9999);
					$matching_schedules = phoromatic_server::$db->querySingle('SELECT ScheduleID FROM phoromatic_schedules WHERE AccountID = \'' . $_SESSION['AccountID'] . '\' AND ScheduleID = \'' . $schedule_id . '\'');
				}
				while(!empty($matching_schedules));

				// Need a unique public ID
				do
				{
					$public_key = pts_strings::random_characters(12, true);;
					$matching_schedules = phoromatic_server::$db->querySingle('SELECT ScheduleID FROM phoromatic_schedules WHERE AccountID = \'' . $_SESSION['AccountID'] . '\' AND PublicKey = \'' . $public_key . '\'');
				}
				while(!empty($matching_schedules));
			}
			else
			{
				$schedule_id = $e_schedule['ScheduleID'];
				$public_key = $e_schedule['PublicKey'];
			}

			$env_vars = array();

			foreach(pts_env::get_posted_options('phoromatic') as $ei => $ev)
			{
				array_push($env_vars, $ei . '=' . $ev);
			}
			$env_vars = implode(';', $env_vars);

			// A schedule that runs tests needing administrator rights: its systems and groups, its times and whether it is on are an account administrator's to change (E4.4 C4, 6.6
			// S3), and each change is audited before it is made. Saving also switches a schedule on, so saving a switched-off one counts as turning it on.
			if(!$is_new)
			{
				$gate = phoromatic_catalog_sched::gate($_SESSION['AccountID'], (int)$schedule_id);
				if(!empty($gate['tests']))
				{
					$set = function($v) { $a = array_values(array_filter(array_map('trim', explode(',', (string)$v)), 'strlen')); sort($a); return implode(',', $a); };
					$new_days = is_array($days_active) ? implode(',', $days_active) : (string)$days_active;
					$changes = array();
					foreach(array('systems' => array($e_schedule['RunTargetSystems'], $run_target_systems), 'groups' => array($e_schedule['RunTargetGroups'], $run_target_groups), 'days' => array($e_schedule['ActiveOn'], $new_days)) as $field => $pair)
					{
						if($set($pair[0]) !== $set($pair[1]))
						{
							$changes[$field] = array($set($pair[0]), $set($pair[1]));
						}
					}
					// the stored title may hold characters the posted one no longer has; only a different visible title is a rename
					if(phoromatic_catalog_sched::strip_unsafe($e_schedule['Title']) !== (string)$title)
					{
						$changes['title'] = array((string)$e_schedule['Title'], (string)$title);
					}
					if((string)$e_schedule['RunAt'] !== $schedule_hour . '.' . $schedule_minute)
					{
						$changes['time'] = array((string)$e_schedule['RunAt'], $schedule_hour . '.' . $schedule_minute);
					}
					if((int)$e_schedule['State'] != 1)
					{
						$changes['enabled'] = array('off', 'on');
					}
					if(!empty($changes) && !$gate['allowed'])
					{
						phoromatic_error_page('Nothing Was Saved', htmlspecialchars(phoromatic_native_admin::NEEDS_ADMIN) . ' Changing the name, the systems, the groups, the days or the time of this schedule, or switching it on again, is for an account administrator. Everything else on it can still be edited by saving it without those changes.');
						return false;
					}
					foreach($changes as $field => $pair)
					{
						if(!phoromatic_native_admin::admin_change_audit($_SESSION['AccountID'], (int)$schedule_id, $field, $pair[0], $pair[1], $gate['tests']))
						{
							phoromatic_error_page('Nothing Was Saved', 'The audit record of the change could not be written.');
							return false;
						}
					}
				}
			}

			// Add schedule
			$stmt = phoromatic_server::$db->prepare('INSERT OR REPLACE INTO phoromatic_schedules (AccountID, ScheduleID, Title, Description, State, ActiveOn, RunAt, SetContextPreInstall, SetContextPostInstall, SetContextPreRun, SetContextPostRun, LastModifiedBy, LastModifiedOn, PublicKey, RunTargetGroups, RunTargetSystems, RunPriority, EnvironmentVariables) VALUES (:account_id, :schedule_id, :title, :description, :state, :active_on, :run_at, :context_pre_install, :context_post_install, :context_pre_run, :context_post_run, :modified_by, :modified_on, :public_key, :run_target_groups, :run_target_systems, :run_priority, :environment_variables)');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':schedule_id', $schedule_id);
			$stmt->bindValue(':title', $title);
			$stmt->bindValue(':description', $description);
			$stmt->bindValue(':state', 1);
			$stmt->bindValue(':active_on', (is_array($days_active) ? implode(',', $days_active) : $days_active));
			$stmt->bindValue(':run_at', $schedule_hour . '.' . $schedule_minute);
			$stmt->bindValue(':context_pre_install', $pre_install_set_context);
			$stmt->bindValue(':context_post_install', $post_install_set_context);
			$stmt->bindValue(':context_pre_run', $pre_run_set_context);
			$stmt->bindValue(':context_post_run', $post_run_set_context);
			$stmt->bindValue(':modified_by', $_SESSION['UserName']);
			$stmt->bindValue(':modified_on', phoromatic_server::current_time());
			$stmt->bindValue(':public_key', $public_key);
			$stmt->bindValue(':run_target_groups', $run_target_groups);
			$stmt->bindValue(':run_target_systems', $run_target_systems);
			$stmt->bindValue(':run_priority', $run_priority);
			$stmt->bindValue(':environment_variables', $env_vars);
			$result = $stmt->execute();
			phoromatic_add_activity_stream_event('schedule', $schedule_id, ($is_new ? 'added' : 'modified'));

			if($result)
			{
				// post/redirect/get: the redirect works because index.php buffers the page, and a reload of the target cannot save the schedule again
				phoromatic_ui::flash('ok', $is_new ? 'Schedule created.' : 'Schedule saved.');
				header('Location: ?schedules/' . $schedule_id);
				return;
			}
		}

		// A level-2 user editing a schedule that runs tests needing administrator rights can't change its systems, groups, days or time (E4.4 C4, 6.6): those fields are
		// disabled and their current values are posted unchanged, so the rest can still be saved
		$lock = !$is_new && !phoromatic_catalog_sched::gate($_SESSION['AccountID'], (int)$e_schedule['ScheduleID'])['allowed'];
		$dis = $lock ? 'disabled="disabled" ' : '';
		echo phoromatic_webui_header_logged_in();
		$h = function($t) { return phoromatic_ui::h($t); };
		$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?schedules">Schedules</a><span aria-current="page">' . ($is_new ? 'Create a schedule' : 'Edit ' . phoromatic_ui::title($e_schedule['Title'])) . '</span></nav>';
		$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">' . ($is_new ? 'Create' : 'Edit') . ' A Schedule</h1><p class="bx-lede">A test schedule is used to facilitate automatically running a set of test(s) or suite(s) on either a routine timed basis or whenever triggered by an external script or process, e.g. Git/VCS commit, manually triggered, etc.</p></div></div>';

		if($lock)
		{
			$main .= phoromatic_ui::message('warn', phoromatic_ui::h(phoromatic_native_admin::NEEDS_ADMIN) . ' The name, systems, groups, days and time are shown as they are and can\'t be changed here.', '', null, false);
		}
		$main .= '<form action="' . $h($_SERVER['REQUEST_URI']) . '" name="add_test" id="add_test" method="post" enctype="multipart/form-data" onsubmit="return validate_schedule();" class="bx-form">' . write_token_in_form();
		$main .= '<section class="bx-card" aria-labelledby="f-name-h"><div class="bx-card__head"><h2 class="bx-h2" id="f-name-h">Name</h2></div>
		<div class="bx-field"><label for="f-title">Title <span class="bx-req">(required)</span></label>
		<input type="text" ' . $dis . 'name="schedule_title" value="' . (!$is_new ? phoromatic_ui::title($e_schedule['Title']) : null) . '" id="f-title" required="required" /></div>
		<div class="bx-field"><label for="schedule_description">Description</label>
		<textarea name="schedule_description" id="schedule_description" cols="50" rows="3">' . (!$is_new ? $h($e_schedule['Description']) : null) . '</textarea></div></section>';

		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID FROM phoromatic_systems WHERE AccountID = :account_id AND State >= 0 ORDER BY Title ASC');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$result = $stmt->execute();

		if(!$is_new)
		{
			$e_schedule['RunTargetSystems'] = explode(',', $e_schedule['RunTargetSystems']);
			$e_schedule['RunTargetGroups'] = explode(',', $e_schedule['RunTargetGroups']);
		}

		$main .= '<section class="bx-card" aria-labelledby="f-targets-h"><div class="bx-card__head"><h2 class="bx-h2" id="f-targets-h">System Targets</h2></div>';
		$have_targets = false;
		if($row = $result->fetchArray())
		{
			$have_targets = true;
			$main .= '<fieldset class="bx-fieldset"><legend>Systems</legend><div class="bx-checks">';
			do
			{
				$main .= '<label class="bx-check"><input type="checkbox" ' . $dis . 'name="run_on_systems[]" value="' . $h($row['SystemID']) . '" ' . (!$is_new && in_array($row['SystemID'], $e_schedule['RunTargetSystems']) ? 'checked="checked" ' : null) . '/> ' . $h($row['Title']) . '</label>';
			}
			while($row = $result->fetchArray());
			$main .= '</div></fieldset>';
		}

		$stmt = phoromatic_server::$db->prepare('SELECT GroupName FROM phoromatic_groups WHERE AccountID = :account_id ORDER BY GroupName ASC');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$result = $stmt->execute();

		if($row = $result->fetchArray())
		{
			$have_targets = true;
			$main .= '<fieldset class="bx-fieldset"><legend>Groups</legend><div class="bx-checks">';
			do
			{
				$main .= '<label class="bx-check"><input type="checkbox" ' . $dis . 'name="run_on_groups[]" value="' . $h($row['GroupName']) . '" ' . (!$is_new && in_array($row['GroupName'], $e_schedule['RunTargetGroups']) ? 'checked="checked" ' : null) . '/> ' . $h($row['GroupName']) . '</label>';
			}
			while($row = $result->fetchArray());
			$main .= '</div></fieldset>';
		}
		if(!$have_targets)
		{
			$main .= '<p class="bx-muted">There are no systems yet. <a href="?systems">Add a system</a> first, then come back to pick it.</p>';
		}
		$main .= '</section>';

		$main .= '<section class="bx-card" aria-labelledby="f-when-h"><div class="bx-card__head"><h2 class="bx-h2" id="f-when-h">When it runs</h2></div>
		<p class="bx-help">Time-based testing starts tests at a given time on a daily or weekly cycle. Leave the days empty to run it only by trigger or by hand.</p>
		<div class="bx-field"><label for="schedule_hour">Run time</label><select ' . $dis . 'name="schedule_hour" id="schedule_hour">';

		if(!$is_new)
		{
			$run_at = explode('.', $e_schedule['RunAt']);
			$days_active = !empty($e_schedule['ActiveOn']) ? explode(',', $e_schedule['ActiveOn']) : array();
		}

		for($i = 0; $i <= 23; $i++)
		{
			$i_f = (strlen($i) == 1 ? '0' . $i : $i);
			$main .= '<option value="' . $i_f . '"' . (!$is_new && $run_at[0] == $i ? 'selected="selected" ' : null) . '>' . $i_f . '</option>';
		}

		$main .= '</select> : <select ' . $dis . 'name="schedule_minute" id="schedule_minute" aria-label="Minute">';

		for($i = 0; $i < 60; $i += 10)
		{
			$i_f = (strlen($i) == 1 ? '0' . $i : $i);
			$main .= '<option value="' . $i_f . '"' . (!$is_new && $run_at[1] == $i ? 'selected="selected" ' : null) . '>' . $i_f . '</option>';
		}

		$main .= '</select></div><fieldset class="bx-fieldset"><legend>Active on</legend><div class="bx-checks">';
		$week = array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');
		foreach($week as $index => $day)
		{
			$main .= '<label class="bx-check"><input type="checkbox" ' . $dis . 'name="days_active[]" value="' . $index . '"' . (!$is_new && in_array($index, $days_active) ? ' checked="checked" ' : ' ') . '/> ' . $day . '</label>';
		}
		$main .= '</div></fieldset>
		<details class="bx-details"><summary>Trigger-based and one-time testing</summary>
		<p><strong>Trigger-based testing.</strong> To carry out trigger-based testing, you can simply have an external process/script trigger (&quot;ping&quot;) a specialized URL whenever an event occurs to commence a new round of testing. Once the test schedule exists there will be a specialized URL you can use for &quot;pinging&quot; where you can pass it a Git commit hash, SVN revision number, date, or other unique identifiers. This custom trigger is passed to any of the used context scripts for setting up the system in an appropriate state.</p>
		<p><strong>One-time / manual testing.</strong> If you wish to only run a set of tests once on a given system or to do so seldom with the same set of tests, simply proceed with creating the test schedule without setting any run time / active days. When going to the web page for this test schedule there will be a button to trigger the tests to run on all affected systems. One-time benchmarking can also be setup via the <a href="?benchmark">Run A Benchmark</a> page.</p></details></section>';

		$main .= '<section class="bx-card" aria-labelledby="f-prio-h"><div class="bx-card__head"><h2 class="bx-h2" id="f-prio-h">Run priority</h2></div>
		<p class="bx-help">The run priority is used for determining which tests to execute first should there be multiple test schedules set to run on a given system at the same time. Additionally, test schedules of low-priority will not attempt to power-on a system if needed for running the test, thus delaying its execution until the next time the system is otherwise online.</p>
		<div class="bx-field"><label for="run_priority">Priority</label><select name="run_priority" id="run_priority">';
		$prios = array(1 => 'Low Priority', 100 => 'Default Priority', 200 => 'High Priority');
		foreach($prios as $lvl => $lvl_str)
		{
			$main .= '<option value="' . $lvl . '"' . (((!$is_new && ($e_schedule['RunPriority'] == $lvl)) || $lvl == 100) ? 'selected="selected" ' : null) . '>' . $lvl_str . '</option>';
		}
		$main .= '</select></div></section>';

		$main .= '<section class="bx-card" aria-labelledby="f-ctx-h"><div class="bx-card__head"><h2 class="bx-h2" id="f-ctx-h">Context scripts <span class="bx-sub">(optional)</span></h2></div>';
		foreach(array('pre_install_set_context' => array('Pre-Install', 'SetContextPreInstall'), 'post_install_set_context' => array('Post-Install', 'SetContextPostInstall'), 'pre_run_set_context' => array('Pre-Run', 'SetContextPreRun'), 'post_run_set_context' => array('Post-Run', 'SetContextPostRun')) as $field => $ctx)
		{
			$main .= '<div class="bx-field"><label for="f-' . $field . '">' . $ctx[0] . ' set context script</label><input type="file" name="' . $field . '" id="f-' . $field . '" />' . (!$is_new && !empty($e_schedule[$ctx[1]]) ? ' <label class="bx-check"><input type="checkbox" name="clear_' . $field . '" value="yes" /> Remove the script now set (leave empty to keep it)</label>' : '') . '</div>';
		}
		$main .= '</section>';

		$main .= '<section class="bx-card">' . (empty($env_var_edit) ? '<details class="bx-details"><summary>Advanced options</summary><div id="env_var_options">' : '<h2 class="bx-h2">Advanced options</h2><div id="env_var_options">') . '<p>The advanced options require the Phoromatic clients be on the latest Benchy (10.8 or newer / Git). See the Benchy documentation for more information on these environment variables / advanced options.</p>' . pts_env::get_html_options('phoromatic', $env_var_edit) . '</div>' . (empty($env_var_edit) ? '</details>' : '') . '</section>';

		if($lock)
		{
			$main .= '<input type="hidden" name="schedule_title" value="' . phoromatic_ui::title($e_schedule['Title']) . '" />';
			foreach(array('run_on_systems' => $e_schedule['RunTargetSystems'], 'run_on_groups' => $e_schedule['RunTargetGroups'], 'days_active' => $days_active) as $name => $values)
			{
				foreach($values as $v)
				{
					if((string)$v !== '')
					{
						$main .= '<input type="hidden" name="' . $name . '[]" value="' . htmlspecialchars($v, ENT_QUOTES) . '" />';
					}
				}
			}
			$main .= '<input type="hidden" name="schedule_hour" value="' . htmlspecialchars($run_at[0], ENT_QUOTES) . '" /><input type="hidden" name="schedule_minute" value="' . htmlspecialchars($run_at[1], ENT_QUOTES) . '" />';
		}
		$main .= '<div class="bx-actions"><a class="bx-btn" href="' . ($is_new ? '?schedules' : '?schedules/' . (int)$e_schedule['ScheduleID']) . '">Cancel</a><input name="submit" value="' . ($is_new ? 'Create' : 'Edit') . ' Schedule" type="submit" class="bx-btn bx-btn--primary" onclick="return pts_rmm_validate_schedule();" /></div>
			</form>';
		echo '<div class="bx-page">' . $main . '</div>';
		echo phoromatic_webui_footer();
	}
}

?>
