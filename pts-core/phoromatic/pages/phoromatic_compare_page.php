<?php

/*
	Benchy
	?compare/<LoopNo> (Baseline mode comparison, B10 checkpoint 2.2): one loop's "without" against "with", as phoromatic_compare says it.

	The class is not called phoromatic_compare because that name is the math's (phoromatic_compare.php); index.php maps the page "compare" to this file.
	Every sentence about the numbers (headlines, second lines, refusals, left-out reasons) comes back from phoromatic_compare and is printed as it is; the page adds only
	headings, labels and the "what is compared" lines. The page takes only a loop number from the address; the loops, the PC and the results come from the signed-in
	account's own data (phoromatic_loops, phoromatic_compare_input). Loop labels, PC and suite titles, test titles and units are text people or PCs wrote and are escaped
	wherever they are printed.

	This program is free software; you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation; either version 3 of the License, or
	(at your option) any later version.

	This program is distributed in the hope that it will be useful,
	but WITHOUT ANY WARRANTY; without even the implied warranty of
	MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
	GNU General Public License for more details.

	You should have received a copy of the GNU General Public License
	along with this program. If not, see <http://www.gnu.org/licenses/>.
*/

class phoromatic_compare_page implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Compare';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	protected static function h($t)
	{
		return phoromatic_ui::h($t);
	}
	public static function render_page_process($PATH)
	{
		$account = $_SESSION['AccountID'];
		echo phoromatic_webui_header_logged_in();
		if(!phoromatic_loops::ready())
		{
			$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Compare</h1></div></div>' . phoromatic_ui::message('info', 'This server has not been upgraded for Baseline mode yet. Start it once on this version and loops will show here.', '', null, false);
		}
		else if(isset($PATH[0]) && $PATH[0] !== '')
		{
			$loop = ctype_digit($PATH[0]) && strlen($PATH[0]) <= 9 ? phoromatic_loops::get($account, (int)$PATH[0]) : null;
			$main = $loop === null ? self::missing() : self::one($account, $loop, self::posted_pick());
		}
		else
		{
			$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?results">Results</a><a href="?loops">Loops</a><span aria-current="page">Compare</span></nav>' .
				'<div class="bx-pagehead"><div><h1 class="bx-title">Compare</h1><p class="bx-lede">Open a loop and choose <em>Compare without and with</em>.</p></div></div>' .
				'<section class="bx-card"><p>Pick the loop from <a href="?loops">the loops</a>.</p></section>';
		}
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}
	// The picker's answer: null when nothing was posted (the default pick), false when something was posted that failed the same-origin check or the CSRF token (the default
	// pick again, with a message), else the posted side[] field. Reading the picker changes nothing on the server; the token is for the form like every other.
	protected static function posted_pick()
	{
		if($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['pick']))
		{
			return null;
		}
		if(!phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
		{
			return false;
		}
		return isset($_POST['side']) && is_array($_POST['side']) ? $_POST['side'] : array();
	}
	protected static function missing()
	{
		return '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?results">Results</a><a href="?loops">Loops</a><span aria-current="page">Not found</span></nav>' .
			'<div class="bx-pagehead"><div><h1 class="bx-title">No such loop</h1></div></div>' . phoromatic_ui::message('error', 'This account has no loop with that number. <a href="?loops">Back to the loops</a>.', '', null, false);
	}

	// ---- numbers ----

	// A score for reading: whole numbers with thousands over 1000, otherwise about three digits that matter
	protected static function num($v)
	{
		if($v === null)
		{
			return 'none';
		}
		$a = abs($v);
		$d = $a >= 1000 ? 0 : ($a >= 100 ? 1 : ($a >= 10 ? 2 : 3));
		$s = number_format($v, $d, '.', ',');
		return $d > 0 ? rtrim(rtrim($s, '0'), '.') : $s;
	}
	protected static function with_unit($v, $unit)
	{
		return self::h(self::num($v) . ($unit !== '' && $v !== null ? ' ' . $unit : ''));
	}
	protected static function restarts($n)
	{
		return (int)$n . ' restart' . ((int)$n === 1 ? '' : 's');
	}
	protected static function side_name($side)
	{
		return $side === 'with' ? 'With' : 'Without';
	}

	// ---- the dot chart ----

	// One dot for each session value of each side, a short bar at the side's average. Two drawings: a wide one, and a narrow one for a phone (the wide one scaled down would have
	// text too small to read). Colors are the theme's own (CSS variables), so the dark theme's invert filter is not applied to it (.cp-chart). The two sides differ by row, by label and
	// by shape (circle, diamond), not by color alone.
	protected static function chart($values, $unit)
	{
		$all = array_merge($values['without'], $values['with']);
		if(empty($all))
		{
			return '';
		}
		$lo = min($all);
		$hi = max($all);
		$pad = ($hi - $lo) > 0 ? ($hi - $lo) * 0.08 : max(abs($hi) * 0.01, 1e-9);
		$lo -= $pad;
		$hi += $pad;
		$say = array();
		foreach(array('without', 'with') as $s)
		{
			$say[] = self::side_name($s) . ': ' . (empty($values[$s]) ? 'no restarts' : implode(', ', array_map(function($v) { return self::num($v); }, $values[$s])));
		}
		$alt = 'Score of each restart' . ($unit !== '' ? ' in ' . $unit : '') . '. ' . implode('. ', $say) . '.';
		$out = '';
		foreach(array('wide' => array(640, 150, 110, 620, array('without' => 44, 'with' => 92), 128, 14, 0), 'narrow' => array(300, 190, 14, 286, array('without' => 62, 'with' => 118), 172, 8, 1)) as $name => $g)
		{
			list($w, $hgt, $x0, $x1, $rows, $axis_y, $r, $stack) = $g;
			$x = function($v) use ($lo, $hi, $x0, $x1) { return $x0 + ($v - $lo) / ($hi - $lo) * ($x1 - $x0); };
			$svg = '<svg class="cp-chart cp-chart--' . $name . '"' . ($name === 'wide' ? ' role="img" aria-label="' . self::h($alt) . '"' : ' aria-hidden="true"') . ' viewBox="0 0 ' . $w . ' ' . $hgt . '" focusable="false">';
			$svg .= '<line class="cp-axis" x1="' . $x0 . '" y1="' . $axis_y . '" x2="' . $x1 . '" y2="' . $axis_y . '" />';
			foreach($rows as $s => $y)
			{
				$vs = $values[$s];
				$svg .= '<text class="cp-t cp-t--row" x="' . ($stack ? $x0 : 0) . '" y="' . ($stack ? $y - 24 : $y + 5) . '">' . self::side_name($s) . ' (' . count($vs) . ')</text>';
				$svg .= '<line class="cp-rail" x1="' . $x0 . '" y1="' . $y . '" x2="' . $x1 . '" y2="' . $y . '" />';
				if(empty($vs))
				{
					continue;
				}
				$mean = exp(array_sum(array_map('log', $vs)) / count($vs));
				$svg .= '<line class="cp-mean" x1="' . round($x($mean), 1) . '" y1="' . ($y - $r - 8) . '" x2="' . round($x($mean), 1) . '" y2="' . ($y + $r + 8) . '" />';
				foreach($vs as $v)
				{
					$cx = round($x($v), 1);
					$svg .= $s === 'with' ? '<rect class="cp-dot cp-dot--with" x="' . ($cx - $r + 1) . '" y="' . ($y - $r + 1) . '" width="' . (2 * $r - 2) . '" height="' . (2 * $r - 2) . '" transform="rotate(45 ' . $cx . ' ' . $y . ')" />' :
						'<circle class="cp-dot cp-dot--without" cx="' . $cx . '" cy="' . $y . '" r="' . $r . '" />';
				}
			}
			$svg .= '<text class="cp-t" x="' . $x0 . '" y="' . ($axis_y + 18) . '" text-anchor="start">' . self::h(self::num($lo + $pad)) . '</text>';
			$svg .= '<text class="cp-t" x="' . $x1 . '" y="' . ($axis_y + 18) . '" text-anchor="end">' . self::h(self::num($hi - $pad)) . ($unit !== '' ? ' ' . self::h($unit) : '') . '</text>';
			$out .= $svg . '</svg>';
		}
		return '<div class="cp-chartbox">' . $out . '<p class="cp-legend bx-sub"><span class="cp-key cp-key--without" aria-hidden="true"></span> without <span class="cp-key cp-key--with" aria-hidden="true"></span> with <span class="cp-key cp-key--mean" aria-hidden="true"></span> average</p></div>';
	}

	// ---- friendly names for what a refusal compares ----

	// The values a PC reports for these facts (internal/loopenv, internal/loopres), and what a person reads. The raw value stays in the title.
	const SHOWN = array(
		'power_mode' => array('balanced' => 'Balanced', 'best_efficiency' => 'Best power efficiency', 'better_performance' => 'Better performance', 'best_performance' => 'Best performance',
			'low-power' => 'Low power', 'performance' => 'Performance', 'unknown' => 'Not known', 'none' => 'Not recorded'),
		'power_source' => array('ac' => 'Plugged in', 'battery' => 'On battery', 'unknown' => 'Not known', 'none' => 'Not recorded'),
		'locked' => array('locked' => 'Locked', 'unlocked' => 'Unlocked', 'none' => 'Not recorded'),
		'office' => array('none' => 'Not installed'),
		'edge' => array('none' => 'Not installed'),
		'os_build' => array('none' => 'Not recorded'));

	protected static function shown_value($code, $raw)
	{
		$raw = trim($raw);
		if(isset(self::SHOWN[$code][$raw]))
		{
			return '<span title="' . self::h($raw) . '">' . self::h(self::SHOWN[$code][$raw]) . '</span>';
		}
		return self::h($raw);
	}
	// "Without: balanced. With: best_performance." as phoromatic_compare says it, with the names a person reads for the facts of the PC's setup. The text of phoromatic_compare is not
	// changed: when it does not have this shape, or the fact is not one of those, it is printed as it is.
	protected static function refusal_detail($refusal)
	{
		$code = isset($refusal['code']) ? $refusal['code'] : '';
		if(!isset(self::SHOWN[$code]) || preg_match('/^Without: (.*)\. With: (.*)\.$/su', $refusal['detail'], $m) !== 1)
		{
			return self::h($refusal['detail']);
		}
		$say = function($list) use ($code) { return implode(', ', array_map(function($v) use ($code) { return self::shown_value($code, $v); }, explode(', ', $list))); };
		return 'Without: ' . $say($m[1]) . '. With: ' . $say($m[2]) . '.';
	}

	// ---- the picker ----

	protected static function started($t)
	{
		return $t === null || (int)$t <= 0 ? '' : '<time datetime="' . date('Y-m-d\TH:i:s', (int)$t) . '" title="' . self::h(date('Y-m-d H:i:s', (int)$t)) . '">' . self::h(date('M j, g:i A', (int)$t)) . '</time>';
	}
	const NOT_OFFERED = array('pc' => 'Ran on another PC, so it can\'t be compared with this one.', 'tests' => 'Ran a different list of tests.',
		'kind' => 'Restarted the PC in a different way (by hand or automatically).');

	// Without / With / Leave out for every loop on this PC with these tests; the loops of another setup are listed too, with the reason, and cannot be chosen
	protected static function picker($no, $candidates, $pick)
	{
		$body = '';
		foreach(array('same', 'other') as $group)
		{
			foreach($candidates[$group] as $c)
			{
				$n = (int)$c['No'];
				$off = $group === 'other';
				$now = in_array($n, $pick['without'], true) ? 'without' : (in_array($n, $pick['with'], true) ? 'with' : 'out');
				$radios = '';
				foreach(array('without' => 'Without', 'with' => 'With', 'out' => 'Leave out') as $v => $name)
				{
					$id = 'pk-' . $n . '-' . $v;
					$radios .= '<span class="cp-opt"><input type="radio" name="side[' . $n . ']" id="' . $id . '" value="' . $v . '"' . (($off ? $v === 'out' : $v === $now) ? ' checked="checked"' : '') . ($off ? ' disabled="disabled"' : '') .
						' /><label for="' . $id . '">' . $name . '</label></span>';
				}
				$label = $c['Side'] === 'without' || $c['Side'] === 'with' ? self::side_name($c['Side']) . ($c['Label'] !== null && $c['Label'] !== '' ? ' (' . self::h($c['Label']) . ')' : '') : '<span class="bx-muted">Not marked</span>';
				$body .= '<tr' . ($off ? ' class="cp-off"' : '') . '><td>' . self::loop_link($n) . ($off ? '<br /><span class="bx-sub">' . self::h($c['SystemTitle']) . '</span>' : '') . '</td><td data-l="Marked">' . $label . '</td>' .
					'<td data-l="Started">' . self::started($c['StartedOn']) . '</td><td data-l="Use as"><span class="cp-opts" role="radiogroup" aria-label="Loop ' . $n . '">' . $radios . '</span>' .
					($off ? '<br /><span class="bx-sub">' . self::h(self::NOT_OFFERED[$c['Why']]) . '</span>' : '') . '</td></tr>';
			}
		}
		if($body === '')
		{
			return '';
		}
		return '<section class="bx-card bx-card--flush" id="pick"><div class="bx-card__head"><h2 class="bx-h2">Pick the loops</h2><span class="bx-sub">Choose what each loop is for, then compare again</span></div>' .
			'<form action="?compare/' . (int)$no . '" method="post">' . write_token_in_form() . '<input type="hidden" name="pick" value="1" />' .
			'<div class="bx-table-wrap" role="region" aria-label="Pick the loops" tabindex="0"><table class="bx-table lp-cards"><thead><tr><th>Loop</th><th>Marked</th><th>Started</th><th>Use as</th></tr></thead><tbody>' . $body . '</tbody></table></div>' .
			'<p class="cp-pickbar"><input type="submit" class="bx-btn bx-btn--primary" value="Compare these loops" /> <a class="bx-btn" href="?compare/' . (int)$no . '">Start over</a></p></form></section>';
	}

	// ---- the page ----

	protected static function loop_link($no)
	{
		return '<a href="?loops/' . (int)$no . '">Loop ' . (int)$no . '</a>';
	}
	protected static function one($account, $anchor, $posted = null)
	{
		$no = (int)$anchor['No'];
		$candidates = phoromatic_loops::candidates($account, $anchor);
		$pick = $posted === null || $posted === false ? phoromatic_compare_input::pick($account, $anchor) : phoromatic_compare_input::pick_from($candidates, $posted);
		$manual = !empty($pick['manual']);
		$in = phoromatic_compare_input::load($account, $pick);
		$r = phoromatic_compare::compare($in['sides']);
		$units = $in['units'];

		$main = '<nav class="bx-crumbs" aria-label="Breadcrumb"><a href="?results">Results</a><a href="?loops">Loops</a><a href="?loops/' . $no . '">Loop ' . $no . '</a><span aria-current="page">Compare</span></nav>';
		$main .= '<div class="bx-pagehead"><div><h1 class="bx-title">Without and with</h1><p class="bx-lede">' . self::h($anchor['SuiteTitle']) . ' on ' . self::h($anchor['SystemTitle']) . '</p></div></div>';

		// what is compared
		$lines = '';
		foreach(array('without', 'with') as $side)
		{
			$links = array();
			foreach($pick[$side] as $n)
			{
				$links[] = self::loop_link($n);
			}
			$lines .= '<dt>' . self::side_name($side) . '</dt><dd>' . (empty($links) ? '<span class="bx-muted">No loops</span>' : implode(', ', $links)) .
				($side === 'with' && $pick['label'] !== null && $pick['label'] !== '' ? ' <span class="bx-sub">(' . self::h($pick['label']) . ')</span>' : '') . '</dd>';
		}
		$lines .= $r['state'] === 'refused' ? '' : '<dt>Restarts counted</dt><dd>' . self::restarts($r['sessions']['without']) . ' without, ' . self::restarts($r['sessions']['with']) . ' with</dd>';
		$notes = '';
		if($posted === false)
		{
			$notes .= phoromatic_ui::message('warn', 'Nothing was changed: the form could not be verified (it may have been open too long). The loops are shown as they were before.', '', null, false);
		}
		if($manual && !in_array($no, $pick['without'], true) && !in_array($no, $pick['with'], true))
		{
			$notes .= '<p class="bx-sub">' . self::loop_link($no) . ' is left out of the numbers.</p>';
		}
		else if(!$manual && $anchor['Side'] !== 'without' && $anchor['Side'] !== 'with')
		{
			$notes .= '<p class="bx-sub">' . self::loop_link($no) . ' is not marked Without or With, so it is not in the numbers.</p>';
		}
		if(!empty($pick['mixed']))
		{
			$notes .= '<p class="bx-sub">The With loops have different labels, so they may not be the same software.</p>';
		}
		foreach($in['no_result'] as $n)
		{
			$notes .= '<p class="bx-sub">' . self::loop_link($n) . ' has no stored result yet, so it is not in the numbers.</p>';
		}
		foreach($in['loops'] as $n => $info)
		{
			$l = phoromatic_loops::get($account, $n);
			if($l !== null && !$l['ended'])
			{
				$notes .= '<p class="bx-sub">' . self::loop_link($n) . ' is still running. Its finished runs are counted so far.</p>';
			}
		}
		$main .= '<section class="bx-card"><div class="bx-card__head"><h2 class="bx-h2">What is compared</h2><span class="bx-sub">Same PC, same tests, same way of restarting</span></div><dl class="bx-facts">' . $lines . '</dl>' . $notes . '<p class="bx-sub"><a href="#pick">Change the loops</a></p></section>';
		$picker = self::picker($no, $candidates, $pick);

		if($r['state'] === 'refused')
		{
			$main .= '<section class="bx-card cp-verdict-card"><h2 class="bx-h2 cp-verdict">' . self::h($r['refusal']['headline']) . '</h2><p>' . self::refusal_detail($r['refusal']) . '</p><p class="bx-sub">' . self::h($r['refusal']['next']) . '</p></section>';
			return $main . self::left_out($r) . $picker;
		}
		if($r['state'] === 'not_enough')
		{
			$main .= '<section class="bx-card cp-verdict-card"><h2 class="bx-h2 cp-verdict">' . self::h($r['headline']) . '</h2><p class="bx-sub">' . self::h($r['second_line']) . '</p></section>';
			$main .= self::score_table('Scores so far', 'No verdict yet: the numbers are what the restarts so far gave.', array_merge($r['headlines'], $r['more']), $units);
			$main .= self::usage($r['meter'], $units);
			return $main . self::left_out($r) . $picker;
		}

		foreach($r['headlines'] as $t)
		{
			$u = isset($units[$t['ref']]) ? $units[$t['ref']] : '';
			$n = $t['numbers'];
			$main .= '<section class="bx-card cp-head"><h2 class="bx-h2">' . self::h($t['title']) . '</h2>';
			if($t['headline'] !== null)
			{
				$main .= '<p class="cp-verdict">' . self::h($t['headline']) . '</p>' . ($t['second_line'] !== null ? '<p class="bx-sub cp-second">' . self::h($t['second_line']) . '</p>' : '');
			}
			else
			{
				$main .= '<p class="cp-verdict">Not enough restarts with this test</p><p class="bx-sub cp-second">' . self::restarts($n['sessions_without']) . ' without, ' . self::restarts($n['sessions_with']) . ' with. Each side needs ' . phoromatic_compare::MIN_SESSIONS . '.</p>';
			}
			$main .= '<p class="cp-nums">Without ' . self::with_unit($n['without_value'], $u) . ' (' . self::restarts($n['sessions_without']) . '). With ' . self::with_unit($n['with_value'], $u) . ' (' . self::restarts($n['sessions_with']) . ').</p>';
			$main .= self::chart($n['values'], $u) . '</section>';
		}
		if(empty($r['headlines']))
		{
			$main .= '<section class="bx-card"><p><strong>No scores to compare.</strong></p><p class="bx-sub">None of the counted runs has a score that is not a usage reading.</p></section>';
		}
		$main .= self::score_table('More scores', 'The other scores of the suite, without a verdict.', $r['more'], $units);
		$main .= self::usage($r['meter'], $units);
		return $main . self::left_out($r) . $picker;
	}

	// Without and with for each test, as the PC reported them: no difference, no verdict
	protected static function score_table($title, $note, $rows, $units)
	{
		if(empty($rows))
		{
			return '';
		}
		$body = '';
		foreach($rows as $t)
		{
			$u = isset($units[$t['ref']]) ? $units[$t['ref']] : '';
			$n = $t['numbers'];
			$body .= '<tr><td>' . self::h($t['title']) . '</td><td data-l="Without">' . ($n['sessions_without'] > 0 ? self::with_unit($n['without_value'], $u) . ' <span class="bx-sub">(' . self::restarts($n['sessions_without']) . ')</span>' : '<span class="bx-muted">Not recorded</span>') .
				'</td><td data-l="With">' . ($n['sessions_with'] > 0 ? self::with_unit($n['with_value'], $u) . ' <span class="bx-sub">(' . self::restarts($n['sessions_with']) . ')</span>' : '<span class="bx-muted">Not recorded</span>') . '</td></tr>';
		}
		return '<section class="bx-card bx-card--flush"><div class="bx-card__head"><h2 class="bx-h2">' . self::h($title) . '</h2><span class="bx-sub">' . self::h($note) . '</span></div>' .
			'<div class="bx-table-wrap" role="region" aria-label="' . self::h($title) . '" tabindex="0"><table class="bx-table lp-cards"><thead><tr><th>Test</th><th>Without</th><th>With</th></tr></thead><tbody>' . $body . '</tbody></table></div></section>';
	}
	protected static function usage($meter, $units)
	{
		if(empty($meter))
		{
			return '';
		}
		$body = '';
		foreach($meter as $t)
		{
			$u = isset($units[$t['ref']]) ? $units[$t['ref']] : '';
			$n = $t['numbers'];
			$one = ($n['sessions_without'] > 0) !== ($n['sessions_with'] > 0);
			$body .= '<tr><td>' . self::h($t['title']) . '</td><td data-l="Without">' . ($n['sessions_without'] > 0 ? self::with_unit($n['without_value'], $u) : '<span class="bx-muted">' . ($one ? 'Recorded on one side only' : 'Not recorded') . '</span>') .
				'</td><td data-l="With">' . ($n['sessions_with'] > 0 ? self::with_unit($n['with_value'], $u) : '<span class="bx-muted">' . ($one ? 'Recorded on one side only' : 'Not recorded') . '</span>') . '</td></tr>';
		}
		return '<section class="bx-card bx-card--flush"><div class="bx-card__head"><h2 class="bx-h2">Usage</h2><span class="bx-sub">Readings as the PC reported them. No verdict.</span></div>' .
			'<div class="bx-table-wrap" role="region" aria-label="Usage" tabindex="0"><table class="bx-table lp-cards"><thead><tr><th>Reading</th><th>Without</th><th>With</th></tr></thead><tbody>' . $body . '</tbody></table></div></section>';
	}
	protected static function left_out($r)
	{
		$body = '';
		foreach($r['left_out'] as $x)
		{
			if($x['code'] === 'practice')
			{
				continue;   // a practice run is never in the numbers, by design: it would only be noise here
			}
			$body .= '<tr><td>' . self::loop_link($x['loop']) . '</td><td data-l="Iteration">' . ((int)$x['iteration'] === 0 ? 'Practice' : (int)$x['iteration']) . '</td><td data-l="Side">' . self::side_name($x['side']) . '</td><td>' . self::h($x['reason']) . '</td></tr>';
		}
		if($body === '')
		{
			return '';
		}
		return '<section class="bx-card bx-card--flush"><div class="bx-card__head"><h2 class="bx-h2">Left out of the numbers</h2><span class="bx-sub">Runs that are not counted, and why</span></div>' .
			'<div class="bx-table-wrap" role="region" aria-label="Left out of the numbers" tabindex="0"><table class="bx-table lp-cards"><thead><tr><th>Loop</th><th>Iteration</th><th>Side</th><th>Why</th></tr></thead><tbody>' . $body . '</tbody></table></div></section>';
	}
}

?>
