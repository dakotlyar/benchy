<?php
// Bundles for the schedule tests (E4.4 C4), signed by two keys that exist only in this process's memory (nothing private is written):
//   php make_sched_bundles.php <outdir>   writes keys.json, and
//     pub1.zip  public, sequence 1: benchy/pin 1.0.0, 1.1.0, 1.2.0 and 1.3.0 (that one needs engine 0.9.0)
//     priv1.zip private, sequence 1: benchy/adm 1.0.0 and 1.1.0 (both [elevated_run]), benchy/inst 1.0.0 ([machine_install] of "Acme Suite")
//     pub2.zip  public, sequence 2: benchy/pin without 1.2.0, and 1.2.0 withdrawn ("security fix")
//     pub4.zip  public, sequence 4: pub3's contents (a later release that clears the same_pair_differs notice)
//     pub3b.zip public, sequence 3 again with one more test: the same release number, different contents (same_pair_differs)
//     pub3.zip  public, sequence 3 (the page tests, whether or not pub2 came first): pub2 and a new benchy/extra 1.0.0
define('PTS_PATH', realpath(__DIR__ . '/../..') . '/');
require __DIR__ . '/lib.php';
$ring = new test_ring(array(1, 2));
$out = rtrim($argv[1], '/') . '/';
$keys = array();
foreach($ring->spki as $g => $s)
{
	$keys[] = array('generation' => $g, 'spki' => $s);
}
file_put_contents($out . 'keys.json', json_encode(array('schema' => 'benchy-catalog-keys/1', 'keys' => $keys, 'denied_key_ids' => array(), 'floor' => (object)array())));
function entry_of($tier, $id, $version, $title, $over = array(), $manifest = array())
{
	$bytes = 'pack of ' . $id . ' ' . $version;
	$sha = hash('sha256', $bytes);
	// both platforms: the fleet of sched_e44.py reports Windows, and rule 5 (catalog suites) holds a pinned test on a system whose OS isn't in its platforms
	$e = test_entry($id, $version, hash('sha256', 'tree' . $id . $version), $over + array('pack_sha256' => $sha, 'pack_size' => strlen($bytes), 'license_class' => $tier === 'public' ? 'free' : 'non-free', 'platforms' => array('linux', 'windows')));
	$e['manifest'] = array_merge($e['manifest'], array('title' => $title, 'platforms' => array('linux', 'windows')), $manifest);
	return array($e, array('name' => 'packs/' . $sha . '.zip', 'data' => $bytes, 'method' => 0));
}
function bundle($ring, $name, $tier, $seq, $items, $revoked = array())
{
	$entries = array();
	$members = array();
	foreach($items as $i)
	{
		$entries[] = $i[0];
		$members[] = $i[1];
	}
	$index = index_json(array('tier' => $tier, 'sequence' => $seq, 'tests' => $entries, 'revoked' => $revoked));
	file_put_contents($GLOBALS['out'] . $name . '.zip', catalog_zipbuild::build(array_merge(array(array('name' => 'index.signed', 'data' => $ring->sign(1, $index))), $members)));
}
$pin = array(entry_of('public', 'benchy/pin', '1.0.0', 'Pin Bench'), entry_of('public', 'benchy/pin', '1.1.0', 'Pin Bench'), entry_of('public', 'benchy/pin', '1.2.0', 'Pin Bench'),
	entry_of('public', 'benchy/pin', '1.3.0', 'Pin Bench', array('min_engine' => '0.9.0')));
bundle($ring, 'pub1', 'public', 1, $pin);
bundle($ring, 'priv1', 'private', 1, array(
	entry_of('private', 'benchy/adm', '1.0.0', 'Admin Bench', array(), array('elevated_run' => array('reason' => 'x'))),
	entry_of('private', 'benchy/adm', '1.1.0', 'Admin Bench', array(), array('elevated_run' => array('reason' => 'x'))),
	entry_of('private', 'benchy/inst', '1.0.0', 'Installer Bench', array(), array('machine_install' => array('product' => 'Acme Suite')))));
bundle($ring, 'pub2', 'public', 2, array($pin[0], $pin[1], $pin[3]), array(revoked_entry('benchy/pin', '1.2.0', 'security fix')));
$why3 = 'security <b>fix</b> isn\'t safe';
bundle($ring, 'pub3', 'public', 3, array($pin[0], $pin[1], $pin[3], entry_of('public', 'benchy/extra', '1.0.0', 'Extra Bench')), array(revoked_entry('benchy/pin', '1.2.0', $why3)));
bundle($ring, 'pub3b', 'public', 3, array($pin[0], $pin[1], $pin[3], entry_of('public', 'benchy/extra', '1.0.0', 'Extra Bench'), entry_of('public', 'benchy/other', '1.0.0', 'Other Bench')), array(revoked_entry('benchy/pin', '1.2.0', $why3)));
bundle($ring, 'pub4', 'public', 4, array($pin[0], $pin[1], $pin[3], entry_of('public', 'benchy/extra', '1.0.0', 'Extra Bench')), array(revoked_entry('benchy/pin', '1.2.0', $why3)));
// 0.19.1: withdrawn pins on the Main page, the lists and the Switch button. wd5 (public 5) holds benchy/wd 1.0.0 and 1.1.0 (the newest one still good; 1.1.1 and 1.1.2 are withdrawn)
// and benchy/wdx 2.0.0 (1.0.0 is withdrawn, so the only newer one is in another major series); it keeps the earlier withdrawal of benchy/pin 1.2.0 (a catalog never drops one). priv2 (private 2) withdraws benchy/adm 1.0.0 in the private catalog only.
bundle($ring, 'wd5', 'public', 5, array(entry_of('public', 'benchy/wd', '1.0.0', 'Wd Bench'), entry_of('public', 'benchy/wd', '1.1.0', 'Wd Bench'), entry_of('public', 'benchy/wdx', '2.0.0', 'Wdx Bench'), entry_of('public', 'benchy/pubonly', '1.0.0', 'Pubonly Bench')),
	array(revoked_entry('benchy/pin', '1.2.0', $why3), revoked_entry('benchy/wd', '1.1.1', 'bad build'), revoked_entry('benchy/wd', '1.1.2', 'bad build'), revoked_entry('benchy/wdx', '1.0.0', 'old series is unsafe')));
bundle($ring, 'priv2', 'private', 2, array(
	entry_of('private', 'benchy/adm', '1.1.0', 'Admin Bench', array(), array('elevated_run' => array('reason' => 'x'))),
	entry_of('private', 'benchy/inst', '1.0.0', 'Installer Bench', array(), array('machine_install' => array('product' => 'Acme Suite')))), array(revoked_entry('benchy/adm', '1.0.0', 'private-only reason'), revoked_entry('benchy/pubonly', '1.0.0', 'private emergency reason')));
// 0.22.0: engine holds for unpinned rows. eng6 (public 6) is wd5's contents (plus benchy/pin's three other versions) and its withdrawals, and adds benchy/neweng 1.0.0 (needs engine 0.9.0, its only version) and benchy/mixed
// 1.0.0 (any engine) and 2.0.0 (needs engine 0.9.0), and benchy/wdrun (1.0.0 would run on any engine but is withdrawn, so only 2.0.0, which needs engine 0.9.0, is listed); the engine section of sched_e44.py imports it last
bundle($ring, 'eng6', 'public', 6, array($pin[0], $pin[1], $pin[3], entry_of('public', 'benchy/wd', '1.0.0', 'Wd Bench'), entry_of('public', 'benchy/wd', '1.1.0', 'Wd Bench'), entry_of('public', 'benchy/wdx', '2.0.0', 'Wdx Bench'), entry_of('public', 'benchy/pubonly', '1.0.0', 'Pubonly Bench'),
	entry_of('public', 'benchy/neweng', '1.0.0', 'Neweng Bench', array('min_engine' => '0.9.0')), entry_of('public', 'benchy/mixed', '1.0.0', 'Mixed Bench'), entry_of('public', 'benchy/mixed', '2.0.0', 'Mixed Bench', array('min_engine' => '0.9.0')),
	entry_of('public', 'benchy/wdrun', '2.0.0', 'Wdrun Bench', array('min_engine' => '0.9.0'))),
	array(revoked_entry('benchy/pin', '1.2.0', $why3), revoked_entry('benchy/wd', '1.1.1', 'bad build'), revoked_entry('benchy/wd', '1.1.2', 'bad build'), revoked_entry('benchy/wdx', '1.0.0', 'old series is unsafe'), revoked_entry('benchy/wdrun', '1.0.0', 'bad build')));
