<?php

/*
	Benchy
	phoromatic_server_users.php: every user on the server, for server administrators (turn a user off or on, set a new password)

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

// Names, home accounts, the accounts each user belongs to and their state: no data of any account. Memberships are changed on an account's own page in the
// console. Setting a password here is what the root page's "Override User Password" form used to do (that form is gone from ?admin).

class phoromatic_server_users implements pts_webui_interface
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
	protected static function h($text)
	{
		return phoromatic_server_console::h($text);
	}
	protected static function sso_cell($links, $user_id, $hidden)
	{
		try
		{
			return phoromatic_sso_web::users_cell(isset($links[(string)$user_id]) ? $links[(string)$user_id] : null, $hidden);
		}
		catch(Throwable $e)
		{
			return '';
		}
	}
	public static function render_page_process($PATH)
	{
		if(!phoromatic_server_console::allowed())
		{
			phoromatic_server_console::refused_page('Users');
			return;
		}
		$main = phoromatic_server_console::nav('users') . phoromatic_server_console::take_flash();
		if(!phoromatic_memberships::ready())
		{
			$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">Users</h1></div></div>' . phoromatic_ui::message('info', self::h(phoromatic_server_roles::UNAVAILABLE), '', null, false);
		}
		else
		{
			$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">Users</h1><p class="bx-lede">Everyone who can sign in to this server. Turning a user off stops them signing in to any account, and ends a session they have at its next click. Setting a password asks for your own password, and also removes the user\'s company sign-in link, but a matching verified email at the provider links it again at their next company sign-in. Turn off is the way to stop someone signing in. Add a user to an account, or change what they can do there, on the account\'s page under Accounts.</p></div></div>';
			// The company sign-in column: only when company sign-in is on or a link exists, and a fault in the SSO classes only takes the column away
			$sso_links = array();
			$sso_column = false;
			try
			{
				$sso_links = phoromatic_sso::links();
				$sso_column = phoromatic_sso_web::users_column_wanted($sso_links);
			}
			catch(Throwable $e)
			{
				$sso_links = array();
				$sso_column = false;
			}
			$main .= '<section class="bx-card bx-card--flush" aria-labelledby="su-h"><h2 class="bx-vh" id="su-h">All users</h2><div class="bx-table-wrap" role="region" aria-labelledby="su-h" tabindex="0"><table class="bx-table"><tr><th>User</th><th>Own account</th><th>Belongs to</th><th>Last sign-in</th><th>State</th>' . ($sso_column ? '<th>Company sign-in</th>' : '') . '<th>Set a new password</th></tr>';
			foreach(phoromatic_server_members::listing() as $u)
			{
				$accounts = array();
				foreach(phoromatic_memberships::for_user($u['UserID']) as $m)
				{
					$accounts[] = self::h($m['Name']) . ' (' . self::h(phoromatic_memberships::level_name($m['Level'])) . ($m['State'] === 'active' ? '' : ', ' . self::h($m['State'])) . ')';
				}
				$hidden = '<input type="hidden" name="user_id" value="' . self::h($u['UserID']) . '" />';
				$own = phoromatic_tenant_admin::get($u['AccountID']);
				$main .= '<tr><td>' . self::h($u['UserName']) . ($u['ServerAdmin'] ? ' ' . phoromatic_ui::pill('info', 'server administrator', true) : '') . '</td><td>' . self::h($own ? phoromatic_tenant_admin::display_name($own) : $u['AccountID']) . '</td><td>' . (empty($accounts) ? 'No account' : implode('<br />', $accounts)) . '</td><td>' .
					self::h(empty($u['LastLogin']) ? 'Never' : phoromatic_server::user_friendly_timedate($u['LastLogin'])) . '</td><td>' .
					($u['DisabledOn'] !== null ? 'Turned off<br />' . phoromatic_server_console::form('user_enable', $hidden, 'Turn on') : 'On<br />' . phoromatic_server_console::form('user_disable', $hidden, 'Turn off')) . '</td><td>' .
					($sso_column ? self::sso_cell($sso_links, $u['UserID'], $hidden) . '</td><td>' : '') .
					phoromatic_server_console::form('user_password_reset', $hidden . '<input type="password" name="new_password" autocomplete="new-password" placeholder="New password" /><br /><input type="password" name="new_password_again" autocomplete="new-password" placeholder="Again" /><br /><input type="password" name="acting_password" autocomplete="current-password" placeholder="Your own password" />', 'Set password') . '</td></tr>';
			}
			$main .= '</table></div></section>';
		}
		echo phoromatic_webui_header_logged_in();
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
}

?>
