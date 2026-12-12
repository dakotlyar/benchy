<?php
// C1 (field): a long schedule title made every job fail, because the job title is the engine's result name (2 to 126 characters); and the accept hint
// printed "benchy/passmark@" for a test whose version is not known.
require_once __DIR__ . '/../../pts-core/objects/pts_strings.php';
require_once __DIR__ . '/../../pts-core/objects/phoromatic/phoromatic_api_v2.php';
require_once __DIR__ . '/../../pts-core/objects/phoromatic/phoromatic_catalog_sched.php';

function cps($s) { return preg_match_all('/./us', $s); }

t('job title: a short title is unchanged', function() {
	eq('Nightly - 2026-12-12', phoromatic_api_v2::job_title('Nightly', '2026-12-12'));
});
t('job title: a long title is cut to 126 characters and keeps the trigger', function() {
	$r = phoromatic_api_v2::job_title(str_repeat('a', 293), '2026-12-12 10:00');
	eq(126, cps($r));
	ok(substr($r, -19) === ' - 2026-12-12 10:00', 'suffix kept');
});
t('job title: cut by characters, never inside a multi-byte one (emoji, accents)', function() {
	foreach(array("\u{1F600}", "\u{00E9}", "\u{4E2D}") as $ch)
	{
		$r = phoromatic_api_v2::job_title(str_repeat($ch, 200), 'T1');
		ok(preg_match('//u', $r) === 1, 'valid UTF-8');
		eq(126, cps($r));
		ok(substr($r, -5) === ' - T1', 'suffix kept');
	}
});
t('job title: an oversized trigger still ends at 126 characters', function() {
	eq(126, cps(phoromatic_api_v2::job_title('x', str_repeat('t', 300))));
});
t('job title: a bench-session job keeps its trigger and session tail within 126', function() {
	$r = phoromatic_api_v2::job_title(str_repeat("\u{1F600}", 300), '2026-12-12 10:00', ' - S12345');
	eq(126, cps($r));
	ok(preg_match('//u', $r) === 1, 'valid UTF-8');
	ok(substr($r, -28) === ' - 2026-12-12 10:00 - S12345', 'suffix kept');
	eq('Nightly - 2026-12-12 - S7', phoromatic_api_v2::job_title('Nightly', '2026-12-12', ' - S7'));
});
t('accept hint: no command when a version is unknown, the tray only', function() {
	$t = phoromatic_catalog_sched::accept_fix(array(array('ref' => 'benchy/passmark', 'version' => null), array('ref' => 'benchy/x', 'version' => '1.2.0')));
	ok(strpos($t, 'machine-accept') === false && strpos($t, '@') === false && strpos($t, 'tray offers this') !== false, $t);
	ok(strpos(phoromatic_catalog_sched::accept_fix(array(array('ref' => 'benchy/x', 'version' => '1.2.0'))), 'machine-accept benchy/x@1.2.0`') !== false, 'known version keeps the command');
});
