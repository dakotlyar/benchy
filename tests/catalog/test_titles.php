<?php
// C1 (field): a long schedule title made every job fail, because the job title is the engine's result name (2 to 126 characters); and the accept hint
// printed "benchy/passmark@" for a test whose version is not known.
require_once __DIR__ . '/../../pts-core/objects/pts_strings.php';
require_once __DIR__ . '/../../pts-core/objects/phoromatic/phoromatic_api_v2.php';
require_once __DIR__ . '/../../pts-core/objects/phoromatic/phoromatic_catalog_sched.php';
require_once __DIR__ . '/../../pts-core/objects/phoromatic/phoromatic_ui.php';
require_once __DIR__ . '/../../pts-core/phoromatic/phoromatic_functions.php';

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

// K4: control and invisible formatting characters in a title (clean() for catalog/agent/ticket text, phoromatic_task_html() for stored task and schedule names)
$k4 = array(
	'RLO' => array("Nightly \u{202E}gnp.exe\u{202C}", 'Nightly gnp.exe'),
	'isolates' => array("a\u{2066}b\u{2069}c\u{202A}d\u{202C}", 'abcd'),
	'zero-width' => array("Qu\u{200B}ick\u{200D} che\u{FEFF}ck\u{200C}\u{200E}\u{061C}", 'Quick check'),
	'newline, tab, NUL, U+2028/9' => array("one\ntwo\tthree\x00four\u{2028}five\u{2029}six", 'one two three four five six'),
	'C1 control' => array("a\u{0085}b", 'a b'),
);
foreach($k4 as $name => $c)
{
	t("K4 clean(): $name", function() use ($c) {
		eq($c[1], phoromatic_catalog_sched::clean($c[0]));
		eq($c[1], phoromatic_catalog_sched::strip_unsafe($c[0]));
		eq($c[1], phoromatic_task_html($c[0]));
		eq($c[1], phoromatic_ui::title($c[0]));
	});
}
t('K4: nothing visible left means empty (so a ticket title of zero-width characters is refused as too short)', function() {
	eq('', phoromatic_catalog_sched::clean("\u{200B}\u{202E}\n "));
	eq('', phoromatic_catalog_sched::clean(null));
});
t('K4: an emoji joined with a zero-width joiner shows as separate emoji (accepted: the joiner is Cf)', function() {
	eq("\u{1F468}\u{1F469}\u{1F467}", phoromatic_catalog_sched::clean("\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"));
	eq("\u{1F600} ok", phoromatic_catalog_sched::clean("\u{1F600} ok"));
});
t('K4: accented and CJK titles are kept whole and cut by characters at the limit', function() {
	foreach(array("\u{00E9}", "\u{4E2D}", "\u{1F600}", "a") as $ch)
	{
		$exact = str_repeat($ch, 120);
		eq($exact, phoromatic_catalog_sched::clean($exact, 120));
		$r = phoromatic_catalog_sched::clean(str_repeat($ch, 121), 120);
		ok(preg_match('//u', $r) === 1, 'valid UTF-8');
		eq(120, cps($r));
		eq(str_repeat($ch, 117) . '...', $r);
		$r = phoromatic_catalog_sched::clean(str_repeat($ch, 500));
		ok(preg_match('//u', $r) === 1 && cps($r) === 200, 'default limit 200 characters');
		ok(phoromatic_ui::title($r) !== '' && phoromatic_task_html($r) !== '', 'still prints');
	}
	eq("Caf\u{00E9} \u{4E2D}\u{6587} \u{65E5}\u{672C}\u{8A9E}", phoromatic_catalog_sched::clean("Caf\u{00E9} \u{4E2D}\u{6587} \u{65E5}\u{672C}\u{8A9E}"));
});
t('K4: invalid UTF-8 keeps the rest of the title (each bad byte becomes ?)', function() {
	foreach(array("ok\xFFtitle" => 'ok?title', "ok\xC3" => 'ok?', "\x80start" => '?start', "a\xE2\x82b" => 'a??b', "a\xED\xA0\x80b" => 'a???b', "caf\xE9 ok" => 'caf? ok') as $bad => $want)
	{
		eq($want, phoromatic_catalog_sched::clean($bad));
		eq($want, phoromatic_task_html($bad));
		eq($want, phoromatic_ui::title($bad));
	}
	eq("Caf\u{00E9} ?", phoromatic_catalog_sched::clean("Caf\u{00E9} \xFF"));
	// a bad byte next to a bidi override: both handled, nothing lost
	eq('a?b', phoromatic_catalog_sched::clean("a\xFF\u{202E}b"));
});
t('K4: phoromatic_task_html() shows stored escapes as the text they stand for, escapes the rest, and shows numeric references literally', function() {
	eq('a &amp; b &lt;i&gt;', phoromatic_task_html('a &amp; b &lt;i&gt;'));
	eq('a &amp; &lt;b&gt; &quot;q&quot; &#039;s&#039;', phoromatic_task_html('a & <b> "q" \'s\''));
	eq('a &#039;s&#039; &quot;q&quot;', phoromatic_task_html('a &#039;s&#039; &quot;q&quot;'));
	eq('x&amp;#8238;y&amp;#x200B;z&amp;lrm;w', phoromatic_task_html('x&#8238;y&#x200B;z&lrm;w'));
	eq('a&amp;#X202e;b', phoromatic_task_html('a&#X202e;b'));
	eq('a&amp;#65;b', phoromatic_task_html('a&#65;b'));
	eq('a&amp;#99999999;b', phoromatic_task_html('a&#99999999;b'));
});
t('K4: removing a character can never join the text around it into a character reference', function() {
	// the split case: stripping the zero-width / lrm in the middle must not leave &#8238;
	foreach(array('&&lrm;#8238;gnp', "&\u{200B}#8238;gnp", "&#\u{202E}8238;gnp", '&#00008238;gnp', '&#x00202E;gnp', '&amp;#8238;gnp', '&&amp;lrm;#8238;gnp') as $in)
	{
		$out = phoromatic_task_html($in);
		ok(strpos($out, '&#8238;') === false && stripos($out, '&#x202e;') === false && strpos($out, '&#00008238;') === false && strpos($out, '&#x00202E;') === false && strpos($out, "\u{202E}") === false, "$in -> $out");
		// every ampersand left is the start of an escape this function wrote
		ok(preg_match('/&(?!(amp|lt|gt|quot|#039);)/', $out) === 0, "$in -> $out");
	}
	eq('&amp;&amp;lrm;#8238;gnp', phoromatic_task_html('&&lrm;#8238;gnp'));
	eq('&amp;#00008238;gnp', phoromatic_task_html('&#00008238;gnp'));
});
t('K4: clean() on an HTML-bearing title still leaves it for the caller to escape', function() {
	eq('<script>alert(1)</script>', phoromatic_catalog_sched::clean("<script>alert(1)\u{202E}</script>"));
	eq('&lt;b&gt;', phoromatic_ui::title("<b>\u{200B}"));
});
t('K4: the job title sent to the agent has no invisible characters and keeps the trigger', function() {
	eq('Nightly gnp - 2026-12-12', phoromatic_api_v2::job_title("Nightly \u{202E}gnp\u{200B}", '2026-12-12'));
	$r = phoromatic_api_v2::job_title(str_repeat("\u{4E2D}\u{200B}", 300), 'T1');
	eq(126, cps($r));
	ok(substr($r, -5) === ' - T1' && strpos($r, "\u{200B}") === false, 'suffix kept, no zero-width');
});
