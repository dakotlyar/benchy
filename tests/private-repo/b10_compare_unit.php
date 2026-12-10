<?php

// Unit checks of phoromatic_compare (B10 checkpoint 2.1; the wording is only "Slower/Faster by X% (a to b)"): the math against numbers made by the software-impact study's impact_calc.py (fixtures/b10_compare_cases.json, made by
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
	check($n . ': state ' . $e['state'], $r['state'] === $e['state'], $r['state']);
	if(isset($e['sessions']))
	{
		check($n . ': sessions', $r['sessions'] == $e['sessions'], $r['sessions']);
	}
	if(isset($e['differences']))
	{
		check($n . ': differences, as facts', $r['differences'] === $e['differences'] && !isset($r['refusal']), $r['differences']);
	}
	if(isset($e['left_reason']))
	{
		$ok = false;
		foreach($r['left_out'] as $l)
		{
			$ok = $ok || $l['reason'] === $e['left_reason'];
		}
		check($n . ': left-out reason', $ok, $r['left_out']);
	}
	if(!empty($e['no_headline']))
	{
		$bad = array();
		foreach(array_merge($r['headlines'], $r['more']) as $row)
		{
			if($row['headline'] !== null || isset($row['numbers']['slower_pct']))
			{
				$bad[] = $row['ref'];
			}
		}
		check($n . ': a side with nothing has no percentage', empty($bad) && count($r['headlines']) > 0, $bad);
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
			if(isset($e['case']))
			{
				check($n . ': case ' . $e['case'], $row['case'] === $e['case'], $row['case'] . ' / ' . $row['headline']);
				$seen_cases[$e['case']] = true;
			}
			if(isset($e['headline']))
			{
				check($n . ': headline text', $row['headline'] === $e['headline'], $row['headline']);
			}
			if(isset($e['headline_re']))
			{
				check($n . ': headline text', preg_match('/' . str_replace('/', '\/', $e['headline_re']) . '/u', $row['headline']) === 1, $row['headline']);
			}
			check($n . ': no second line', !array_key_exists('second_line', $row));
		}
	}
	if(isset($e['more_ref']))
	{
		$row = null;
		foreach($r['more'] as $m)
		{
			$row = $m['ref'] === $e['more_ref'] ? $m : $row;
		}
		check($n . ': ' . $e['more_ref'] . ' in More scores has the same wording', $row !== null && preg_match('/' . str_replace('/', '\/', $e['more_re']) . '/u', (string)$row['headline']) === 1, $row);
	}
	if(isset($e['meter']))
	{
		check($n . ': meter tests are not headlines', array_map(function($x) { return $x['ref']; }, $r['meter']) === $e['meter'] && array_map(function($x) { return $x['ref']; }, $r['headlines']) === $e['headlines']
			&& array_map(function($x) { return $x['ref']; }, $r['more']) === $e['more'], array(array_map(function($x) { return $x['ref']; }, $r['headlines']), array_map(function($x) { return $x['ref']; }, $r['meter'])));
		$verdicts = 0;
		foreach($r['meter'] as $x)
		{
			$verdicts += $x['headline'] !== null ? 1 : 0;
		}
		check($n . ': the meter has no verdict', $verdicts === 0);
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
			if(isset($o['low_pct']))
			{
				foreach(array('slower_pct' => 'slower_pct', 'low_pct' => 'low_pct', 'high_pct' => 'high_pct', 'se' => 'se', 'df' => 'df') as $k => $ok)
				{
					if(!isset($m[$k]) || !near($m[$k], $o[$ok]))
					{
						$bad[] = $ref . ' ' . $k . ' ' . (isset($m[$k]) ? $m[$k] : 'missing') . ' vs ' . $o[$ok];
					}
				}
			}
			else if(isset($o['slower_pct']))
			{
				if(isset($m['low_pct']) || !isset($m['slower_pct']) || !near($m['slower_pct'], $o['slower_pct']))
				{
					$bad[] = $ref . ' point alone';
				}
			}
			else if(isset($m['slower_pct']))
			{
				$bad[] = $ref . ' has a percentage without sessions on both sides';
			}
		}
		check($n . ': numbers agree with impact_calc.py (' . count($c['oracle']) . ' tests)', empty($bad), $bad);
	}
}
// the wording itself, from a point and a range
$v = array(array(array(0.0, -1.0, 1.0), 'Slower by 0.0% (' . phoromatic_compare::MINUS . '1.0 to 1.0)'), array(array(7.2, 5.4, 9.1), 'Slower by 7% (5 to 9)'), array(array(-7.2, -9.1, -5.4), 'Faster by 7% (5 to 9)'),
	array(array(2.0, -1.0, 5.0), 'Slower by 2% (' . phoromatic_compare::MINUS . '1 to 5)'), array(array(7.2, null, null), 'Slower by 7%'), array(array(-0.2, null, null), 'Faster by 0.2%'),
	array(array(-2.0, -3.0, 1.0), 'Faster by 2% (' . phoromatic_compare::MINUS . '1 to 3)'), array(array(7.4, 7.2, 7.3), 'Slower by 7.4% (7.2 to 7.3)'));
foreach($v as $row)
{
	check('verdict ' . $row[1], phoromatic_compare::verdict($row[0][0], $row[0][1], $row[0][2]) === $row[1], phoromatic_compare::verdict($row[0][0], $row[0][1], $row[0][2]));
}
foreach(array('slower', 'faster') as $case)
{
	check('wording row reached: ' . $case, isset($seen_cases[$case]));
}
echo PHP_EOL . $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail === 0 ? 0 : 1);
