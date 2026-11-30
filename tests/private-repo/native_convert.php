<?php
// Harness helper (run inside the server container by test_native_result.py): converts a native result fixture with
// phoromatic_native_result and prints what the rest of Phoromatic then sees, as one JSON object.
//   php native_convert.php <fixture.json> [<options json>]    convert and parse back
//   php native_convert.php --summary <pp json> [<hardware string>]   the bench summary of a system
//   php native_convert.php --isref [--account AID] <id>...    is each one an engine test ref (for a web request working for that account; without it, one with no account)
//   php native_convert.php --scratch                          the OpenBenchmarking scratch directory
define('PHOROMATIC_SERVER', true);
define('PTS_MODE', 'WEB_CLIENT');
define('PTS_AUTO_LOAD_OBJECTS', true);
include('/bench/pts-core/pts-core.php');
pts_core::init();

if($argv[1] == '--scratch')
{
	echo PTS_OPENBENCHMARKING_SCRATCH_PATH;
	exit;
}
if($argv[1] == '--summary')
{
	// the bench summary a system properties string gives, with the hardware string as the fallback
	echo json_encode(pts_hardware_summary::from_client_report($argv[2], isset($argv[3]) ? $argv[3] : ''));
	exit;
}
if($argv[1] == '--isref')
{
	phoromatic_server::prepare_database();
	$ids = array_slice($argv, 2);
	if(isset($ids[0]) && $ids[0] == '--account')
	{
		phoromatic_tenant_context::set($ids[1]);
		$ids = array_slice($ids, 2);
	}
	echo json_encode(array_map(array('phoromatic_native_result', 'is_native_ref'), $ids));
	exit;
}
$upload = json_decode(file_get_contents($argv[1]), true);
$options = isset($argv[2]) ? json_decode($argv[2], true) : array();
if(isset($options['_fail_entry']))
{
	// a copy of the run in which one metric failed, to see that its siblings keep their hashes
	$i = $options['_fail_entry'];
	$upload['runs'][0]['tests'][$i]['status'] = 'failed';
	$upload['runs'][0]['tests'][$i]['value'] = null;
	$upload['runs'][0]['tests'][$i]['trials'] = array();
	$upload['runs'][0]['tests'][$i]['error'] = array('code' => 'run_failed', 'message' => 'qc made it fail');
	unset($options['_fail_entry']);
}
if(isset($options['_engine_version']))
{
	$upload['engine']['version'] = $options['_engine_version'];
	unset($options['_engine_version']);
}
if(isset($options['_info']))
{
	// BENCHY-INFO of the first test: a JSON object given as is
	$upload['runs'][0]['tests'][0]['info'] = $options['_info'];
	unset($options['_info']);
}
if(isset($options['_variant']))
{
	// a second variant of the first test (other options, its own info)
	$v = $upload['runs'][0]['tests'][0];
	$upload['runs'][0]['tests'][0]['options'] = array('size' => 'a');
	$v['options'] = array('size' => 'b');
	$v['info'] = $options['_variant'];
	$upload['runs'][0]['tests'][] = $v;
	unset($options['_variant']);
}
if(isset($options['_no_title']))
{
	$upload['title'] = '';
	unset($options['_no_title']);
}
if(isset($options['_inf_value']))
{
	$upload['runs'][0]['tests'][0]['value'] = INF;
	unset($options['_inf_value']);
}
if(isset($options['_nan_trial']))
{
	$upload['runs'][0]['tests'][0]['trials'][0] = NAN;
	unset($options['_nan_trial']);
}
$r = phoromatic_native_result::convert($upload, $options);
$out = array('ok' => $r['ok'], 'error' => $r['error'], 'xml' => $r['xml'], 'valid' => null, 'tests' => array());
if($r['ok'])
{
	$f = new pts_result_file($r['xml']);
	$out['valid'] = $f->validate();
	$out['notes_html'] = pts_result_file_output::result_file_to_system_html($f);
	foreach($f->get_result_objects() as $o)
	{
		$out['tests'][] = array($o->test_profile->get_identifier(), $o->get_comparison_hash(true, false), $o->get_arguments(), $o->get_arguments_description(), $o->test_profile->get_title());
	}
}
echo json_encode($out);
