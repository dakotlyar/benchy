<?php
// Bundles for the Tests page tests, signed by two keys that exist only in this process's memory (nothing private is written):
//   php make_page_bundles.php <outdir>   writes keys.json, and
//     pub1.zip   public: benchy/zstd 1.0.0 and 1.1.0 (Linux and Windows, one option), benchy/evil 1.0.0 (a title and description of markup)
//     priv1.zip  private: benchy/passm 1.0.0 (Windows, [elevated_run] and [machine_install])
//     game1.zip  gaming, title "Games": benchy/game 1.0.0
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
function item($tier, $id, $version, $title, $platforms, $options = array(), $manifest = array())
{
	$bytes = 'pack of ' . $id . ' ' . $version;
	$sha = hash('sha256', $bytes);
	$e = test_entry($id, $version, hash('sha256', 'tree' . $id . $version), array('pack_sha256' => $sha, 'pack_size' => strlen($bytes), 'license_class' => $tier === 'public' ? 'free' : 'non-free', 'platforms' => $platforms));
	$e['manifest'] = array_merge($e['manifest'], array('title' => $title, 'description' => 'What ' . $id . ' measures.', 'platforms' => $platforms, 'options' => $options), $manifest);
	return array($e, array('name' => 'packs/' . $sha . '.zip', 'data' => $bytes, 'method' => 0));
}
function bundle($ring, $name, $tier, $seq, $items, $title = null)
{
	$entries = array();
	$members = array();
	foreach($items as $i)
	{
		$entries[] = $i[0];
		$members[] = $i[1];
	}
	$over = array('tier' => $tier, 'sequence' => $seq, 'tests' => $entries);
	if($title !== null)
	{
		$over['title'] = $title;
	}
	file_put_contents($GLOBALS['out'] . $name . '.zip', catalog_zipbuild::build(array_merge(array(array('name' => 'index.signed', 'data' => $ring->sign(1, index_json($over)))), $members)));
}
$both = array('linux', 'windows');
$level = array(array('key' => 'level', 'label' => 'Compression Level', 'kind' => 'choice', 'default' => '3', 'choices' => array(array('key' => '3', 'label' => '3'), array('key' => '19', 'label' => '19'))));
bundle($ring, 'pub1', 'public', 1, array(
	item('public', 'benchy/zstd', '1.0.0', 'Zstd Compression', $both, $level, array('category' => 'cpu', 'tags' => array('compression'), 'estimated_run_s' => 120)),
	item('public', 'benchy/zstd', '1.1.0', 'Zstd Compression', $both, $level, array('category' => 'cpu', 'tags' => array('compression'), 'estimated_run_s' => 120)),
	item('public', 'benchy/evil', '1.0.0', '<script>alert("t")</script>', array('linux'), array(), array('description' => '<img src=x onerror=alert(1)>', 'category' => 'memory'))));
bundle($ring, 'priv1', 'private', 1, array(
	item('private', 'benchy/passm', '1.0.0', 'PassMark PerformanceTest', array('windows'), array(), array('elevated_run' => array('reason' => 'x'), 'machine_install' => array('product' => 'PassMark PerformanceTest'), 'category' => 'system'))));
bundle($ring, 'game1', 'gaming', 1, array(item('public', 'benchy/game', '1.0.0', 'Secret Game Bench', array('windows'), array(), array('category' => 'graphics'))), 'Games');
