<?php

/*
	Benchy
	phoromatic_loop_starts.php: a schedule that starts a Baseline mode restart loop (B10 Phase 4): which schedules those are, why a PC is not given the start,
	the one-hour window, and what the schedule's page says about each start. The job itself is built in phoromatic_api_v2::issue().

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

// A start is a row of phoromatic_v2_jobs of Kind 'loop_start', one per system and trigger. While the PC can't be given it the row is State 'waiting' (EndReason holds why);
// once the hour has passed it is ended 'not_started'. The agent never sees either of those two. Every statement is bound to the account.

class phoromatic_loop_starts
{
	const WINDOW = 3600;   // a start nobody takes within an hour of its trigger time is never issued
	const OLD_AGENT = 'the job names no test';   // how the reason of an agent that doesn't know `loop_start` ends

	protected static function rows($sql, $binds)
	{
		return phoromatic_native_admin::rows_of($sql, $binds);
	}
	protected static function run($sql, $binds)
	{
		if(($stmt = @phoromatic_server::$db->prepare($sql)) === false)
		{
			return false;
		}
		foreach($binds as $k => $v)
		{
			$stmt->bindValue($k, $v);
		}
		return @$stmt->execute() !== false;
	}

	// The suites of a schedule that restart the PC: array of array(id, revision, title). $loose is set to true when the schedule holds anything else as well.
	public static function restart_suites($account_id, $schedule_id, &$loose = false)
	{
		$out = array();
		$loose = false;
		if(!phoromatic_loops::ready() || !phoromatic_native_suites::ready())
		{
			return $out;
		}
		foreach(self::rows('SELECT Ref, Kind FROM phoromatic_schedules_native_tests WHERE AccountID = :a AND ScheduleID = :s ORDER BY Position, Ref', array(':a' => $account_id, ':s' => (int)$schedule_id)) as $r)
		{
			$suite = $r['Kind'] === 'suite' && preg_match('/^native:([0-9]{1,9})\z/', $r['Ref'], $m) === 1 ? phoromatic_native_suites::get($account_id, (int)$m[1]) : null;
			$loop = $suite === null ? null : phoromatic_native_suites::loop_of($suite);
			if($loop !== null && $loop['restart'])
			{
				$out[] = array('id' => (int)$suite['SuiteID'], 'revision' => (int)$suite['Revision'], 'title' => (string)$suite['Title']);
			}
			else
			{
				$loose = true;
			}
		}
		return $out;
	}
	// What the schedule starts, or null when it is an ordinary schedule: array(suite_id, revision, title, mixed)
	public static function plan($account_id, $schedule_id)
	{
		$suites = self::restart_suites($account_id, $schedule_id, $loose);
		return empty($suites) ? null : array('suite_id' => $suites[0]['id'], 'revision' => $suites[0]['revision'], 'title' => $suites[0]['title'], 'mixed' => $loose || count($suites) > 1);
	}
	// Why this system is not given the start, as the end of a sentence, or null when it can have it
	public static function hold_reason($account_id, $sys, $plan)
	{
		$has = function($word) use ($sys) { return phoromatic_catalog_sched::has_word($sys, $word); };
		$desktop = 'needs the Benchy app\'s agent (desktop mode)';
		$newer = 'needs a newer Benchy app and engine';
		// one start is one loop: tests beside the restart suite would silently never run
		if($plan['mixed'])
		{
			return 'give the suite that restarts the PC a schedule of its own';
		}
		// a loop the PC starts is filed in no bench session
		$bench = phoromatic_server::bench_state_for_system($account_id, $sys['SystemID']);
		if($bench && $bench['session'] !== null)
		{
			return 'not on a test bench';
		}
		if($has('elevation_unattended'))
		{
			return $desktop;
		}
		if(!$has('baseline_loop_v1'))
		{
			return $newer;
		}
		if(!$has('elevation_desktop'))
		{
			return $desktop;
		}
		if(!$has('server_loop_start_v1'))
		{
			return $newer;
		}
		$props = json_decode(isset($sys['SystemProperties']) ? (string)$sys['SystemProperties'] : '', true);
		return isset($props['benchy_agent']['may_restart']) && $props['benchy_agent']['may_restart'] === true ? null : 'switch on \'Benchy may restart this PC\' at the PC';
	}

	// ---- the window ----

	// The time of a schedule's daily trigger of today
	public static function daily_time($run_at, $now)
	{
		return strtotime(date('Y-m-d', $now) . ' ' . str_replace('.', ':', (string)$run_at));
	}
	protected static function row_of($account_id, $system_id, $schedule_id, $trigger)
	{
		$r = self::rows('SELECT * FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y AND ScheduleID = :s AND Trigger = :t AND Kind = \'loop_start\' ORDER BY JobID DESC LIMIT 1',
			array(':a' => $account_id, ':y' => $system_id, ':s' => (int)$schedule_id, ':t' => (string)$trigger));
		return empty($r) ? null : $r[0];
	}
	protected static function insert($account_id, $system_id, $schedule, $trigger, $at, $state, $status, $why)
	{
		return self::run('INSERT INTO phoromatic_v2_jobs (AccountID, SystemID, Kind, ScheduleID, Trigger, Title, PayloadJSON, State, EndStatus, EndReason, IssuedOn, EndedOn) VALUES (:a, :y, \'loop_start\', :s, :t, :title, \'{}\', :st, :es, :why, :at, :end)',
			array(':a' => $account_id, ':y' => $system_id, ':s' => (int)$schedule['ScheduleID'], ':t' => (string)$trigger, ':title' => $schedule['Title'] . ' - ' . $trigger, ':st' => $state, ':es' => $status, ':why' => $why,
				':at' => date('Y-m-d H:i:s', $at), ':end' => $state === 'ended' ? phoromatic_server::current_time() : null));
	}
	// True when this trigger is too old to be issued; its row is then closed 'not_started' (made, when the schedule was there in time)
	public static function expired($account_id, $system_id, $schedule, $trigger, $at, $now = null)
	{
		$now = $now === null ? time() : $now;
		if($at === false || $now - $at <= self::WINDOW)
		{
			return false;
		}
		$row = self::row_of($account_id, $system_id, $schedule['ScheduleID'], $trigger);
		if($row === null)
		{
			// a schedule made or changed after the hour was over missed nothing
			$changed = strtotime((string)$schedule['LastModifiedOn']);
			if($changed === false || $changed <= $at + self::WINDOW)
			{
				self::insert($account_id, $system_id, $schedule, $trigger, $at, 'ended', 'not_started', null);
			}
		}
		else if($row['State'] === 'waiting')
		{
			self::run('UPDATE phoromatic_v2_jobs SET State = \'ended\', EndStatus = \'not_started\', EndedOn = :now WHERE AccountID = :a AND JobID = :id AND State = \'waiting\'', array(':a' => $account_id, ':now' => phoromatic_server::current_time(), ':id' => (int)$row['JobID']));
		}
		return true;
	}
	// A start that is due but held: why is kept, so the row can still say it after the hour
	public static function held($account_id, $system_id, $schedule, $trigger, $at, $why)
	{
		$row = self::row_of($account_id, $system_id, $schedule['ScheduleID'], $trigger);
		if($row === null)
		{
			self::insert($account_id, $system_id, $schedule, $trigger, $at, 'waiting', null, $why);
		}
		else if($row['State'] === 'waiting' && $row['EndReason'] !== $why)
		{
			self::run('UPDATE phoromatic_v2_jobs SET EndReason = :why WHERE AccountID = :a AND JobID = :id AND State = \'waiting\'', array(':a' => $account_id, ':why' => $why, ':id' => (int)$row['JobID']));
		}
	}
	// The waiting row goes when the start is issued
	public static function forget_waiting($account_id, $system_id, $schedule_id, $trigger)
	{
		return self::run('DELETE FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y AND ScheduleID = :s AND Trigger = :t AND Kind = \'loop_start\' AND State = \'waiting\'',
			array(':a' => $account_id, ':y' => $system_id, ':s' => (int)$schedule_id, ':t' => (string)$trigger));
	}

	// ---- what the schedule's page says ----

	protected static function when($t)
	{
		return date('M j, g:i A', $t);
	}
	protected static function nobody($at)
	{
		return 'nobody was signed in at the PC within an hour of ' . self::when($at);
	}
	// The words of one start row (a v2 job row of Kind 'loop_start'): array(text, loop number or null). The text is plain; escape it on output.
	public static function row_text($row, $now)
	{
		$loop_no = null;
		if($row['LoopKey'] !== null && $row['LoopKey'] !== '')
		{
			$l = self::rows('SELECT LoopNo FROM phoromatic_loops WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k', array(':a' => $row['AccountID'], ':y' => $row['SystemID'], ':k' => $row['LoopKey']));
			$loop_no = empty($l) ? null : (int)$l[0]['LoopNo'];
			$text = 'Loop started';
			if($loop_no !== null && ($loop = phoromatic_loops::get($row['AccountID'], $loop_no)) !== null && $loop['wait_text'] !== null)
			{
				$text .= '. ' . $loop['wait_text'];
			}
			return array($text, $loop_no);
		}
		$at = strtotime((string)$row['IssuedOn']);
		$why = (string)$row['EndReason'];
		if($row['State'] === 'waiting')
		{
			return array($now - $at > self::WINDOW ? 'Not started: ' . ($why !== '' ? $why : self::nobody($at)) : 'Waiting: ' . $why, null);
		}
		if($row['State'] !== 'ended')
		{
			return array('Starting: waiting for the PC', null);
		}
		switch($row['EndStatus'])
		{
			case 'loop_started':
				return array('Loop started', null);
			case 'not_started':
				return array('Not started: ' . ($why !== '' ? $why : self::nobody($at)), null);
			case 'refused':
				return array('Not started: ' . phoromatic_loops::reason_text($why), null);
			case 'failed':
				// an agent that doesn't know the job says so behind its own words ("could not start the benchmark: ...")
				if(substr($why, -strlen(self::OLD_AGENT)) === self::OLD_AGENT)
				{
					return array('Not started: this PC needs a newer Benchy', null);
				}
		}
		return array('Not started: the PC did not finish taking the start', null);
	}
	// The starts of a schedule for its page, newest first: array of array(system_id, at, text, loop). A start of today or yesterday that is past its hour with no row (the PC never asked) is worked out here, without writing.
	public static function page_rows($account_id, $schedule, $now = null, $limit = 20)
	{
		$now = $now === null ? time() : $now;
		$out = array();
		$have = array();
		foreach(self::rows('SELECT * FROM phoromatic_v2_jobs WHERE AccountID = :a AND ScheduleID = :s AND Kind = \'loop_start\' ORDER BY JobID DESC LIMIT ' . (int)$limit, array(':a' => $account_id, ':s' => (int)$schedule['ScheduleID'])) as $r)
		{
			$have[$r['SystemID'] . "\n" . $r['Trigger']] = true;
			list($text, $loop_no) = self::row_text($r, $now);
			$out[] = array('system_id' => $r['SystemID'], 'at' => strtotime((string)$r['IssuedOn']), 'text' => $text, 'loop' => $loop_no);
		}
		if((int)$schedule['State'] === 1 && self::plan($account_id, $schedule['ScheduleID']) !== null)
		{
			$due = array();   // array(trigger, time, sub target)
			$at = self::daily_time($schedule['RunAt'], $now);
			if(strpos((string)$schedule['ActiveOn'], (string)(date('N', $now) - 1)) !== false && $at !== false && (($changed = strtotime((string)$schedule['LastModifiedOn'])) === false || $changed <= $at + self::WINDOW))
			{
				$due[] = array(date('Y-m-d', $now), $at, null);
			}
			foreach(self::rows('SELECT Trigger, TriggeredOn, SubTarget FROM phoromatic_schedules_triggers WHERE AccountID = :a AND ScheduleID = :s AND TriggeredOn >= :since', array(':a' => $account_id, ':s' => (int)$schedule['ScheduleID'], ':since' => date('Y-m-d', $now - 86400))) as $t)
			{
				$due[] = array($t['Trigger'], strtotime((string)$t['TriggeredOn']), $t['SubTarget']);
			}
			foreach(array_keys(phoromatic_catalog_sched::targets($account_id, $schedule['ScheduleID'])) as $system_id)
			{
				foreach($due as $d)
				{
					list($trigger, $at, $sub) = $d;
					if($now - $at <= self::WINDOW || isset($have[$system_id . "\n" . $trigger]) || ((string)$sub !== '' && !in_array($system_id, explode(',', $sub))))
					{
						continue;
					}
					$out[] = array('system_id' => $system_id, 'at' => $at, 'text' => 'Not started: ' . self::nobody($at), 'loop' => null);
				}
			}
		}
		usort($out, function($a, $b) { return $b['at'] - $a['at']; });
		return array_slice($out, 0, $limit);
	}
}

?>
