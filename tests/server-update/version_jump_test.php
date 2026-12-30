<?php
// The version number crossing from 0.x to 1.0.0: every comparison the server makes on a release, engine or component version
// must order 0.26.0 < 0.99.9 < 1.0.0 < 1.0.1 < 1.10.0 numerically (never as text), and 1.0.0 must be a valid version everywhere
// a version is checked. No server, no database, no network. Run: php tests/server-update/version_jump_test.php
error_reporting(E_ALL);
ini_set('display_errors', '1');
define('PTS_PATH', sys_get_temp_dir() . '/');
foreach(array('phoromatic_catalog_refusal', 'phoromatic_server_update', 'phoromatic_engine_store', 'phoromatic_component_store', 'phoromatic_catalog_sched') as $c)
{
	require_once __DIR__ . '/../../pts-core/objects/phoromatic/' . $c . '.php';
}
$fail = 0;
function check($what, $ok)
{
	global $fail;
	if(!$ok) { $fail++; echo "FAIL: $what\n"; }
}
$order = array('0.22.0', '0.26.0', '0.99.9', '1.0.0', '1.0.1', '1.9.0', '1.10.0', '2.0.0');
foreach(array('phoromatic_server_update', 'phoromatic_engine_store', 'phoromatic_component_store', 'phoromatic_catalog_sched') as $cls)
{
	foreach($order as $i => $a)
	{
		foreach($order as $j => $b)
		{
			$want = $i <=> $j;
			check("$cls::compare($a, $b) is $want", $cls::compare($a, $b) === $want);
		}
	}
}
foreach(array('phoromatic_server_update', 'phoromatic_engine_store', 'phoromatic_component_store') as $cls)
{
	check("$cls::good_version(1.0.0)", $cls::good_version('1.0.0'));
	check("$cls::good_version(0.26.0)", $cls::good_version('0.26.0'));
	check("$cls::good_version(1.0.0-rc1) is refused (labels are never versions)", !$cls::good_version('1.0.0-rc1'));
}
// the server's tag pattern and a minimum-engine gate against a 1.0.0 desk
check('tag v1.0.0 is a usable release tag', preg_match('/^v((0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8}))\z/', 'v1.0.0') === 1);
$sys = array('ClientVersion' => 'benchy-native 1.0.0');
check('engine_version reads 1.0.0', phoromatic_catalog_sched::engine_version($sys) === '1.0.0');
check('a 1.0.0 engine is not older than the admin-test minimum', !phoromatic_catalog_sched::engine_older($sys, phoromatic_catalog_sched::ADMIN_ENGINE));
check('a 0.22.0 engine is older than 1.0.0', phoromatic_catalog_sched::engine_older(array('ClientVersion' => 'benchy-native 0.22.0'), '1.0.0'));
check('a 1.0.0 engine is not older than the loop-cancel minimum', !phoromatic_catalog_sched::engine_older($sys, '0.20.0'));
echo $fail === 0 ? "PASS: version_jump\n" : "$fail failed\n";
exit($fail === 0 ? 0 : 1);
