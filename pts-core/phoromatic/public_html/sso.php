<?php

/*
	Benchy
	sso.php: the one route of single sign-on (B6). Prints no HTML: every outcome is a redirect.

	GET /sso.php?start[&again]    starts a sign-in (anyone); already signed in goes to /?main
	GET /sso.php?code=..&state=.. or ?error=..&state=..    the browser coming back from the provider
	POST /sso.php action=connect | connect_confirm | connect_cancel | try    signed-in people only, with the CSRF token (in the POST body, never the address)
	and the same-origin check; Connect also needs the person's Benchy password. The answer is a redirect back to the Password page or the settings page.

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
phoromatic_init_web_page_setup();   // starts the session and ends it when it is over (refresh_session), as every page does
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

if($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST')
{
	http_response_code(405);
	header('Allow: GET, POST');
	exit;
}
if($_SERVER['REQUEST_METHOD'] === 'POST' && !phoromatic_private_repo_web::origin_ok())
{
	http_response_code(403);
	exit;
}
try
{
	if($_SERVER['REQUEST_METHOD'] === 'POST')
	{
		$to = phoromatic_sso::post();
	}
	else if(isset($_GET['start']))
	{
		$to = phoromatic_sso::start(isset($_GET['again']));
	}
	else
	{
		$to = phoromatic_sso::callback($_GET);
	}
}
catch(Throwable $e)
{
	pts_logger::add_to_log('single sign-on stopped: ' . get_class($e));
	$to = '/?login/sso/setup';   // (a fixed address: the class may be the thing that failed)
}
if(session_status() === PHP_SESSION_ACTIVE)
{
	session_write_close();
}
http_response_code($_SERVER['REQUEST_METHOD'] === 'POST' ? 303 : 302);
header('Location: ' . $to);
exit;
?>
