<?php

/*
	Benchy
	phoromatic_compare_input.php: Baseline mode comparison (B10, checkpoint 2.2): the loops a comparison starts from and what phoromatic_compare is handed. No math and no HTML here.

	The loops come from phoromatic_loops (every read there is bound to the signed-in account), and a result is read from the folder of the account and upload id that
	loop's own iteration row names, never from anything in the address. A result that cannot be read leaves its iteration without scores ("No result is stored for it").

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

class phoromatic_compare_input
{
	const MAX_RESULT_BYTES = 4194304;   // a stored native result is read up to this size
	// Tests whose scores are meter readings (usage), not the speed of the PC: shown under usage, never as a headline
	const METER_REFS = array('benchy/quiet-window');
	const MAX_USAGE_BYTES = 262144;     // a run's usage object is read up to this size (C3)
	const MAX_WATCH = 16;               // watch entries read from a run (C3)

	// The default pick from one loop (picking by hand is checkpoint 2.3): the loops on the same PC, test list and kind, "without" loops against the "with" loops that
	// carry the newest "with" loop's label. Returns array('without' => array(LoopNo...), 'with' => array(LoopNo...), 'label' => the label or null)
	public static function pick($account_id, $loop)
	{
		$peers = phoromatic_loops::peers($account_id, $loop);
		$label = null;
		foreach($peers as $p)
		{
			if($p['Side'] === 'with')
			{
				$label = $p['Label'];   // newest first: the first "with" is the newest
				break;
			}
		}
		$pick = array('without' => array(), 'with' => array(), 'label' => $label);
		foreach(array_reverse($peers) as $p)   // oldest first
		{
			if($p['Side'] === 'without')
			{
				$pick['without'][] = $p['No'];
			}
			else if($p['Label'] === $label)
			{
				$pick['with'][] = $p['No'];
			}
		}
		return $pick;
	}

	// The pick a person made in the picker: $posted is the posted side[] field (LoopNo => 'without' | 'with' | anything else for leave out). Only loops that are candidates of this
	// loop (this account's, same PC, test list and kind) can be in it: any other number, and any other word, is leave out. Same shape as pick(), plus 'manual' => true and
	// 'mixed' => true when the With loops carry different labels (then 'label' is null).
	public static function pick_from($candidates, $posted)
	{
		$pick = array('without' => array(), 'with' => array(), 'label' => null, 'manual' => true, 'mixed' => false);
		$labels = array();
		foreach(array_reverse($candidates['same']) as $c)   // oldest first
		{
			$say = is_array($posted) && isset($posted[$c['No']]) && is_string($posted[$c['No']]) ? $posted[$c['No']] : '';
			if($say === 'without' || $say === 'with')
			{
				$pick[$say][] = $c['No'];
				if($say === 'with')
				{
					$labels[(string)$c['Label']] = true;
				}
			}
		}
		if(count($labels) === 1)
		{
			$l = (string)key($labels);
			$pick['label'] = $l === '' ? null : $l;
		}
		$pick['mixed'] = count($labels) > 1;
		return $pick;
	}

	// What phoromatic_compare::compare() takes, for these loop numbers of this account. Returns
	//   sides     array('without' => array(loop...), 'with' => array(loop...))
	//   units     test key => the unit its result gave
	//   loops     LoopNo => array('label', 'side', 'system') for the loops that are in the sides
	//   no_result LoopNos that have no stored result yet (they are not in the sides: there is nothing to say about their PC)
	public static function load($account_id, $pick)
	{
		$out = array('sides' => array('without' => array(), 'with' => array()), 'units' => array(), 'loops' => array(), 'no_result' => array(), 'watch' => array('without' => array(), 'with' => array()));
		foreach(array('without', 'with') as $side)
		{
			foreach($pick[$side] as $no)
			{
				if(($l = phoromatic_loops::get($account_id, (int)$no)) === null)
				{
					continue;
				}
				$titles = phoromatic_loops::test_titles($account_id, $l['SystemID']);
				$loop = self::map_loop($account_id, $l, $titles, $out['units']);
				if($loop === null)
				{
					$out['no_result'][] = (int)$l['No'];
					continue;
				}
				$out['sides'][$side][] = $loop;
				foreach($loop['watch'] as $w)
				{
					$out['watch'][$side][] = $w;
				}
				$out['loops'][(int)$l['No']] = array('label' => $l['Label'], 'side' => $side, 'system' => $l['SystemTitle']);
			}
		}
		return $out;
	}

	// One loop as phoromatic_compare wants it, or null when none of its iterations has a stored result
	protected static function map_loop($account_id, $l, $titles, &$units)
	{
		$facts = null;
		$its = array();
		$watch = array();
		foreach($l['iterations'] as $i)
		{
			$tests = array();
			if($i['Status'] === 'counted' && $i['UploadID'] !== null && $i['PPRID'] !== null)
			{
				$run = self::read_run($account_id, (int)$i['UploadID']);
				if($run !== null)
				{
					$facts = self::facts($run);
					$tests = self::tests($run, $titles, $units);
					$w = self::watch($run);
					if(!empty($w))
					{
						$watch[] = $w;
					}
				}
			}
			$it = array('iteration' => (int)$i['Iteration'], 'status' => (string)$i['Status'], 'reason' => $i['Reason'], 'boot_id' => $i['BootID'],
				'boot_on' => $i['BootOn'] === null ? null : (int)$i['BootOn'], 'fresh' => (int)$i['Fresh'] === 1, 'env' => $i['env'], 'tests' => $tests);
			$its[] = $it;
		}
		if($facts === null)
		{
			return null;
		}
		return array('no' => (int)$l['No'], 'label' => (string)$l['Label'], 'kind' => $l['Kind'], 'system_id' => $l['SystemID'], 'machine_id' => $facts['machine_id'],
			'tests_sha256' => $l['TestsHash'], 'engine' => $l['Engine'], 'cpu' => $facts['cpu'], 'gpu' => $facts['gpu'], 'memory_mb' => $facts['memory_mb'], 'iterations' => $its, 'watch' => $watch);
	}

	// Watched programs of one run (the usage meter's windows): array(entry number (1 to 16, the place in the list; the PC's names for them stay out) => array('cpu', 'mem', 'disk' =>
	// the mean of the readings over the run's counted trials, or null when there is none)). Only windows of a counted trial that are not void; a reading that is not a finite
	// number in range is no reading. A usage object over 256 KB is not read. Nothing else of it (labels, warnings, reasons) is kept.
	protected static function watch($run)
	{
		if(!isset($run['usage']['windows']) || !is_array($run['usage']['windows']) || strlen(json_encode($run['usage'])) > self::MAX_USAGE_BYTES)
		{
			return array();
		}
		$keys = array('cpu' => 'cpu_pct', 'mem' => 'mem_ws_mb', 'disk' => 'io_write_mb');
		$sum = array();
		foreach($run['usage']['windows'] as $w)
		{
			if(!is_array($w) || !isset($w['test']) || $w['test'] === '' || (isset($w['void']) && $w['void'] !== null) || !isset($w['watch']) || !is_array($w['watch']))
			{
				continue;
			}
			$n = 0;
			foreach($w['watch'] as $e)
			{
				if(++$n > self::MAX_WATCH)
				{
					break;
				}
				foreach($keys as $k => $f)
				{
					$sum[$n][$k] = isset($sum[$n][$k]) ? $sum[$n][$k] : array();
					if(is_array($e) && isset($e[$f]) && (is_int($e[$f]) || is_float($e[$f])) && is_finite($e[$f]) && $e[$f] >= 0 && $e[$f] < 1e12)
					{
						$sum[$n][$k][] = $e[$f];
					}
				}
			}
		}
		$out = array();
		foreach($sum as $n => $m)
		{
			foreach($m as $k => $v)
			{
				$out[$n][$k] = empty($v) ? null : array_sum($v) / count($v);
			}
		}
		return $out;
	}

	// The first run of the native result stored for this upload of the account, or null
	protected static function read_run($account_id, $upload_id)
	{
		$file = phoromatic_server::phoromatic_account_result_path($account_id, $upload_id) . 'result.json';
		if(!is_file($file) || ($size = @filesize($file)) === false || $size > self::MAX_RESULT_BYTES)
		{
			return null;
		}
		$d = json_decode((string)@file_get_contents($file), true);
		return is_array($d) && isset($d['runs'][0]) && is_array($d['runs'][0]) ? $d['runs'][0] : null;
	}
	protected static function facts($run)
	{
		$s = isset($run['system']) && is_array($run['system']) ? $run['system'] : array();
		$gpus = array();
		foreach(isset($s['gpu']) && is_array($s['gpu']) ? $s['gpu'] : array() as $g)
		{
			if(is_array($g) && isset($g['model']) && is_string($g['model']))
			{
				$gpus[] = $g['model'];
			}
		}
		sort($gpus);
		return array('machine_id' => isset($run['machine_id']) && is_string($run['machine_id']) ? $run['machine_id'] : null,
			'cpu' => isset($s['cpu']['model']) && is_string($s['cpu']['model']) ? $s['cpu']['model'] : null,
			'gpu' => empty($gpus) ? null : implode(', ', $gpus),
			'memory_mb' => isset($s['memory']['total_mb']) && is_numeric($s['memory']['total_mb']) ? (int)$s['memory']['total_mb'] : null);
	}

	// The scores of a run: array of array('ref' (a key that stays the same from one iteration to the next), 'title', 'better', 'meter', 'trials'), in the suite's order, a test's main
	// score (its first metric) before the other metrics of every test. A meter test's metrics are all readings, each its own line.
	protected static function tests($run, $titles, &$units)
	{
		$entries = array();
		$count = array();
		foreach(isset($run['tests']) && is_array($run['tests']) ? $run['tests'] : array() as $e)
		{
			if(!is_array($e) || !isset($e['test']['ref']) || !is_string($e['test']['ref']) || !isset($e['status']) || $e['status'] !== 'ok')
			{
				continue;
			}
			$o = isset($e['options']) && is_array($e['options']) ? $e['options'] : array();
			ksort($o);
			$base = $e['test']['ref'] . (empty($o) ? '' : ' [' . implode(', ', array_map(function($k, $v) { return $k . '=' . (is_scalar($v) ? $v : json_encode($v)); }, array_keys($o), $o)) . ']');
			$count[$base] = isset($count[$base]) ? $count[$base] + 1 : 1;
			$entries[] = array($base, $e);
		}
		$main = array();
		$more = array();
		$seen = array();
		foreach($entries as $x)
		{
			list($base, $e) = $x;
			$ref = $e['test']['ref'];
			$meter = in_array($ref, self::METER_REFS, true);
			$metric = isset($e['metric']) && is_string($e['metric']) ? $e['metric'] : '';
			$title = isset($titles[$ref]) ? $titles[$ref] : $ref;
			if($base !== $ref)
			{
				$title .= substr($base, strlen($ref));
			}
			$first = !isset($seen[$base]);
			$seen[$base] = true;
			$key = $base;
			if($meter || !$first)
			{
				$key = $base . ' / ' . $metric;
				$title .= ($meter ? ': ' : ' - ') . ($metric !== '' ? $metric : 'score');
			}
			$trials = array();
			foreach(isset($e['trials']) && is_array($e['trials']) ? $e['trials'] : array() as $t)
			{
				if(is_int($t) || is_float($t))
				{
					$trials[] = $t;
				}
			}
			if(empty($trials) && isset($e['value']) && (is_int($e['value']) || is_float($e['value'])))
			{
				$trials[] = $e['value'];
			}
			$units[$key] = isset($e['unit']) && is_string($e['unit']) ? $e['unit'] : '';
			$row = array('ref' => $key, 'title' => $title, 'better' => isset($e['direction']) && $e['direction'] === 'higher' ? 'HIB' : 'LIB', 'meter' => $meter, 'trials' => $trials);
			if($first || $meter)
			{
				$main[] = $row;
			}
			else
			{
				$more[] = $row;
			}
		}
		return array_merge($main, $more);
	}
}

?>
