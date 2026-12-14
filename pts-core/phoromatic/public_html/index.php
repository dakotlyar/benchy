<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2013 - 2018, Phoronix Media
	Copyright (C) 2013 - 2018, Michael Larabel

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

include('../phoromatic_functions.php');
// (a content hash, so a changed byte busts the cache; the result viewer embed reads this too)
define('CSS_RESULT_VIEWER_PATH', phoromatic_asset_url('phoromatic.css'));
phoromatic_init_web_page_setup();
pts_network::client_startup();

interface pts_webui_interface
{
	public static function preload($PATH);
	public static function page_title();
	public static function page_header();
	public static function render_page_process($PATH);
}

// Workaround for some web servers like Mongoose with currently broken REQUEST_URI for our purposes, https://code.google.com/p/phpdesktop/issues/detail?id=137
if(strpos($_SERVER['REQUEST_URI'], '?') === false && isset($_SERVER['QUERY_STRING']))
{
	$_SERVER['REQUEST_URI'] .= '?' . $_SERVER['QUERY_STRING'];
}

$URI = substr($_SERVER['REQUEST_URI'], strpos($_SERVER['REQUEST_URI'], '?') + 1);
$PATH = explode('/', $URI);
$PAGE_REQUEST = str_replace('.', '', array_shift($PATH));
// ?tests takes its filters as query parameters ("?tests&cat=cpu"; "?tests=&q=x" from its search form)
if(preg_match('/^tests[&=]/', $PAGE_REQUEST))
{
	$PAGE_REQUEST = 'tests';
	$PATH = array();
}
if($PAGE_REQUEST == 'server_audit')
{
	// (the page class phoromatic_server_audit would be the audit table's own class)
	$PAGE_REQUEST = 'server_audit_log';
}

// Logging out is a POST from the Logout button with the session's token (a link or an image on another site cannot do it)
$logging_out = $PAGE_REQUEST == 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST' && phoromatic_private_repo_web::origin_ok() && (verify_submission_token() || empty($_SESSION['Token']));
$GLOBALS['phoromatic_logged_out'] = $logging_out;
if($logging_out || (isset($_SESSION['AccountID']) && $_SESSION['CoreVersionOnSignOn'] != PTS_CORE_VERSION))
{
	unset($_SESSION['UserName']);
	unset($_SESSION['AccountID']);
	session_destroy();
}

if(!isset($_SESSION['UserName']) || !isset($_SESSION['AccountID']) || trim($_SESSION['UserName']) == null || trim($_SESSION['AccountID']) == null)
{
	// NOT LOGGED IN
	$PAGE_REQUEST = 'welcome';
}
else if(is_file('../pages/phoromatic_' . ($PAGE_REQUEST === 'loops' ? 'loops_page' : ($PAGE_REQUEST === 'compare' ? 'compare_page' : $PAGE_REQUEST)) . '.php'))
{
	$PAGE_REQUEST = $PAGE_REQUEST;
}
else
{
	$PAGE_REQUEST = 'main';
}

if(isset($_SESSION['AdminLevel']))
{
	// The root login reaches the server console too (its settings are on ?admin_config, so ?server_settings stays a server administrator's page)
	if($_SESSION['AdminLevel'] == -40 && (stripos($PAGE_REQUEST, 'admin') === false && stripos($PAGE_REQUEST, 'result') === false) && $PAGE_REQUEST != 'logout' && $PAGE_REQUEST != 'caches' && !in_array($PAGE_REQUEST, array('server_tenants', 'server_users', 'server_audit_log', 'r_server_action', 'r_server_update'), true))
	{
		$PAGE_REQUEST = 'admin';
	}
	else if($_SESSION['AdminLevel'] > 0 && stripos($PAGE_REQUEST, 'admin') !== false)
	{
		$PAGE_REQUEST = 'main';
	}
}

if(isset($_SESSION['AccountID']) && $_SESSION['AccountID'])
{
	phoromatic_tenant_context::set($_SESSION['AccountID']);
}

define('PAGE_REQUEST', $PAGE_REQUEST);
// the page "loops" is the class phoromatic_loops_page and "compare" is phoromatic_compare_page: phoromatic_loops and phoromatic_compare are the data classes of the same names
$page_class = 'phoromatic_' . (PAGE_REQUEST === 'loops' ? 'loops_page' : (PAGE_REQUEST === 'compare' ? 'compare_page' : PAGE_REQUEST));

pts_webui::websocket_setup_defines();
$page_class = pts_webui::load_web_interface($page_class, $PATH, '../pages/');

if(substr($PAGE_REQUEST, 0, 2) == 'r_' || isset($_GET['download']) || isset($_GET['export']))
{
	// RESOURCE
	phoromatic_server::prepare_database();
	$page_class::render_page_process($PATH);

	if(phoromatic_server::$db != null)
	{
		phoromatic_server::$db->close();
	}
	return;
}

// Every page buffers its output until it is done, so a handler can still send a header after the page frame has been written: the log-in page starts
// a new session id, and the forms redirect after saving (post/redirect/get). Resource, download and export requests returned above and are not buffered.
ob_start();

?>
<!DOCTYPE html>
<html>
<head>
<script src="<?php echo phoromatic_asset_url('phoromatic.js'); ?>" type="text/javascript"></script>
<title>Benchy <?php echo PTS_VERSION; ?> - Phoromatic - <?php echo $page_class::page_title(); ?></title>
<link href="<?php echo CSS_RESULT_VIEWER_PATH; ?>" rel="stylesheet" type="text/css" />
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="keywords" content="Benchy, open-source benchmarking, Linux benchmarking, Windows benchmarking, automated testing" />
<meta name="Description" content="Benchy Phoromatic, the local control server for Benchy." />
<link rel="icon" href="favicon.ico?v=<?php echo PTS_CORE_VERSION; ?>" sizes="any" />
<link rel="apple-touch-icon" href="apple-touch-icon.png?v=<?php echo PTS_CORE_VERSION; ?>" />
<?php

if(isset($_SESSION['UserID']) && isset($_SESSION['AccountID']) && ($feed_query = phoromatic_feed::query($_SESSION['UserID'], $_SESSION['AccountID'], $_SESSION['CreatedOn'])) !== '')
{
	echo '<link rel="alternate" type="application/rss+xml" title="RSS - Test Results" href="/rss.php?' . $feed_query . '" />';
}
?>
</head>
<body>
<?php

if(!extension_loaded('sqlite3'))
{
	echo '<p><strong>PHP SQLite3 support must first be enabled before accessing the Phoromatic server.</strong></p>';
}
else
{
	phoromatic_server::prepare_database();
	$page_class::render_page_process($PATH);
	phoromatic_server::close_database();
}
?></body>
</html>
