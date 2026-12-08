<?php

// Test only (run.sh sso): saves the `sso` setting the way the settings page will (one JSON string), until that page exists (S3). php set_sso.php '<json>'
define('PTS_MODE', 'CLIENT');
define('PTS_AUTO_LOAD_OBJECTS', true);
define('PHOROMATIC_SERVER', true);
$args = $argv;
$_SERVER['argv'] = array('x');
include('/bench/pts-core/pts-core.php');
pts_core::init();
phoromatic_server::prepare_database();
phoromatic_server::save_setting('sso', $args[1]);
echo 'saved' . PHP_EOL;
