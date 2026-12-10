<?php

// Unit checks of phoromatic_compare (B10 checkpoint 2.1): the math against numbers made by the software-impact study's impact_calc.py (fixtures/b10_compare_cases.json, made by
// b10_compare_oracle.py), and every row of the wording table. Run by test_b10_compare.py inside the server container (php /bench/tests/private-repo/b10_compare_unit.php);
// it loads the class alone, so it touches no database and no data folder. Prints "  PASS  ..." / "  FAIL  ..." lines.

require('/bench/pts-core/objects/phoromatic/phoromatic_compare.php');

$pass = 0;
$fail = 0;
function check($desc, $ok, $detail = '')
{
	global $pass, $fail;
	if($ok)
	{
		$pass++;
		echo '  PASS  ' . $desc . PHP_EOL;
	}
	else
	{
		$fail++;
		echo '  FAIL  ' . $desc . PHP_EOL;
		if($detail !== '')
		{
			echo '        | ' . substr(is_string($detail) ? $detail : json_encode($detail), 0, 400) . PHP_EOL;
		}
	}
}
function near($a, $b, $tol = 1e-8)
{
	return abs($a - $b) <= $tol * max(1.0, abs($b));
}

$fx = json_decode(file_get_contents(__DIR__ . '/fixtures/b10_compare_cases.json'), true);
check('fixtures load', is_array($fx) && count($fx['cases']) > 20);

// Student t quantiles against the oracle's
$worst = 0.0;
foreach($fx['tppf'] as $row)
{
	$worst = max($worst, abs(phoromatic_compare::t_ppf($row[0], $row[1]) - $row[2]));
}
check('t quantiles agree with the oracle to 1e-9 (worst ' . $worst . ')', $worst < 1e-9);

$seen_cases = array();
foreach($fx['cases'] as $c)
{
	$e = $c['expect'];
	$r = phoromatic_compare::compare($c['sides']);
	$n = $c['name'];
	check($n . ': state ' . $e['state'], $r['state'] === $e['state'], $r['state'] . ' ' . $r['headline']);
	if(isset($e['sessions']))
	{
		check($n . ': sessions', $r['sessions'] == $e['sessions'], $r['sessions']);
	}
	if(isset($e['headline']) && $e['state'] !== 'compared')
	{
		check($n . ': headline', $r['headline'] === $e['headline'], $r['headline']);
	}
	if(isset($e['refusal']))
	{
		check($n . ': refusal code', $r['refusal'] !== null && $r['refusal']['code'] === $e['refusal'] && $r['refusal']['detail'] !== '' && $r['refusal']['next'] !== '', $r['refusal']);
	}
	if(!empty($e['no_verdicts']))
	{
		$bad = array();
		foreach(array_merge($r['headlines'], $r['more']) as $row)
		{
			if($row['headline'] !== null || isset($row['numbers']['slower_pct']))
			{
				$bad[] = $row['ref'];
			}
		}
		check($n . ': numbers, no verdict, no range', empty($bad) && count($r['headlines']) > 0 && $r['headlines'][0]['numbers']['sessions_without'] === 1, $bad);
		check($n . ': not the wrong 11% by trials', strpos($r['headline'], 'Slower') === false);
	}
	if(isset($e['left_out']))
	{
		$have = array();
		foreach($r['left_out'] as $l)
		{
			$have[$l['code']] = isset($have[$l['code']]) ? $have[$l['code']] + 1 : 1;
		}
		ksort($have);
		$want = $e['left_out'];
		ksort($want);
		check($n . ': left out, with a reason each', $have === $want && count(array_filter($r['left_out'], function($l) { return $l['reason'] === '' || $l['reason'] === null; })) === 0, $have);
	}
	if($e['state'] === 'compared' && isset($e['ref']))
	{
		$row = null;
		foreach($r['headlines'] as $h)
		{
			$row = $h['ref'] === $e['ref'] ? $h : $row;
		}
		check($n . ': ' . $e['ref'] . ' is a headline test', $row !== null);
		if($row !== null)
		{
			check($n . ': case ' . $e['case'], $row['case'] === $e['case'], $row['case'] . ' / ' . $row['headline']);
			$seen_cases[$e['case']] = true;
			if(isset($e['headline']))
			{
				check($n . ': headline text', $row['headline'] === $e['headline'], $row['headline']);
			}
			if(isset($e['headline_re']))
			{
				check($n . ': headline text', preg_match('/' . str_replace('/', '\/', $e['headline_re']) . '/u', $row['headline']) === 1, $row['headline']);
			}
			if(array_key_exists('second_line', $e))
			{
				check($n . ': second line', $row['second_line'] === $e['second_line'], $row['second_line']);
			}
			if(isset($e['second_line_re']))
			{
				check($n . ': second line text', preg_match('/' . str_replace('/', '\/', $e['second_line_re']) . '/u', (string)$row['second_line']) === 1, $row['second_line']);
			}
		}
	}
	if(isset($e['meter']))
	{
		check($n . ': meter tests are not headlines', array_map(function($x) { return $x['ref']; }, $r['meter']) === $e['meter'] && array_map(function($x) { return $x['ref']; }, $r['headlines']) === $e['headlines']
			&& array_map(function($x) { return $x['ref']; }, $r['more']) === $e['more'], array(array_map(function($x) { return $x['ref']; }, $r['headlines']), array_map(function($x) { return $x['ref']; }, $r['meter'])));
		$verdicts = 0;
		foreach(array_merge($r['more'], $r['meter']) as $x)
		{
			$verdicts += $x['headline'] !== null ? 1 : 0;
		}
		check($n . ': More scores and the meter have no verdict', $verdicts === 0);
	}
	// the numbers against the oracle's, for every test it made them for
	if(!empty($c['oracle']))
	{
		$rows = array();
		foreach(array_merge($r['headlines'], $r['more'], $r['meter']) as $x)
		{
			$rows[$x['ref']] = $x['numbers'];
		}
		$bad = array();
		foreach($c['oracle'] as $ref => $o)
		{
			$m = isset($rows[$ref]) ? $rows[$ref] : null;
			if($m === null || $m['sessions_without'] !== $o['na'] || $m['sessions_with'] !== $o['nb'] || !near($m['without_value'], $o['without_value']) || !near($m['with_value'], $o['with_value']))
			{
				$bad[] = $ref . ' sessions or values';
				continue;
			}
			if(isset($o['slower_pct']))
			{
				foreach(array('slower_pct' => 'slower_pct', 'low_pct' => 'low_pct', 'high_pct' => 'high_pct', 'noticed_raw' => 'noticed_raw', 'se' => 'se', 'df' => 'df') as $k => $ok)
				{
					if(!isset($m[$k]) || !near($m[$k], $o[$ok]))
					{
						$bad[] = $ref . ' ' . $k . ' ' . (isset($m[$k]) ? $m[$k] : 'missing') . ' vs ' . $o[$ok];
					}
				}
				if(!isset($m['noticed_pct']) || !near($m['noticed_pct'], max(3.0, ceil($o['noticed_raw'] - 1e-9))))
				{
					$bad[] = $ref . ' noticed_pct';
				}
			}
			else if(isset($m['slower_pct']))
			{
				$bad[] = $ref . ' has a range with too few sessions';
			}
		}
		check($n . ': numbers agree with impact_calc.py (' . count($c['oracle']) . ' tests)', empty($bad), $bad);
		if(isset($e['ref']) && isset($c['oracle'][$e['ref']]['confirm_pct']))
		{
			$m = $rows[$e['ref']];
			check($n . ': confirming check agrees with the oracle', isset($m['confirm_pct']) && near($m['confirm_pct'], $c['oracle'][$e['ref']]['confirm_pct']), $m);
		}
	}
}
foreach(array('slower_unconfirmed', 'slower_confirmed', 'changed_by_itself', 'slower_small', 'no_difference', 'varies', 'faster_unconfirmed', 'faster_confirmed', 'faster_small') as $case)
{
	check('wording row reached: ' . $case, isset($seen_cases[$case]));
}
echo PHP_EOL . $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail === 0 ? 0 : 1);
