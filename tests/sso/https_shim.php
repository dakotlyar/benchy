<?php
// Test only (run.sh sso): php -S has no TLS, so the "HTTPS" the server code checks is stood in here, as Benchy's proxy_prepend.php does behind Caddy. The tests
// pick the client address with a header so the per-address limit can be tried for two addresses. Never part of the server.
$_SERVER['HTTPS'] = 'on';
if(isset($_SERVER['HTTP_X_TEST_IP']) && filter_var($_SERVER['HTTP_X_TEST_IP'], FILTER_VALIDATE_IP))
{
	$_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_X_TEST_IP'];
}
