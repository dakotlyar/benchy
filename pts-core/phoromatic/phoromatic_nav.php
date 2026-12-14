<?php

/*
	Benchy
	phoromatic_nav.php: the one table behind the top bar, the page tabs and the Server row. Every item has its role test here, and the
	mapping from the requested page to the current section and tab. The nav only hides links: each page and r_* action keeps its own
	server-side check.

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

class phoromatic_nav
{
	// page => array(section, tab). A page without a tab belongs to its section with no tab current.
	protected static $page_map = array(
		'main' => array('main', null),
		'systems' => array('systems', 'systems'), 'dashboard' => array('systems', 'dashboard'), 'maintenance_table' => array('systems', 'maintenance_table'),
		'component_table' => array('systems', 'component_table'), 'system_claim' => array('systems', null),
		'benches' => array('benches', null),
		'tests' => array('tests', 'tests'), 'tests_classic' => array('tests', null), 'build_suite' => array('tests', 'build_suite'), 'local_suites' => array('tests', 'local_suites'),
		'private_repository' => array('tests', 'private_repository'), 'create_test' => array('tests', null),
		'testing' => array('testing', null), 'schedules' => array('testing', 'schedules'), 'sched' => array('testing', 'sched'), 'benchmark' => array('testing', 'benchmark'),
		'results' => array('results', 'results'), 'tracker' => array('results', 'tracker'), 'loops' => array('results', 'loops'), 'compare' => array('results', 'loops'), 'result' => array('results', null), 'logs' => array('results', null), 'search' => array('results', null),
		'settings' => array('account', 'settings'), 'users' => array('account', 'users'), 'account_activity' => array('account', 'account_activity'),
		'account_audit' => array('account', 'account_audit'), 'password' => array('account', 'password'), 'caches' => array('account', null));
	// page => Server row item
	protected static $server_map = array(
		'admin' => 'overview', 'admin_config' => 'settings', 'admin_data' => 'data', 'server_tenants' => 'tenants', 'server_users' => 'users',
		'server_audit_log' => 'audit', 'server_settings' => 'settings', 'server_catalog' => 'catalog');

	public static function section_and_tab($page)
	{
		return isset(self::$page_map[$page]) ? self::$page_map[$page] : array(null, null);
	}
	public static function server_current($page)
	{
		return isset(self::$server_map[$page]) ? self::$server_map[$page] : null;
	}
	public static function sections()
	{
		// The top bar for an account login (levels above 0): array of array(key, label, href, tabs) where a tab is array(key, label, href)
		$level = isset($_SESSION['AdminLevel']) ? (int)$_SESSION['AdminLevel'] : 0;
		if($level <= 0)
		{
			return array();
		}
		$viewer = defined('PHOROMATIC_USER_IS_VIEWER') && PHOROMATIC_USER_IS_VIEWER;
		$admin = $level >= 1 && $level <= 2;

		$systems = array(array('systems', 'Systems', '?systems'), array('dashboard', 'Dashboard', '?dashboard'), array('maintenance_table', 'Maintenance table', '?maintenance_table'), array('component_table', 'Component table', '?component_table'));

		$tests = array(array('tests', 'Tests', '?tests'));
		if(!$viewer)
		{
			$tests[] = array('build_suite', 'Build a suite', '?build_suite');
		}
		$tests[] = array('local_suites', 'Local suites', '?local_suites');
		if($admin)
		{
			// (the page re-checks the level against the database on every request; this only decides whether to show the link)
			$tests[] = array('private_repository', 'Private repository', '?private_repository');
		}

		$testing = array(array('schedules', 'Schedules', '?schedules'));
		if(!$viewer)
		{
			$testing[] = array('sched', 'Create a schedule', '?sched');
			$testing[] = array('benchmark', 'Run a benchmark', '?benchmark');
		}

		$results = array(array('results', 'Results', '?results'), array('loops', 'Loops', '?loops'), array('tracker', 'Tracker', '?tracker'));
		if(isset($_SESSION['UserID']) && isset($_SESSION['AccountID']) && isset($_SESSION['CreatedOn']) && ($feed = phoromatic_feed::query($_SESSION['UserID'], $_SESSION['AccountID'], $_SESSION['CreatedOn'])) !== '')
		{
			$results[] = array('feed', 'Results feed', '/rss.php?' . $feed);
		}

		$account = array(array('settings', 'Settings', '?settings'));
		if($level < 4)
		{
			$account[] = array('users', 'Users', '?users');
		}
		$account[] = array('account_activity', 'Activity', '?account_activity');
		if($admin && is_file(dirname(__FILE__) . '/pages/phoromatic_account_audit.php'))
		{
			$account[] = array('account_audit', 'Audit log', '?account_audit');
		}
		$account[] = array('password', 'Password', '?password');

		return array(
			array('main', 'Main', '?main', array()),
			array('systems', 'Systems', '?systems', $systems),
			array('benches', 'Benches', '?benches', array()),
			array('tests', 'Tests', '?tests', $tests),
			array('testing', 'Testing', '?schedules', $testing),
			array('results', 'Results', '?results', $results),
			array('account', 'Account', '?settings', $account));
	}
	public static function server_items()
	{
		// The Server row for server administrators (any level) and the root login; array of array(key, label, href). Empty for everyone else.
		if(!phoromatic_auth::is_server_admin())
		{
			return array();
		}
		if(isset($_SESSION['AdminLevel']) && $_SESSION['AdminLevel'] == -40)
		{
			return array(array('overview', 'Overview', '?admin'), array('settings', 'Server settings', '?admin_config'), array('catalog', 'Test catalog', '?admin_config#test-catalog'),
				array('tenants', 'Accounts', '?server_tenants'), array('users', 'Server users', '?server_users'), array('audit', 'Server audit', '?server_audit'), array('data', 'Data tools', '?admin_data'));
		}
		return array(array('tenants', 'Accounts', '?server_tenants'), array('settings', 'Server settings', '?server_settings'), array('catalog', 'Test catalog', '?server_catalog'),
			array('users', 'Server users', '?server_users'), array('audit', 'Server audit', '?server_audit'));
	}
	public static function server_health()
	{
		// The health line: array(tone, html). Cheap, already-known facts only: the version, the served engine from the stored state (a JSON read, no signature check),
		// whether HTTPS is on and whether the storage folder is fine. Everything that goes in is escaped here.
		$h = 'Benchy ' . phoromatic_ui::h(PTS_VERSION) . (PTS_RELEASE_LABEL != '' ? ' (' . phoromatic_ui::h(PTS_RELEASE_LABEL) . ')' : '');
		$tone = 'good';
		$catalog = isset($_SESSION['AdminLevel']) && $_SESSION['AdminLevel'] == -40 ? '?admin_config#test-catalog' : '?server_catalog';
		try
		{
			$state = phoromatic_engine_store::state();
			$h .= ' &middot; ' . ($state === null ? 'no engine served' : 'engine ' . phoromatic_ui::h($state['version']));
		}
		catch(Throwable $e)
		{
			$tone = 'warn';
			$h .= ' &middot; <a href="' . $catalog . '">engine store damaged</a>';
		}
		try
		{
			$h .= ' &middot; HTTPS ' . (phoromatic_tls::is_on() ? 'on' : 'off');
		}
		catch(Throwable $e)
		{
			$tone = $tone === 'bad' ? $tone : 'warn';
			$h .= ' &middot; HTTPS unknown';
		}
		try
		{
			if(phoromatic_server::storage_problem() !== null)
			{
				$tone = 'bad';
				$h .= ' &middot; storage problem';
			}
		}
		catch(Throwable $e)
		{
		}
		return array($tone, $h);
	}
}

?>
