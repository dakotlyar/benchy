<?php

/*
	Benchy
	phoromatic_compare.php: Baseline mode comparison (B10, checkpoint 2.1): the math and the wording of "without" against "with", and nothing else. No HTML and no SQL: the pages
	load loops and results (phoromatic_loops) and hand them in; picking the two sides is the caller's.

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

// The formulas are the ones of the software-impact study's impact_calc.py, which is the test oracle (tests/private-repo/b10_compare_unit.php checks against numbers it made):
// every trial set is averaged as logarithms, the iterations that share a boot ID are one session, the sides are compared on the session values with a 95% Welch range, and
// "would have noticed" is (t0.975 + t0.80) x standard error.
//
// compare($sides) takes
//   array('without' => array($loop, ...), 'with' => array($loop, ...))
// a loop is
//   array('no' => 14, 'label' => '...', 'kind' => 'restart'|'session', 'system_id' => '..', 'machine_id' => '..', 'tests_sha256' => '..', 'engine' => '0.19.0',
//         'cpu' => '..', 'gpu' => '..', 'memory_mb' => 32768, 'iterations' => array($iteration, ...))
// an iteration is
//   array('iteration' => 1, 'status' => 'counted'|'practice'|'failed'|'left_out'|'result_deleted', 'reason' => engine reason code or null, 'boot_id' => '..', 'boot_on' => unix time,
//         'fresh' => true, 'env' => array('os_build' => .., 'power_source' => .., 'power_mode' => .., 'office' => ..|null, 'edge' => ..|null, 'locked' => false),
//         'tests' => array(array('ref' => 'benchy/photocraft', 'title' => 'PhotoCraft', 'better' => 'HIB'|'LIB', 'meter' => false, 'trials' => array(2608.0, 2601.0, 2596.0)), ...))
// the field names of phoromatic_loops::get() rows (Iteration, Status, Reason, BootID, BootOn, Fresh, env) are mapped by the caller. 'tests' is in the suite's order; an iteration whose
// result is not stored has none. Everything that is shown comes back in the result (see compare()); text the person typed (a loop's label) is not touched here and must be escaped by the page.

class phoromatic_compare
{
	const MIN_SESSIONS = 3;       // sessions needed on each side for a verdict
	const FLOOR_PCT = 3.0;        // "would have noticed" is never shown below this, and a difference under it is "could be the night"
	const CANT_TELL_PCT = 10.0;   // would have noticed this much or more: "this PC varies too much"
	const CHECK_PCT = 3.0;        // the confirming check: two "without" groups this far apart mean the PC changed by itself
	const HEADLINES = 3;          // the suite's first three tests (meter tests not counted)

	const MINUS = "\xE2\x88\x92";   // U+2212, as the design writes "(−1 to +1)"

	// What is refused outright (the loop says it), as loop field => the end of the sentence "Can't compare: ..."
	const OUTRIGHT = array(
		array('system_id', 'these are different PCs'), array('machine_id', 'these are different PCs'), array('tests_sha256', 'the test list changed'),
		array('kind', 'one side restarted the PC and the other did not'), array('engine', 'Benchy was updated'), array('cpu', 'the processor changed'),
		array('gpu', 'the graphics changed'), array('memory_mb', 'the memory size changed'));
	// What is left out one by one and, if the two sides as a whole differ, refused: the iteration's env key => (the end of the sentence, the name used when leaving one out)
	const SETUP = array(
		'os_build' => array('the Windows build changed', 'Windows build'), 'power_source' => array('the power source changed', 'Power source'),
		'power_mode' => array('the power mode changed', 'Power mode'), 'office' => array('Office changed', 'Office'), 'edge' => array('Edge changed', 'Edge'),
		'locked' => array('the PC was locked on one side only', 'Locked or unlocked'));

	// Why an iteration is not in the numbers
	const WHY = array('practice' => 'Practice run.', 'failed' => 'The run failed.', 'left_out' => 'Left out by the PC.', 'result_deleted' => 'Its result was deleted.',
		'no_result' => 'No result is stored for it.', 'not_fresh' => 'It did not start right after a restart.', 'no_boot' => 'The PC did not say which start-up it ran after.',
		'no_scores' => 'It has no scores.');

	// ---- Student t (no extension: the regularized incomplete beta by continued fraction, the quantile by bisection, as the oracle does) ----

	protected static function lgamma($x)
	{
		static $c = array(0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059, 12.507343278686905, -0.13857109526572012,
			9.9843695780195716e-6, 1.5056327351493116e-7);
		$x -= 1.0;   // callers pass x >= 0.5 only (a, b and a + b of the t distribution)
		$a = $c[0];
		$t = $x + 7.5;
		for($i = 1; $i < 9; $i++)
		{
			$a += $c[$i] / ($x + $i);
		}
		return 0.5 * log(2.0 * M_PI) + ($x + 0.5) * log($t) - $t + log($a);
	}
	protected static function betacf($a, $b, $x)
	{
		$tiny = 1e-300;
		$qab = $a + $b;
		$qap = $a + 1.0;
		$qam = $a - 1.0;
		$c = 1.0;
		$d = 1.0 - $qab * $x / $qap;
		$d = 1.0 / (abs($d) > $tiny ? $d : $tiny);
		$h = $d;
		for($m = 1; $m < 400; $m++)
		{
			$m2 = 2 * $m;
			$aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
			$d = 1.0 + $aa * $d;
			$d = 1.0 / (abs($d) > $tiny ? $d : $tiny);
			$c = 1.0 + $aa / $c;
			$c = abs($c) > $tiny ? $c : $tiny;
			$h *= $d * $c;
			$aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
			$d = 1.0 + $aa * $d;
			$d = 1.0 / (abs($d) > $tiny ? $d : $tiny);
			$c = 1.0 + $aa / $c;
			$c = abs($c) > $tiny ? $c : $tiny;
			$delta = $d * $c;
			$h *= $delta;
			if(abs($delta - 1.0) < 1e-15)
			{
				break;
			}
		}
		return $h;
	}
	protected static function betainc($a, $b, $x)
	{
		if($x <= 0.0)
		{
			return 0.0;
		}
		if($x >= 1.0)
		{
			return 1.0;
		}
		$front = exp(self::lgamma($a + $b) - self::lgamma($a) - self::lgamma($b) + $a * log($x) + $b * log(1.0 - $x));
		if($x < ($a + 1.0) / ($a + $b + 2.0))
		{
			return $front * self::betacf($a, $b, $x) / $a;
		}
		return 1.0 - $front * self::betacf($b, $a, 1.0 - $x) / $b;
	}
	public static function t_cdf($t, $df)
	{
		$x = $df / ($df + $t * $t);
		$tail = 0.5 * self::betainc($df / 2.0, 0.5, $x);   // P(T > |t|)
		return $t > 0 ? 1.0 - $tail : $tail;
	}
	// Quantile of Student's t with df degrees of freedom (df may be fractional), 0 < p < 1
	public static function t_ppf($p, $df)
	{
		if($p == 0.5)
		{
			return 0.0;
		}
		if($p < 0.5)
		{
			return -self::t_ppf(1.0 - $p, $df);
		}
		$lo = 0.0;
		$hi = 1.0;
		while(self::t_cdf($hi, $df) < $p)
		{
			$hi *= 2.0;
			if($hi > 1e12)
			{
				break;
			}
		}
		for($i = 0; $i < 200; $i++)
		{
			$mid = 0.5 * ($lo + $hi);
			if(self::t_cdf($mid, $df) < $p)
			{
				$lo = $mid;
			}
			else
			{
				$hi = $mid;
			}
			if($hi - $lo < 1e-13 * max(1.0, $hi))
			{
				break;
			}
		}
		return 0.5 * ($lo + $hi);
	}

	// ---- statistics on lists of log values ----

	protected static function mean($xs)
	{
		return array_sum($xs) / count($xs);
	}
	protected static function sd($xs)
	{
		$n = count($xs);
		$m = self::mean($xs);
		$s = 0.0;
		foreach($xs as $x)
		{
			$s += ($x - $m) * ($x - $m);
		}
		return sqrt($s / ($n - 1));
	}
	// 95% Welch range of mean(b) - mean(a); both lists need two values or more
	public static function welch($a, $b)
	{
		$na = count($a);
		$nb = count($b);
		$va = pow(self::sd($a), 2);
		$vb = pow(self::sd($b), 2);
		$se2 = $va / $na + $vb / $nb;
		$se = sqrt($se2);
		$diff = self::mean($b) - self::mean($a);
		if($se == 0)
		{
			return array('diff' => $diff, 'se' => 0.0, 'df' => INF, 't975' => 1.959964, 't80' => 0.841621);
		}
		$df = $se2 * $se2 / (pow($va / $na, 2) / ($na - 1) + pow($vb / $nb, 2) / ($nb - 1));
		return array('diff' => $diff, 'se' => $se, 'df' => $df, 't975' => self::t_ppf(0.975, $df), 't80' => self::t_ppf(0.80, $df));
	}
	// A log difference as the percent slower: for timings (lower is better) a rise is slower, for scores (higher is better "HIB") a fall is
	public static function slower_pct($logdiff, $better)
	{
		return $better === 'HIB' ? (1.0 - exp($logdiff)) * 100.0 : (exp($logdiff) - 1.0) * 100.0;
	}
	// The numbers of one test for lists of session values (log): the point, the range (slower as positive) and "would have noticed", all in percent
	public static function numbers($a, $b, $better)
	{
		$w = self::welch($a, $b);
		$lo = $w['diff'] - $w['t975'] * $w['se'];
		$hi = $w['diff'] + $w['t975'] * $w['se'];
		$mdd = ($w['t975'] + $w['t80']) * $w['se'];
		$s_lo = self::slower_pct($lo, $better);
		$s_hi = self::slower_pct($hi, $better);
		return array('point' => self::slower_pct($w['diff'], $better), 'low' => min($s_lo, $s_hi), 'high' => max($s_lo, $s_hi), 'noticed' => (exp($mdd) - 1.0) * 100.0,
			'se' => $w['se'], 'df' => $w['df'], 't975' => $w['t975'], 't80' => $w['t80']);
	}

	// ---- wording ----

	protected static function whole($v)
	{
		return (int)round($v);
	}
	protected static function signed($v)
	{
		$n = self::whole($v);
		return $n > 0 ? '+' . $n : ($n < 0 ? self::MINUS . abs($n) : '0');
	}
	// The headline, the second line and the case code for numbers of one test (see numbers()), the confirming check (null: not run yet, else its difference in percent) and the spread
	// of the PC's own sessions (the biggest gap between two session values on one side, percent)
	protected static function verdict($n, $check, $spread)
	{
		$noticed = max(self::FLOOR_PCT, ceil($n['noticed'] - 1e-9));
		if($n['low'] > 0 || $n['high'] < 0)
		{
			$slower = $n['low'] > 0;
			$p = $slower ? $n['point'] : -$n['point'];
			$lo = $slower ? $n['low'] : -$n['high'];
			$hi = $slower ? $n['high'] : -$n['low'];
			$d = (self::whole($p) === 0 || self::whole($lo) === self::whole($hi)) ? 1 : 0;   // a point that rounds to 0%, or a range whose ends round to the same number, is shown with one decimal, point and range (display only)
			$text = ($slower ? 'Slower by ' : 'Faster by ') . number_format($p, $d, '.', '') . '% (' . number_format($lo, $d, '.', '') . ' to ' . number_format($hi, $d, '.', '') . ')';
			$name = $slower ? 'slower' : 'faster';
			if($p >= self::FLOOR_PCT)
			{
				if($check !== null && abs($check) >= self::CHECK_PCT)
				{
					return array('changed_by_itself', 'Can\'t tell: this PC changed by itself', 'The two "without" sides differ by ' . self::whole(abs($check)) . '%, so the software isn\'t the only thing that changed.');
				}
				if($check === null)
				{
					return array($name . '_unconfirmed', $text, 'Not confirmed yet');
				}
				return array($name . '_confirmed', $text, $slower ? null : 'Check this: new software rarely speeds a PC up.');
			}
			return array($name . '_small', $text . ', but it could be the night', 'Two nights can differ by this much with nothing installed.');
		}
		if($noticed >= self::CANT_TELL_PCT)
		{
			return array('varies', 'Can\'t tell: this PC varies too much', 'Its speed changed by up to ' . self::whole($spread) . '% from one restart to the next.');
		}
		return array('no_difference', 'No measurable difference (' . self::signed($n['low']) . ' to ' . self::signed($n['high']) . ')', 'We would have noticed about ' . (int)$noticed . '% or more.');
	}

	// ---- reading the sides ----

	// The value that most iterations of a side have for a fact (a tie goes to the later iteration's value); the facts are compared as text, null as "none"
	protected static function dominant($values)
	{
		$count = array();
		$last = array();
		foreach($values as $i => $v)
		{
			$k = self::key($v);
			$count[$k] = isset($count[$k]) ? $count[$k] + 1 : 1;
			$last[$k] = $i;
		}
		arsort($count);
		$best = max($count);
		$pick = null;
		foreach($count as $k => $c)
		{
			if($c === $best && ($pick === null || $last[$k] > $last[$pick]))
			{
				$pick = $k;
			}
		}
		return $pick;
	}
	protected static function key($v)
	{
		return $v === null ? '' : (is_bool($v) ? ($v ? 'locked' : 'unlocked') : (string)$v);
	}
	protected static function shown($k)
	{
		return $k === '' ? 'none' : $k;
	}
	protected static function refusal($code, $end, $without, $with)
	{
		return array('code' => $code, 'headline' => 'Can\'t compare: ' . $end, 'detail' => 'Without: ' . self::shown($without) . '. With: ' . self::shown($with) . '.',
			'next' => 'Run both sides again after the PC is set up the same way.');
	}
	// The session value of one test in one iteration (mean of the logs of its trials), or null
	protected static function iteration_value($trials)
	{
		if(!is_array($trials) || empty($trials))
		{
			return null;
		}
		$s = 0.0;
		foreach($trials as $t)
		{
			if(!(is_int($t) || is_float($t)) || !is_finite($t) || $t <= 0)
			{
				return null;
			}
			$s += log($t);
		}
		return $s / count($trials);
	}

	// The comparison. Returns
	//   state        'refused' | 'not_enough' | 'compared'
	//   headline, second_line, refusal   for 'refused' and 'not_enough' (null when compared; then each headline test has its own below)
	//   sessions     array('without' => n, 'with' => n): sessions that are in the numbers
	//   left_out     array(array('side', 'loop', 'iteration', 'code', 'reason'), ...): every iteration that is not in the numbers, and why
	//   headlines    one entry per headline test (the first three tests that are not meters): ref, title, better, case, headline, second_line, numbers
	//   more         the other tests, same numbers, no verdict
	//   meter        tests whose main score is a meter reading (Quiet window): numbers, no verdict, for the usage section
	// 'numbers' is array(sessions_without, sessions_with, without_value, with_value (the geometric means, in the test's own unit), values (each side's session values, in the test's
// own unit, for the page's dot chart: added in 2.2, nothing else changed), and when both sides have 3 sessions or more:
	// slower_pct, low_pct, high_pct (the range, slower as positive), noticed_pct (shown, 3 or more), noticed_raw, se, df), and for a headline test with a verdict also confirm_pct (the
	// "without" groups compared, or null when the check could not run) and spread_pct.
	public static function compare($sides)
	{
		$out = array('state' => 'compared', 'headline' => null, 'second_line' => null, 'refusal' => null, 'sessions' => array('without' => 0, 'with' => 0), 'left_out' => array(),
			'headlines' => array(), 'more' => array(), 'meter' => array());
		$loops = array();
		foreach(array('without', 'with') as $side)
		{
			$loops[$side] = isset($sides[$side]) && is_array($sides[$side]) ? array_values($sides[$side]) : array();
		}

		// Refused outright: one value for each of these over every loop of both sides
		foreach(self::OUTRIGHT as $o)
		{
			$seen = array();
			foreach($loops as $side => $list)
			{
				foreach($list as $l)
				{
					$seen[$side][self::key(isset($l[$o[0]]) ? $l[$o[0]] : null)] = true;
				}
			}
			$all = array_keys((isset($seen['without']) ? $seen['without'] : array()) + (isset($seen['with']) ? $seen['with'] : array()));
			if(count($all) > 1)
			{
				$a = isset($seen['without']) ? implode(', ', array_map(function($k) { return self::shown($k); }, array_keys($seen['without']))) : '';
				$b = isset($seen['with']) ? implode(', ', array_map(function($k) { return self::shown($k); }, array_keys($seen['with']))) : '';
				$out['refusal'] = self::refusal($o[0], $o[1], $a, $b);
				return self::refused($out);
			}
		}

		// Leave out: practice, failed, interrupted, deleted, not fresh, no start-up
		$use = array('without' => array(), 'with' => array());
		$order = array();     // the suite's tests in order: ref => array(title, better, meter)
		foreach($loops as $side => $list)
		{
			foreach($list as $l)
			{
				$no = isset($l['no']) ? (int)$l['no'] : 0;
				$its = isset($l['iterations']) && is_array($l['iterations']) ? $l['iterations'] : array();
				foreach($its as $it)
				{
					$left = function($code) use (&$out, $side, $no, $it)
					{
						$out['left_out'][] = array('side' => $side, 'loop' => $no, 'iteration' => (int)$it['iteration'], 'code' => $code,
							'reason' => ($code === 'left_out' && !empty($it['reason']) && class_exists('phoromatic_loops') ? phoromatic_loops::reason_text($it['reason']) : self::WHY[$code]));
					};
					$status = isset($it['status']) ? $it['status'] : '';
					$tests = isset($it['tests']) && is_array($it['tests']) ? $it['tests'] : array();
					foreach($tests as $t)
					{
						if(isset($t['ref']) && !isset($order[$t['ref']]))
						{
							$order[$t['ref']] = array('title' => isset($t['title']) ? $t['title'] : $t['ref'], 'better' => isset($t['better']) ? $t['better'] : 'LIB', 'meter' => !empty($t['meter']));
						}
					}
					if($status === 'practice' || $status === 'failed' || $status === 'left_out' || $status === 'result_deleted')
					{
						$left($status);
					}
					else if($status !== 'counted')
					{
						$left('left_out');
					}
					else if(empty($tests))
					{
						$left('no_result');
					}
					else if(empty($it['boot_id']))
					{
						$left('no_boot');
					}
					else if(empty($it['fresh']))
					{
						$left('not_fresh');
					}
					else
					{
						$use[$side][] = array('loop' => $no, 'it' => $it);
					}
				}
			}
		}

		// Left out one by one: an iteration whose setup differs from most of its side
		foreach($use as $side => $rows)
		{
			foreach(array_keys(self::SETUP) as $fact)
			{
				if(count($rows) < 2)
				{
					break;
				}
				$vals = array();
				foreach($rows as $i => $r)
				{
					$vals[$i] = isset($r['it']['env'][$fact]) ? $r['it']['env'][$fact] : null;
				}
				$major = self::dominant($vals);
				foreach($rows as $i => $r)
				{
					if(self::key($vals[$i]) !== $major)
					{
						$out['left_out'][] = array('side' => $side, 'loop' => $r['loop'], 'iteration' => (int)$r['it']['iteration'], 'code' => 'setup_' . $fact,
							'reason' => self::SETUP[$fact][1] . ' (' . self::shown(self::key($vals[$i])) . ') differs from most of this side (' . self::shown($major) . ').');
						unset($rows[$i]);
					}
				}
			}
			$use[$side] = array_values($rows);
		}

		// Sessions: iterations that share a boot ID
		$sess = array('without' => array(), 'with' => array());
		foreach($use as $side => $rows)
		{
			foreach($rows as $r)
			{
				$id = (string)$r['it']['boot_id'];
				if(!isset($sess[$side][$id]))
				{
					$sess[$side][$id] = array('on' => null, 'its' => array());
				}
				$on = isset($r['it']['boot_on']) && is_numeric($r['it']['boot_on']) ? (int)$r['it']['boot_on'] : null;
				if($on !== null && ($sess[$side][$id]['on'] === null || $on < $sess[$side][$id]['on']))
				{
					$sess[$side][$id]['on'] = $on;
				}
				$sess[$side][$id]['its'][] = $r['it'];
			}
			$out['sessions'][$side] = count($sess[$side]);
		}

		// The two sides as a whole (the dominant value of each side); a side with nothing in it is "not enough", not different
		if($out['sessions']['without'] > 0 && $out['sessions']['with'] > 0)
		{
			foreach(self::SETUP as $fact => $words)
			{
				$d = array();
				foreach($use as $side => $rows)
				{
					$vals = array();
					foreach($rows as $i => $r)
					{
						$vals[$i] = isset($r['it']['env'][$fact]) ? $r['it']['env'][$fact] : null;
					}
					$d[$side] = self::dominant($vals);
				}
				if($d['without'] !== $d['with'])
				{
					$out['refusal'] = self::refusal($fact, $words[0], $d['without'], $d['with']);
					return self::refused($out);
				}
			}
		}

		// Fewer than 3 sessions on a side: numbers, no verdict
		$short = $out['sessions']['without'] < self::MIN_SESSIONS || $out['sessions']['with'] < self::MIN_SESSIONS;
		if($short)
		{
			$a = min(self::MIN_SESSIONS, $out['sessions']['without']);
			$b = min(self::MIN_SESSIONS, $out['sessions']['with']);
			$out['state'] = 'not_enough';
			$out['headline'] = 'Not enough restarts: ' . ($a === $b ? $a . ' of ' . self::MIN_SESSIONS . ' on each side' : $a . ' of ' . self::MIN_SESSIONS . ' without, ' . $b . ' of ' . self::MIN_SESSIONS . ' with');
			$out['second_line'] = 'Restart the PC and run the loop again until each side has ' . self::MIN_SESSIONS . ' restarts. Runs after the same restart count as one.';
		}

		// Per test
		$heads = 0;
		$last_with = null;
		foreach($sess['with'] as $s)
		{
			if($s['on'] !== null && ($last_with === null || $s['on'] > $last_with))
			{
				$last_with = $s['on'];
			}
		}
		foreach($order as $ref => $info)
		{
			$vals = array('without' => array(), 'with' => array());   // boot ID => log value
			$when = array();
			foreach($sess as $side => $list)
			{
				foreach($list as $id => $s)
				{
					$iv = array();
					foreach($s['its'] as $it)
					{
						foreach($it['tests'] as $t)
						{
							if(isset($t['ref']) && $t['ref'] === $ref && ($v = self::iteration_value(isset($t['trials']) ? $t['trials'] : null)) !== null)
							{
								$iv[] = $v;
							}
						}
					}
					if(!empty($iv))
					{
						$vals[$side][$id] = self::mean($iv);
						$when[$side][$id] = $s['on'];
					}
				}
			}
			$better = $info['better'] === 'HIB' ? 'HIB' : 'LIB';
			$na = count($vals['without']);
			$nb = count($vals['with']);
			$row = array('ref' => $ref, 'title' => $info['title'], 'better' => $better, 'case' => null, 'headline' => null, 'second_line' => null,
				'numbers' => array('sessions_without' => $na, 'sessions_with' => $nb, 'without_value' => $na ? exp(self::mean($vals['without'])) : null, 'with_value' => $nb ? exp(self::mean($vals['with'])) : null,
				'values' => array('without' => array_map('exp', array_values($vals['without'])), 'with' => array_map('exp', array_values($vals['with'])))));
			if($na >= self::MIN_SESSIONS && $nb >= self::MIN_SESSIONS)
			{
				$n = self::numbers(array_values($vals['without']), array_values($vals['with']), $better);
				$row['numbers'] += array('slower_pct' => $n['point'], 'low_pct' => $n['low'], 'high_pct' => $n['high'], 'noticed_raw' => $n['noticed'],
					'noticed_pct' => max(self::FLOOR_PCT, ceil($n['noticed'] - 1e-9)), 'se' => $n['se'], 'df' => $n['df']);
			}
			if($info['meter'])
			{
				$out['meter'][] = $row;
				continue;
			}
			if($heads < self::HEADLINES)
			{
				$heads++;
				if(!$short && isset($n) && $na >= self::MIN_SESSIONS && $nb >= self::MIN_SESSIONS)
				{
					// The confirming check: three "without" sessions later than the last "with" one, against the earlier ones
					$check = null;
					if($last_with !== null)
					{
						$early = array();
						$late = array();
						foreach($vals['without'] as $id => $v)
						{
							$on = $when['without'][$id];
							if($on === null)
							{
								$early = array();
								$late = array();
								break;
							}
							if($on > $last_with)
							{
								$late[] = $v;
							}
							else
							{
								$early[] = $v;
							}
						}
						if(count($late) >= self::MIN_SESSIONS && count($early) >= self::MIN_SESSIONS)
						{
							$check = self::slower_pct(self::welch($early, $late)['diff'], $better);
						}
					}
					$spread = 0.0;
					foreach($vals as $list)
					{
						if(count($list) > 1)
						{
							$spread = max($spread, (exp(max($list) - min($list)) - 1.0) * 100.0);
						}
					}
					list($case, $head, $second) = self::verdict($n, $check, $spread);
					$row['case'] = $case;
					$row['headline'] = $head;
					$row['second_line'] = $second;
					$row['numbers']['confirm_pct'] = $check;
					$row['numbers']['spread_pct'] = $spread;
				}
				else
				{
					$row['case'] = 'not_enough';
				}
				$out['headlines'][] = $row;
			}
			else
			{
				$out['more'][] = $row;
			}
			unset($n);
		}
		return $out;
	}
	protected static function refused($out)
	{
		$out['state'] = 'refused';
		$out['headline'] = $out['refusal']['headline'];
		$out['second_line'] = $out['refusal']['detail'] . ' ' . $out['refusal']['next'];
		return $out;
	}
}

?>
