<?php
// The server's Linux component store (B1): its own folder, sequence and names beside the Windows store, the platform each store accepts, the choice of store by the
// bundle's platform, the audit rows, the status lines, and the Windows store left as it was. No server, no database, no network; throw-away keys made here and never
// kept. Run:
//   php -d memory_limit=512M tests/engine/components_linux_store_test.php
// (in a container with PHP 8.3+, openssl and zlib; see tests/engine/README for the line)
error_reporting(E_ALL);
ini_set('display_errors', '1');
$tree = sys_get_temp_dir() . '/components-linux-store-' . bin2hex(random_bytes(6)) . '/';
mkdir($tree . 'pts-core/static/engine', 0700, true);
define('PTS_PATH', $tree);
register_shutdown_function(function() use ($tree) { exec('rm -rf ' . escapeshellarg($tree)); });
foreach(array('phoromatic_catalog_refusal', 'phoromatic_catalog_keys', 'phoromatic_catalog_json', 'phoromatic_catalog_zip', 'phoromatic_catalog_verify', 'phoromatic_catalog_import', 'phoromatic_engine_store',
	'phoromatic_component_store', 'phoromatic_component_store_linux', 'phoromatic_store_status') as $c)
{
	require_once __DIR__ . '/../../pts-core/objects/phoromatic/' . $c . '.php';
}
require_once __DIR__ . '/../catalog/lib.php';

class phoromatic_server
{
	public static $path = '';
	public static function current_time() { return '2026-12-02 10:00:00'; }
	public static function phoromatic_path($create = true) { return self::$path; }
	public static function phoromatic_path_info() { return array(self::$path, 'PhoromaticStorage', null); }
	public static function storage_source_text($s) { return 'rule ' . $s; }
}
class phoromatic_server_audit
{
	public static $rows = array();
	public static function record($tenant, $type, $actor, $action, $o) { self::$rows[] = array($action, $o); }
}

$go = trim(file_get_contents(__DIR__ . '/fixtures/go-components.spki'));
$ring = new test_ring(array(2));
file_put_contents($tree . 'pts-core/static/engine/keys.json', json_encode(array('schema' => 'benchy-engine-keys/1', 'test_keys' => false,
	'keys' => array(array('generation' => 1, 'spki' => $go), array('generation' => 2, 'spki' => $ring->spki[2])), 'denied_key_ids' => array())));

$n = 0;
// a fresh storage folder: both stores live under it, the Windows one in components/ and the Linux one in components-linux-x64/, as on a server
function fresh()
{
	global $n, $tree;
	phoromatic_server::$path = $tree . 'store' . (++$n) . '/';
	phoromatic_component_store::$dir_override = null;
	phoromatic_component_store_linux::$dir_override = null;
	phoromatic_server_audit::$rows = array();
}
function put($zip_bytes)
{
	global $tree;
	$p = $tree . 'b' . mt_rand() . '.zip';
	file_put_contents($p, $zip_bytes);
	return $p;
}
function imp($class, $zip_bytes) { return $class::import(put($zip_bytes), 'cli', 'cli', 'tester'); }
function refused($class, $zip_bytes, $reason)
{
	try
	{
		imp($class, $zip_bytes);
	}
	catch(phoromatic_catalog_refusal $r)
	{
		return $r->reason === $reason ? true : 'refused as ' . $r->reason . ' (' . $r->getMessage() . '), wanted ' . $reason;
	}
	return 'was accepted, wanted ' . $reason;
}
function expect($got) { if($got !== true) { throw new Exception((string)$got); } }
function folder($sub) { return array_values(array_filter(scandir(phoromatic_server::$path . $sub) ?: array(), function($x) { return $x[0] !== '.'; })); }

function rel($version, $bytes, $name, $o = array())
{
	return array_merge(array('version' => $version, 'artifact' => array('file' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)), 'notes' => 'n'), $o);
}
function tr($name, $rel) { return (object)array($name => $rel); }
function index($platform, $seq, $comps, $o = array())
{
	return json_encode(array_merge(array('schema' => 'benchy-component-index/1', 'sequence' => $seq, 'issued' => '2026-12-02T15:00:00Z', 'min_generation' => null, 'platform' => $platform, 'components' => $comps), $o), JSON_UNESCAPED_SLASHES);
}
function bundle($ring, $json, $files)
{
	$entries = array(array('name' => 'components.signed', 'data' => $ring->sign(2, $json)));
	foreach($files as $name => $bytes)
	{
		$entries[] = array('name' => $name, 'data' => $bytes);
	}
	return catalog_zipbuild::build($entries);
}
$TREE1 = 'tree tarball 0.18.0';
$DEB1 = 'deb 0.18.0';
$APP1 = 'appimage 0.18.0';
$TREE2 = 'tree tarball 0.18.1';
$lin1 = array(
	'benchy' => array('tracks' => tr('0', rel('0.18.0', $TREE1, 'benchy-tree-0.18.0.tar.gz', array('applier' => 1))), 'default_track' => '0'),
	'benchy-deb' => array('tracks' => tr('0', rel('0.18.0', $DEB1, 'benchy_0.18.0_all.deb', array('applier' => 1))), 'default_track' => '0'),
	'client' => array('tracks' => tr('0', rel('0.18.0', $APP1, 'BenchyClient-0.18.0-x86_64.AppImage', array('requires' => array('engine' => '0.16.0')))), 'default_track' => '0'));
$files1 = array('benchy-tree-0.18.0.tar.gz' => $TREE1, 'benchy_0.18.0_all.deb' => $DEB1, 'BenchyClient-0.18.0-x86_64.AppImage' => $APP1);
$win = file_get_contents(__DIR__ . '/fixtures/go-components-1.zip');
$L = 'phoromatic_component_store_linux';
$W = 'phoromatic_component_store';

t('a Linux bundle is imported into components-linux-x64/, listed in install order, and served by hash', function() use ($ring, $lin1, $files1, $L) {
	fresh();
	$o = imp($L, bundle($ring, index('linux-x64', 1, $lin1), $files1));
	eq('imported', $o['status']);
	eq(array('benchy 0.18.0', 'benchy-deb 0.18.0', 'client 0.18.0'), $o['changed']);
	$c = $L::current($why);
	ok($c !== null, 'current() says ' . $why);
	eq('linux-x64', $c['platform']);
	eq(array('benchy', 'benchy-deb', 'client'), array_map(function($r) { return $r['name']; }, $L::rows()));
	eq(array('engine' => '0.16.0'), $c['components']['client']['tracks']['0']['requires']);
	eq(3, count(folder('components-linux-x64/files')));
	eq(strlen($GLOBALS['APP1']), $L::served_size(hash('sha256', $GLOBALS['APP1'])));
	ok(strpos($L::import_text($o), 'Linux component index') !== false, $L::import_text($o));
	eq(array('components_imported', 'linux-x64'), array(phoromatic_server_audit::$rows[0][0], phoromatic_server_audit::$rows[0][1]['detail']['platform']));
});

t('the two stores are independent: Windows state, folder and sequence are not touched by a Linux import, and the reverse', function() use ($ring, $lin1, $files1, $L, $W, $win) {
	fresh();
	imp($W, $win);
	$before = file_get_contents(phoromatic_server::$path . 'components/state.json');
	$wfiles = folder('components/files');
	imp($L, bundle($ring, index('linux-x64', 1, $lin1), $files1));
	eq($before, file_get_contents(phoromatic_server::$path . 'components/state.json'));
	eq($wfiles, folder('components/files'));
	ok($W::current() !== null, 'the Windows store stopped serving');
	eq(1, $L::current()['sequence']);
	// a Linux file is not served by the Windows store, nor a Windows file by the Linux one
	eq(null, $W::served_size(hash('sha256', $GLOBALS['APP1'])));
	foreach($W::current()['files'] as $sha => $size)
	{
		eq(null, $L::served_size($sha));
	}
	// the Windows audit rows carry no platform key (nothing about them changed)
	$wrows = array_filter(phoromatic_server_audit::$rows, function($r) { return $r[1]['detail']['via'] === 'cli' && !isset($r[1]['detail']['platform']); });
	eq(1, count($wrows));
});

t('each store refuses the other platform\'s index, with nothing stored', function() use ($ring, $lin1, $files1, $L, $W) {
	fresh();
	expect(refused($W, bundle($ring, index('linux-x64', 1, $lin1), $files1), 'bad_index'));
	expect(refused($L, file_get_contents(__DIR__ . '/fixtures/go-components-1.zip'), 'bad_index'));
	expect(refused($L, bundle($ring, index('linux-arm64', 1, $lin1), $files1), 'bad_index'));
	ok(!is_dir(phoromatic_server::$path . 'components/files') || folder('components/files') === array(), 'Windows store holds files');
	ok(!is_dir(phoromatic_server::$path . 'components-linux-x64/files') || folder('components-linux-x64/files') === array(), 'Linux store holds files');
	eq(null, $L::current());
	eq('components_import_refused', phoromatic_server_audit::$rows[0][0]);
});

t('the Linux names are the only ones read: a Windows name in a Linux index is ignored, so its file is unlisted', function() use ($ring, $lin1, $files1, $L) {
	fresh();
	$with = $lin1 + array('php' => array('tracks' => tr('8.5', rel('8.5.13', 'php zip', 'php-8.5.13.zip')), 'default_track' => '8.5'));
	expect(refused($L, bundle($ring, index('linux-x64', 1, $with), $files1 + array('php-8.5.13.zip' => 'php zip')), 'bundle_pack_unlisted'));
	eq(null, $L::current());
});

t('a second, partial Linux bundle moves the client and keeps the tree files already held; forward-only holds', function() use ($ring, $lin1, $files1, $L, $TREE1) {
	fresh();
	imp($L, bundle($ring, index('linux-x64', 1, $lin1), $files1));
	$APP2 = 'appimage 0.18.1';
	$two = $lin1;
	$two['client'] = array('tracks' => tr('0', rel('0.18.1', $APP2, 'BenchyClient-0.18.1-x86_64.AppImage')), 'default_track' => '0');
	$o = imp($L, bundle($ring, index('linux-x64', 2, $two), array('BenchyClient-0.18.1-x86_64.AppImage' => $APP2)));
	eq(array('client 0.18.1'), $o['changed']);
	eq('0.18.1', $L::current()['components']['client']['tracks']['0']['version']);
	eq(3, count(folder('components-linux-x64/files')), 'the old AppImage was not collected');
	$down = $lin1;
	expect(refused($L, bundle($ring, index('linux-x64', 3, $down), $files1), 'bad_index'));   // 0.18.0 after 0.18.1
	$drop = array('benchy' => $lin1['benchy']);
	expect(refused($L, bundle($ring, index('linux-x64', 3, $drop), array()), 'bad_index'));    // the deb and client are dropped
});

t('store_for picks the store by the bundle\'s platform; anything unreadable goes to the Windows store', function() use ($ring, $lin1, $files1, $win) {
	fresh();
	eq('phoromatic_component_store_linux', phoromatic_component_store::store_for(put(bundle($ring, index('linux-x64', 1, $lin1), $files1))));
	eq('phoromatic_component_store', phoromatic_component_store::store_for(put($win)));
	eq('phoromatic_component_store', phoromatic_component_store::store_for(put(bundle($ring, index('linux-arm64', 1, $lin1), $files1))));
	eq('phoromatic_component_store', phoromatic_component_store::store_for(put('not a zip')));
	eq('phoromatic_component_store', phoromatic_component_store::store_for(put(catalog_zipbuild::build(array(array('name' => 'other.txt', 'data' => 'x'))))));
	eq('phoromatic_component_store', phoromatic_component_store::store_for($GLOBALS['tree'] . 'missing.zip'));
	$rogue = new test_ring(array(2));   // a signer the table doesn't hold: not chosen for Linux on its say-so; the Windows store refuses it
	eq('phoromatic_component_store', phoromatic_component_store::store_for(put(bundle($rogue, index('linux-x64', 1, $lin1), $files1))));
});

t('the status lines name each store, and a damaged Linux record is reported without touching the Windows line', function() use ($ring, $lin1, $files1, $L, $W, $win) {
	fresh();
	imp($W, $win);
	$html = phoromatic_store_status::lines_html();
	ok(strpos($html, '<strong>Components (Linux)</strong>: nothing held; not offered (nothing imported).') !== false, $html);
	ok(strpos($html, 'components-linux-x64/') !== false && strpos($html, '<strong>Components</strong>: held: sequence 1; offered to machines.') !== false, $html);
	imp($L, bundle($ring, index('linux-x64', 1, $lin1), $files1));
	file_put_contents(phoromatic_server::$path . 'components-linux-x64/state.json', '{garbage');
	$html = phoromatic_store_status::lines_html();
	ok(strpos($html, 'Components (Linux)</strong>: the stored record is damaged; <span') !== false && strpos($html, '<strong>Components</strong>: held: sequence 1; offered') !== false, $html);
});

echo 'FAILURES ' . $GLOBALS['T_COUNT']['fail'] . ' of ' . ($GLOBALS['T_COUNT']['fail'] + $GLOBALS['T_COUNT']['pass']) . "\n";
exit($GLOBALS['T_COUNT']['fail'] ? 1 : 0);
