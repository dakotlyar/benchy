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

class phoromatic_password implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Password Management';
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
		$updated = '';
		if(isset($_POST['register_password']) && isset($_POST['register_password_confirm']) && isset($_POST['old_password']))
		{
			// (the password belongs to the user, not to the account they are in: its salt is the one of their own, home, account)
			$stmt = phoromatic_server::$db->prepare('SELECT UserID, Password, AccountID' . phoromatic_passwords::select_columns() . ' FROM phoromatic_users WHERE UserID = :user_id');
			$stmt->bindValue(':user_id', (string)$_SESSION['UserID']);
			$result = $stmt->execute();
			$matching_user = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;

			if(!empty($matching_user))
			{
				$stmt = phoromatic_server::$db->prepare('SELECT Salt FROM phoromatic_accounts WHERE AccountID = :account_id');
				$stmt->bindValue(':account_id', (string)$matching_user['AccountID']);
				$result = $stmt->execute();
				$salt_row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
				$account_salt = $salt_row ? $salt_row['Salt'] : null;

				// the same check as the other prompts for your own password: audited, and the shared wrong-password limit applies
				$refused = phoromatic_auth::confirm_password((string)$_POST['old_password']);
				if($refused === null)
				{
					if(strlen($_POST['register_password']) < 6)
					{
						phoromatic_error_page('Oops!', 'Please go back and ensure the supplied password is at least six characters long.');
						return false;
					}
					if($_POST['register_password'] != $_POST['register_password_confirm'])
					{
						phoromatic_error_page('Oops!', 'Please go back and ensure the supplied password matches the password confirmation.');
						return false;
					}

					// the legacy hash and the modern one are written together or not at all
					$new_columns = phoromatic_passwords::columns_for($account_salt, $_POST['register_password']);
					$saved = @phoromatic_server::$db->exec('BEGIN IMMEDIATE') !== false;
					if($saved)
					{
						$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_users SET Password = :password WHERE UserID = :user_id AND AccountID = :account_id');
						$stmt->bindValue(':password', $new_columns['Password']);
						$stmt->bindValue(':user_id', (string)$_SESSION['UserID']);
						$stmt->bindValue(':account_id', (string)$matching_user['AccountID']);
						$saved = @$stmt->execute() !== false && phoromatic_passwords::store($_SESSION['UserID'], $new_columns) && @phoromatic_server::$db->exec('COMMIT') !== false;
						if(!$saved)
						{
							@phoromatic_server::$db->exec('ROLLBACK');
						}
					}
					if(!$saved)
					{
						phoromatic_error_page('Oops!', 'The password could not be changed (the database is busy or could not be written); nothing was changed. Please try again.');
						return false;
					}
					$updated = phoromatic_ui::message('ok', 'Your password was changed.', 'Password Updated!', null, true);
				}
				else
				{
					phoromatic_error_page('Oops!', htmlspecialchars($refused, ENT_QUOTES, 'UTF-8'));
					return false;
				}
			}
			else
			{
				phoromatic_error_page('Oops!', 'Problem fetching user information. Try again.');
				return false;
			}
		}

		echo phoromatic_webui_header_logged_in();
		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Change Password</h1><p class="bx-lede">Your password belongs to you, not to the account you are in.</p></div></div>' . $updated . '
		<section class="bx-card bx-narrow"><form name="reset_password" id="reset_password" action="?password" method="post" onsubmit="return phoromatic_password_reset(this);">
			<div class="bx-field"><label class="bx-label" for="pw-old">Password</label><input type="password" name="old_password" id="pw-old" /></div>
			<div class="bx-field"><label class="bx-label" for="pw-new">New Password</label><input type="password" name="register_password" id="pw-new" aria-describedby="pw-help" /></div>
			<div class="bx-field"><label class="bx-label" for="pw-new2">Confirm New Password</label><input type="password" name="register_password_confirm" id="pw-new2" /><p class="bx-help" id="pw-help">Passwords shall be at least six characters long.</p></div>
			<p><input type="submit" value="Change Password" class="bx-btn bx-btn--primary" /></p>
		</form></section>';

		try
		{
			$main .= phoromatic_sso_web::connect_block();   // (nothing more than a missing section if the SSO classes fail)
		}
		catch(Throwable $e)
		{
			pts_logger::add_to_log('company sign-in section stopped: ' . get_class($e));
		}
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
}

?>
