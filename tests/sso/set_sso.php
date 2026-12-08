<?php

// Test only (run.sh sso): saves the `sso` setting as one JSON string without the settings page. web_test.py saves through the real page wherever the page can do the job
// and uses this only for what the page refuses by design (a provider that is down or broken, a corrupt setting). php set_sso.php '<json>'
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
