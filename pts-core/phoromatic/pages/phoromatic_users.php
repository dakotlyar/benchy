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

class phoromatic_users implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Users';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	protected static function remove_member($user_id)
	{
		// A Group Administrator ends one membership of this account (the user, and their other accounts, stay). One transaction with its row in the account's audit.
		$member = null;
		foreach(phoromatic_memberships::members($_SESSION['AccountID']) as $candidate)
		{
			if((string)$candidate['UserID'] === (string)$user_id)
			{
				$member = $candidate;
			}
		}
		if(!$member || $member['AdminLevel'] == 1)
		{
			return phoromatic_ui::message('error', 'That user cannot be removed here; nothing was changed.', 'Error:', null, true);
		}
		if($member['IsHome'])
		{
			return phoromatic_ui::message('error', 'This is ' . htmlspecialchars((string)$member['UserName']) . '\'s own account, so a server administrator has to take them out of it; nothing was changed.', 'Error:', null, true);
		}
		$label = htmlspecialchars((string)$member['UserName']);
		if(@phoromatic_server::$db->exec('BEGIN IMMEDIATE') === false)
		{
			return phoromatic_ui::message('error', $label . ' was not removed: the database is busy. Please try again.', 'Error:', null, true);
		}
		if(!phoromatic_admin_audit::record($_SESSION['AccountID'], 'user', isset($_SESSION['UserName']) ? $_SESSION['UserName'] : '?', 'member_removed', array('actor_detail' => 'UserID ' . (isset($_SESSION['UserID']) ? $_SESSION['UserID'] : '?'),
			'subject_type' => 'user', 'subject_id' => $user_id, 'subject_label' => $member['UserName'], 'detail' => array('level' => (int)$member['AdminLevel']))))
		{
			$why = phoromatic_admin_audit::last_error();
			@phoromatic_server::$db->exec('ROLLBACK');
			phoromatic_admin_audit::mirror_note('member_removed rolled back, nothing changed: ' . $why);
			return phoromatic_ui::message('error', $label . ' was not removed: the change could not be recorded in the audit log.', 'Error:', null, true);
		}
		if(!phoromatic_memberships::remove($user_id, $_SESSION['AccountID']) || @phoromatic_server::$db->exec('COMMIT') === false)
		{
			@phoromatic_server::$db->exec('ROLLBACK');
			phoromatic_admin_audit::mirror_note('member_removed rolled back, nothing changed: the membership could not be removed');
			return phoromatic_ui::message('error', $label . ' was not removed: the database refused the change.', 'Error:', null, true);
		}
		return phoromatic_ui::message('ok', '<strong>' . $label . ' was removed from this account.</strong>', '', null, true);
	}
	public static function render_page_process($PATH)
	{
		if($_SESSION['AdminLevel'] > 3)
		{
			echo phoromatic_error_page('Unauthorized Access', 'You aren\'t an account administrator!');
			return;
		}

		// Every form on this page needs the session's token and a same-origin request (0.9.13: the origin check is new here)
		$post_ok = $_SERVER['REQUEST_METHOD'] === 'POST' && verify_submission_token() && phoromatic_private_repo_web::origin_ok();
		$rejected = '';
		if($_SERVER['REQUEST_METHOD'] === 'POST' && !$post_ok && (isset($_POST['username']) || isset($_POST['update_user_levels'])))
		{
			$rejected = phoromatic_ui::message('warn', 'The form expired or was not submitted from this site; nothing was changed. Please try again.', 'Warning:', null, true);
		}
		if(isset($_POST['username']) && isset($_POST['password']) && isset($_POST['confirm_password']) && isset($_POST['email']) && $post_ok)
		{
			phoromatic_quit_if_invalid_input_found(array('username', 'email'));
			// REGISTER NEW USER
			if(strlen($_POST['username']) < 4 || strpos($_POST['username'], ' ') !== false)
			{
				phoromatic_error_page('Oops!', 'Please go back and ensure the supplied username is at least four characters long and contains no spaces.');
				return false;
			}
			if(phoromatic_accounts::reserved_user_name($_POST['username']))
			{
				phoromatic_error_page('Oops!', htmlspecialchars($_POST['username']) . ' is a reserved and common username that may be used for other purposes, please make a different selection.');
				return false;
			}
			if(strlen($_POST['password']) < 6)
			{
				phoromatic_error_page('Oops!', 'Please go back and ensure the supplied password is at least six characters long.');
				return false;
			}
			if($_POST['password'] != $_POST['confirm_password'])
			{
				phoromatic_error_page('Oops!', 'Please go back and ensure the supplied password matches the password confirmation.');
				return false;
			}
			if($_POST['email'] == null || filter_var($_POST['email'], FILTER_VALIDATE_EMAIL) == false)
			{
				phoromatic_error_page('Oops!', 'Please enter a valid email address.');
				return false;
			}

			$valid_user_name_chars = '1234567890-_.abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
			for($i = 0; $i < strlen($_POST['username']); $i++)
			{
				if(strpos($valid_user_name_chars, substr($_POST['username'], $i, 1)) === false)
				{
					phoromatic_error_page('Oops!', 'Please go back and ensure a valid user-name. The character <em>' . htmlspecialchars(substr($_POST['username'], $i, 1)) . '</em> is not allowed.');
					return false;
				}
			}

			$matching_users = phoromatic_server::$db->querySingle('SELECT UserName FROM phoromatic_users WHERE UserName = \'' . SQLite3::escapeString($_POST['username']) . '\'');
			if(!empty($matching_users))
			{
				phoromatic_error_page('Oops!', 'The user-name is already taken.');
				return false;
			}

			// Only the levels the form offers this user: 2 for a group administrator, 3 for an administrator and up, 10 for a power user and up
			$may_create = array(2 => $_SESSION['AdminLevel'] == 1, 3 => $_SESSION['AdminLevel'] <= 2, 10 => $_SESSION['AdminLevel'] <= 3);
			if(!isset($_POST['admin_level']) || !is_string($_POST['admin_level']) || !in_array($_POST['admin_level'], array('2', '3', '10'), true) || !$may_create[(int)$_POST['admin_level']])
			{
				phoromatic_error_page('Oops!', 'Invalid administration level.');
				return false;
			}

			$stmt = phoromatic_server::$db->prepare('SELECT Salt FROM phoromatic_accounts WHERE AccountID = :account_id');
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$result = $stmt->execute();
			$row = $result->fetchArray();
			$account_salt = $row['Salt'];
			$user_id = pts_strings::random_characters(4, true);
			$password_columns = phoromatic_passwords::columns_for($account_salt, $_POST['password']);


			// The audit row, the user and the user's settings row are one transaction: when the row (or its log line) cannot be written, or an
			// insert fails, nothing is created, a line in the audit log file says so, and the admin is told
			$actor_name = isset($_SESSION['UserName']) ? $_SESSION['UserName'] : '?';
			if(@phoromatic_server::$db->exec('BEGIN IMMEDIATE') === false)
			{
				phoromatic_error_page('Oops!', 'The database is busy; the user was not created. Please try again.');
				return false;
			}
			if(!phoromatic_admin_audit::record($_SESSION['AccountID'], 'user', $actor_name, 'user_created', array('actor_detail' => 'UserID ' . (isset($_SESSION['UserID']) ? $_SESSION['UserID'] : '?'),
				'subject_type' => 'user', 'subject_id' => $user_id, 'subject_label' => $_POST['username'], 'detail' => array('level' => (int)$_POST['admin_level']))))
			{
				$why = phoromatic_admin_audit::last_error();
				@phoromatic_server::$db->exec('ROLLBACK');
				phoromatic_admin_audit::mirror_note('user_created rolled back, nothing changed: ' . $why);
				phoromatic_error_page('Oops!', 'The user was not created: the change could not be recorded in the audit log (' . htmlspecialchars((string)$why) . ').');
				return false;
			}

			$stmt = phoromatic_server::$db->prepare('INSERT INTO phoromatic_users (UserID, AccountID, UserName, Email, Password, CreatedOn, LastIP, AdminLevel) VALUES (:user_id, :account_id, :user_name, :email, :password, :current_time, :last_ip, :admin_level)');
			$stmt->bindValue(':user_id', $user_id);
			$stmt->bindValue(':account_id', $_SESSION['AccountID']);
			$stmt->bindValue(':user_name', $_POST['username']);
			$stmt->bindValue(':email', $_POST['email']);
			$stmt->bindValue(':password', $password_columns['Password']);
			$stmt->bindValue(':last_ip', $_SERVER['REMOTE_ADDR']);
			$stmt->bindValue(':current_time', phoromatic_server::current_time());
			$stmt->bindValue(':admin_level', $_POST['admin_level']);
			$created = @$stmt->execute() !== false;

			if($created)
			{
				$created = phoromatic_passwords::store($user_id, $password_columns);
			}
			if($created)
			{
				$stmt = phoromatic_server::$db->prepare('INSERT INTO phoromatic_user_settings (UserID, AccountID) VALUES (:user_id, :account_id)');
				$stmt->bindValue(':user_id', $user_id);
				$stmt->bindValue(':account_id', $_SESSION['AccountID']);
				$created = @$stmt->execute() !== false;
			}
			if($created && phoromatic_memberships::ready())
			{
				// the user's membership in the account they are made in (their home): the level they work at here
				$created = phoromatic_memberships::add($user_id, $_SESSION['AccountID'], (int)$_POST['admin_level'], $actor_name);
			}
			if(!$created || @phoromatic_server::$db->exec('COMMIT') === false)
			{
				@phoromatic_server::$db->exec('ROLLBACK');
				phoromatic_admin_audit::mirror_note('user_created rolled back, nothing changed: the user could not be written');
				phoromatic_error_page('Oops!', 'The user was not created: the database refused the change.');
				return false;
			}

			pts_logger::add_to_log($_SERVER['REMOTE_ADDR'] . ' created a new account: ' . $user_id . ' - ' . $_SESSION['AccountID']);
			phoromatic_add_activity_stream_event('users', $_POST['username'], 'added');
		}
		$role_notice = '';
		if($_SESSION['AdminLevel'] == 1 && isset($_POST['update_user_levels']) && !isset($_POST['remove_member']) && $post_ok)
		{
			foreach(explode(',', $_POST['update_user_levels']) as $user_id)
			{
				if(isset($_POST['admin_level_' . $user_id]) && is_string($_POST['admin_level_' . $user_id]) && in_array($_POST['admin_level_' . $user_id], array('-1', '2', '3', '10'), true))
				{
					$member = null;
					foreach(phoromatic_memberships::members($_SESSION['AccountID']) as $candidate)
					{
						if((string)$candidate['UserID'] === (string)$user_id)
						{
							$member = $candidate;
						}
					}
					$old_level = $member ? $member['AdminLevel'] : null;
					$new_level = (int)$_POST['admin_level_' . $user_id];
					$user_name = $member ? $member['UserName'] : null;
					if($old_level === null || (int)$old_level === $new_level || (int)$old_level === 1)
					{
						continue;   // not a member of this account, no change, or a Group Administrator (only a server administrator changes one): nothing to write or to record
					}
					// Same pattern as the other audited changes: the transaction opens, the change is recorded, the level is changed, and only then
					// does it commit; when any step fails everything is rolled back, a line in the audit log file says so, and the level stays as it was
					$level_label = htmlspecialchars((string)$user_name);
					if(@phoromatic_server::$db->exec('BEGIN IMMEDIATE') === false)
					{
						$role_notice .= phoromatic_ui::message('error', 'The level change for ' . $level_label . ' was not made: the database is busy. Please try again.', 'Error:', null, true);
						continue;
					}
					if(!phoromatic_admin_audit::record($_SESSION['AccountID'], 'user', isset($_SESSION['UserName']) ? $_SESSION['UserName'] : '?', 'member_level_changed', array('actor_detail' => 'UserID ' . (isset($_SESSION['UserID']) ? $_SESSION['UserID'] : '?'),
						'subject_type' => 'user', 'subject_id' => $user_id, 'subject_label' => $user_name, 'detail' => array('before' => (int)$old_level, 'after' => $new_level))))
					{
						$why = phoromatic_admin_audit::last_error();
						@phoromatic_server::$db->exec('ROLLBACK');
						phoromatic_admin_audit::mirror_note('member_level_changed rolled back, nothing changed: ' . $why);
						$role_notice .= phoromatic_ui::message('error', 'The level change for ' . $level_label . ' could not be recorded in the audit log; it was not made.', 'Error:', null, true);
						continue;
					}
					if(!phoromatic_memberships::set_level($user_id, $_SESSION['AccountID'], $new_level) || @phoromatic_server::$db->exec('COMMIT') === false)
					{
						@phoromatic_server::$db->exec('ROLLBACK');
						phoromatic_admin_audit::mirror_note('member_level_changed rolled back, nothing changed: the level could not be written');
						$role_notice .= phoromatic_ui::message('error', 'The level change for ' . $level_label . ' was not made: the database refused the change.', 'Error:', null, true);
						continue;
					}
					if((int)$old_level !== (int)$_POST['admin_level_' . $user_id] && phoromatic_server_roles::has($user_id))
					{
						// A tenant level does not carry the server role either way, so say what a demotion or removal here leaves in place
						$role_notice .= phoromatic_ui::message('warn', '<strong>' . htmlspecialchars((string)$user_name) . ' is still a server administrator; this page does not change that. Revoke it on the server with: server-admin-revoke USERNAME</strong>', 'Warning:', null, true);
					}
				}
			}
		}

		if($_SESSION['AdminLevel'] == 1 && isset($_POST['remove_member']) && is_string($_POST['remove_member']) && $post_ok)
		{
			$role_notice .= self::remove_member($_POST['remove_member']);
		}
		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Users</h1><p class="bx-lede">People who can sign in to this account, and what each level can do.</p></div></div>' . $role_notice . $rejected . '
			<section class="bx-card" aria-labelledby="lv-h"><h2 class="bx-h2" id="lv-h">Levels</h2>
			<ul>
				<li><strong>Group Administrator (level 1):</strong> everything in the account, including changing other users\' levels. Usually the account\'s first user.</li>
				<li><strong>Administrator (level 2):</strong> like a Group Administrator, except changing levels and creating other Administrators.</li>
				<li><strong>Power User (level 3):</strong> runs the account day to day (systems, schedules, settings) and can add Viewers. Can run commands on the account\'s test machines, through schedule scripts (&quot;set context&quot;), system variables and test options. Can\'t delete or adopt systems, manage the private repository, bench tokens or native enrollment codes, or set the client update script (only Group Administrators and Administrators can).</li>
				<li><strong>Viewer (level 10):</strong> sees everything in the account and changes only their own notifications and password.</li>
			</ul>
			<p class="bx-muted"><strong>Server administrator</strong> is a role on the server, not a level here. Changing a level on this page doesn\'t add or remove it.</p></section>
			<section class="bx-card" aria-labelledby="au-h"><h2 class="bx-h2" id="au-h">All users</h2><form action="' . htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES) . '" name="edit_user" id="edit_user" method="post">
			<div class="bx-table-wrap" role="region" aria-labelledby="au-h" tabindex="0"><table class="bx-table"><thead><tr><th>User</th><th>Last used</th><th>Level</th></tr></thead><tbody>';

					$members = phoromatic_memberships::members($_SESSION['AccountID']);
					$user_ids = array();

					foreach($members as $row)
					{
						$level = phoromatic_memberships::level_name($row['AdminLevel']);
						$badges = ($row['ServerAdmin'] ? ' ' . phoromatic_ui::pill('info', 'server administrator', true) : '') . ($row['IsHome'] ? '' : ' ' . phoromatic_ui::pill('neutral', 'member from another account', true)) . ($row['DisabledOn'] !== null ? ' ' . phoromatic_ui::pill('warn', 'turned off on the server', true) : '');

						$main .= '<tr><td>' . htmlspecialchars((string)$row['UserName']) . $badges . '</td><td>Last used: ' . (empty($row['LastUsed']) ? 'Never' : date('j F Y H:i', strtotime($row['LastUsed']))) . '</td><td>';

						if($row['AdminLevel'] == 1 || $_SESSION['AdminLevel'] != 1)
							$main .= '<strong>' . $level . '</strong>';
						else
						{
							$main .= '<select name="admin_level_' . htmlspecialchars((string)$row['UserID'], ENT_QUOTES) . '" aria-label="Level of ' . htmlspecialchars((string)$row['UserName'], ENT_QUOTES) . '">';

							foreach(array(-1 => 'Disabled', 2 => 'Administrator', 3 => 'Power User', 10 => 'Viewer') as $level_id => $level_string)
							{
								$main .= '<option value="' . $level_id . '"' . ($row['AdminLevel'] == $level_id ? ' selected="selected"' : null) . '>' . $level_string . '</option>';
							}

							$main .= '</select>';
							array_push($user_ids, $row['UserID']);
							if(phoromatic_memberships::ready())
							{
								$main .= ' <button type="submit" name="remove_member" value="' . htmlspecialchars((string)$row['UserID'], ENT_QUOTES) . '" onclick="return confirm(\'Remove this user from the account? They keep their own login but lose access here, and only a server administrator can add them back.\');" class="bx-btn bx-btn--danger">Remove from account</button>';
							}
						}
						$main .= '</td></tr>';
					}

			$main .= '</tbody></table></div><input type="hidden" name="update_user_levels" value="' . implode(',', $user_ids) . '" />' . write_token_in_form() . '<p class="bx-act"><input name="submit" value="Update User Levels" type="submit" class="bx-btn bx-btn--primary" /></p></form></section>';

		$main .= '<section class="bx-card bx-narrow" aria-labelledby="add-h"><form action="' . htmlspecialchars($_SERVER['REQUEST_URI'], ENT_QUOTES) . '" name="add_user" id="add_user" method="post"><h2 class="bx-h2" id="add-h">Add a user</h2>' . write_token_in_form() . '
			<p>A new user signs in to this account and works with its systems, schedules and results at the level you pick. You can add users up to your own level: Group Administrators add Administrators, Power Users and Viewers; Administrators add Power Users and Viewers; Power Users add Viewers.</p>
			<div class="bx-field"><label class="bx-label" for="nu-name">User</label><input type="text" name="username" id="nu-name" /></div>
			<div class="bx-field"><label class="bx-label" for="nu-pw">Password</label><input type="password" name="password" id="nu-pw" /></div>
			<div class="bx-field"><label class="bx-label" for="nu-pw2">Confirm Password</label><input type="password" name="confirm_password" id="nu-pw2" /></div>
			<div class="bx-field"><label class="bx-label" for="nu-mail">Email</label><input type="text" name="email" id="nu-mail" /></div>
			<div class="bx-field"><label class="bx-label" for="nu-level">Administration Level</label><select name="admin_level" id="nu-level">';

		if($_SESSION['AdminLevel'] == 1)
			$main .= '<option value="2">Administrator</option>';

		if($_SESSION['AdminLevel'] <= 2)
			$main .= '<option value="3">Power User</option>';
		if($_SESSION['AdminLevel'] <= 3)
			$main .= '<option value="10">Viewer</option>';

		$main .= '
			</select></div>
			<p><input name="submit" value="Add user" type="submit" class="bx-btn bx-btn--primary" /></p>
			</form></section>';

		$main .= '<section class="bx-card" aria-labelledby="an-h"><h2 class="bx-h2" id="an-h">Account name</h2><p>This account\'s name, shown in the title of the Settings page, is set by a server administrator.</p></section>';

		echo phoromatic_webui_header_logged_in();
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
}

?>
