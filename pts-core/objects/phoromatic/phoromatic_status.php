<?php

/*
	Benchy server: one classifier for every system status on the account pages (Main, Dashboard, Systems, Benches), and the
	queries behind the Main and Dashboard summary bands.

	Every query here is `WHERE AccountID = :a`, and the account is always handed in by the caller from the session, never from a request.
	This class is for one account per request: the name helpers it calls cache by id alone for the length of a request.
*/

class phoromatic_status
{
	const LATE_GRACE_SECONDS = 600;
	const MAX_PROMISE_MINUTES = 1440;

	// Rule 6 is the task text itself; the others have a fixed word
	protected static $labels = array(
		'waiting_approval' => array('warn', 'Waiting for approval'),
		'not_responding' => array('bad', 'Not responding'),
		'shutdown' => array('na', 'Shut down'),
		'running' => array('info', 'Running'),
		'idle' => array('good', 'Idle')
	);

	// A client's promise of when it will next check in, in minutes: 1 to 1440, anything else (zero, negative, huge, not a number) is no promise
	public static function clamp_promise($value)
	{
		if(!is_scalar($value))
		{
			return 0;
		}
		$minutes = (int)$value;
		return ($minutes >= 1 && $minutes <= self::MAX_PROMISE_MINUTES) ? $minutes : 0;
	}
	// A task percentage as an integer 0 to 100, safe to print or to use as a width
	public static function clamp_percent($value)
	{
		if(!is_scalar($value))
		{
			return 0;
		}
		return max(0, min(100, (int)$value));
	}
	// "52 min", "3 h", "2 d": plain text for an age in seconds
	public static function age_text($seconds)
	{
		if($seconds === null)
		{
			return '';
		}
		$seconds = max(0, (int)$seconds);
		if($seconds < 60)
		{
			return 'under 1 min';
		}
		if($seconds < 7200)
		{
			return floor($seconds / 60) . ' min';
		}
		if($seconds < 172800)
		{
			return floor($seconds / 3600) . ' h';
		}
		return floor($seconds / 86400) . ' d';
	}
	protected static function task_has($task, $word)
	{
		return stripos((string)$task, $word) !== false;
	}
	protected static function is_running_task($task)
	{
		foreach(array('Running', 'Installing', 'Benchmark') as $w)
		{
			if(self::task_has($task, $w))
			{
				return true;
			}
		}
		return stripos((string)$task, 'Issued:') === 0 || stripos((string)$task, 'Finishing') === 0;
	}
	// The card a status is counted in: attention (rules 1 and 2, or any attention flag), offline, running, idle
	protected static function card_of($state, $attention_flag)
	{
		if($state === 'waiting_approval' || $state === 'not_responding' || $attention_flag)
		{
			return 'attention';
		}
		return $state === 'shutdown' ? 'offline' : ($state === 'running' ? 'running' : 'idle');
	}
	protected static function flag($key, $label, $tone, $attention, $detail = null)
	{
		return array('key' => $key, 'label' => $label, 'tone' => $tone, 'attention' => $attention, 'detail' => $detail);
	}
	// The status of one system row of $account_id (a phoromatic_systems row, State >= 0, not deleted), at time $now (default: now). Returns
	//   state: waiting_approval | not_responding | shutdown | running | idle | other      (the first matching rule of the design wins)
	//   tone: warn | bad | na | info | good | neutral        label: plain text, escape it on output (the task text for "other")
	//   card: attention | running | idle | offline           the band card the system is counted in (a flag that needs attention moves it to attention)
	//   age_seconds: seconds since LastCommunication, or null when it never checked in    late: the client promised a check-in and missed it by 10 minutes
	//   flags: list of {key, label, tone, attention, detail}: acceptance, not_set_up, maintenance
	public static function system($account_id, $row, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$task = isset($row['CurrentTask']) ? (string)$row['CurrentTask'] : '';
		$last = isset($row['LastCommunication']) ? strtotime((string)$row['LastCommunication']) : false;
		$age = $last === false ? null : max(0, $now - $last);
		$label = null;

		if((int)$row['State'] === 0)
		{
			$state = 'waiting_approval';
			if(isset($row['AdoptionCandidate']) && $row['AdoptionCandidate'] !== null && $row['AdoptionCandidate'] !== '')
			{
				$label = 'Same MAC as ' . (isset($row['CandidateTitle']) && $row['CandidateTitle'] !== null ? $row['CandidateTitle'] : 'a system that no longer exists') . ': decide';
			}
		}
		else if(phoromatic_server::system_check_if_down($account_id, $row['SystemID'], $row['LastCommunication'], $task, $now))
		{
			$state = 'not_responding';
		}
		else if(self::task_has($task, 'Shutdown'))
		{
			$state = 'shutdown';
		}
		else if(self::is_running_task($task))
		{
			$state = 'running';
		}
		else if(self::task_has($task, 'Idling'))
		{
			$state = 'idle';
		}
		else
		{
			$state = 'other';
		}

		if($state === 'other')
		{
			$tone = 'neutral';
			$label = $task;
		}
		else
		{
			$tone = self::$labels[$state][0];
			$label = $label !== null ? $label : self::$labels[$state][1];
		}

		$promise = self::clamp_promise(isset($row['TimeToNextCommunication']) ? $row['TimeToNextCommunication'] : 0);
		$late = $promise > 0 && $age !== null && !in_array($state, array('waiting_approval', 'not_responding', 'shutdown'), true) && $now > $last + ($promise * 60) + self::LATE_GRACE_SECONDS;

		$flags = array();
		$native = isset($row['EnginePolicy']) && $row['EnginePolicy'] === 'native';
		if($native && (int)$row['State'] >= 0 && phoromatic_catalog::ready() && ($pending = phoromatic_catalog_sched::acceptance_pending($account_id, $row)) !== null)
		{
			$flags[] = self::flag('acceptance', 'Needs acceptance', 'warn', true, $pending);
		}
		if($native && isset($row['SystemProperties']))
		{
			$props = json_decode((string)$row['SystemProperties'], true);
			$reason = is_array($props) && isset($props['benchy_agent']['not_set_up_reason']) ? $props['benchy_agent']['not_set_up_reason'] : null;
			if(in_array($reason, array('home_not_protected', 'binary_not_protected', 'policy_unreadable'), true))
			{
				$flags[] = self::flag('not_set_up', 'Agent not set up', 'bad', true, $reason);
			}
		}
		if(isset($row['MaintenanceMode']) && (int)$row['MaintenanceMode'] === 1)
		{
			$flags[] = self::flag('maintenance', 'Maintenance', 'na', false);
		}

		$attention_flag = false;
		foreach($flags as $f)
		{
			$attention_flag = $attention_flag || $f['attention'];
		}

		return array('state' => $state, 'tone' => $tone, 'label' => $label, 'card' => self::card_of($state, $attention_flag), 'age_seconds' => $age, 'late' => $late, 'flags' => $flags);
	}
	// Every approved or waiting system of the account (State >= 0, not deleted) with its status, attention first, then newest check-in first:
	// a list of array('row' => the phoromatic_systems row plus CandidateTitle and CandidateLastCommunication, 'status' => system()'s result)
	public static function classify_all($account_id, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$stmt = phoromatic_server::$db->prepare('SELECT s.*, (SELECT c.Title FROM phoromatic_systems c WHERE c.AccountID = s.AccountID AND c.SystemID = s.AdoptionCandidate AND c.DeletedOn IS NULL) AS CandidateTitle, (SELECT c.LastCommunication FROM phoromatic_systems c WHERE c.AccountID = s.AccountID AND c.SystemID = s.AdoptionCandidate AND c.DeletedOn IS NULL) AS CandidateLastCommunication FROM phoromatic_systems s WHERE s.AccountID = :a AND s.State >= 0 AND s.DeletedOn IS NULL ORDER BY s.LastCommunication DESC');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		$items = array();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$items[] = array('row' => $row, 'status' => self::system($account_id, $row, $now));
		}
		// stable: usort is not, so keep the query order inside each group by sorting on (group, position)
		$keyed = array();
		foreach($items as $i => $item)
		{
			$keyed[] = array($item['status']['card'] === 'attention' ? 0 : 1, $i, $item);
		}
		usort($keyed, function($a, $b) { return $a[0] === $b[0] ? $a[1] - $b[1] : $a[0] - $b[0]; });
		return array_map(function($k) { return $k[2]; }, $keyed);
	}
	// The counts the bands show, from classify_all(): running, idle, attention, offline, total and the parts of attention
	public static function counts($items)
	{
		$c = array('total' => count($items), 'running' => 0, 'idle' => 0, 'attention' => 0, 'offline' => 0, 'idle_other' => 0, 'waiting_approval' => 0, 'not_responding' => 0, 'acceptance' => 0, 'not_set_up' => 0, 'late' => 0);
		foreach($items as $item)
		{
			$st = $item['status'];
			$c[$st['card']]++;
			if($st['state'] === 'other')
			{
				$c['idle_other']++;
			}
			if($st['state'] === 'waiting_approval' || $st['state'] === 'not_responding')
			{
				$c[$st['state']]++;
			}
			if($st['late'])
			{
				$c['late']++;
			}
			foreach($st['flags'] as $f)
			{
				if(isset($c[$f['key']]))
				{
					$c[$f['key']]++;
				}
			}
		}
		return $c;
	}
	// Results uploaded since local midnight of $now (a COUNT, not the rows)
	public static function results_today($account_id, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$stmt = phoromatic_server::$db->prepare('SELECT COUNT(*) AS N FROM phoromatic_results WHERE AccountID = :a AND UploadTime >= :t');
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':t', date('Y-m-d 00:00:00', $now));
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		return $row ? (int)$row['N'] : 0;
	}
	// Age in seconds of the newest upload, or null when there is none. (?results lists every row of the account, so this and the counts use the same AccountID-only WHERE.)
	public static function last_upload_age($account_id, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$stmt = phoromatic_server::$db->prepare('SELECT MAX(UploadTime) AS T FROM phoromatic_results WHERE AccountID = :a');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		$t = $row && $row['T'] !== null ? strtotime((string)$row['T']) : false;
		return $t === false ? null : max(0, $now - $t);
	}
	// The newest $limit results (default 5): Title, SystemID, ScheduleID, BenchmarkTicketID, PPRID, UploadTime, InProgress, plus SystemName (plain text, escape on output)
	public static function latest_results($account_id, $limit = 5)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT Title, SystemID, ScheduleID, BenchmarkTicketID, PPRID, UploadTime, InProgress FROM phoromatic_results WHERE AccountID = :a ORDER BY UploadTime DESC LIMIT :n');
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':n', max(1, min(50, (int)$limit)), SQLITE3_INTEGER);
		$result = $stmt->execute();
		$out = array();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$name = phoromatic_server::system_id_to_name($row['SystemID'], $account_id);
			$row['SystemName'] = $name === false ? '' : $name;
			$out[] = $row;
		}
		return $out;
	}
	// Today's schedules (the existing schedules_today()) with the state of each: a list of
	//   array('schedule' => the row, 'id' => int, 'run_at' => 'HH:MM', 'state' => running | next | done | no_systems, 'label' => plain text, 'tone', 'done' => N, 'total' => M, 'acceptance' => bool)
	// "Done N of M" counts the systems aimed at the schedule that uploaded a COMPLETED result for today's trigger (not one still in progress, not one a job the agent stopped left behind); "Needs acceptance" is an extra pill, so it is a flag beside the state
	public static function schedules_today($account_id, $items, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$running_on = array();
		$acceptance_for = array();
		foreach($items as $item)
		{
			$sid = (int)$item['row']['CurrentProcessSchedule'];
			if($item['status']['state'] === 'running' && $sid > 0)
			{
				$running_on[$sid] = true;
			}
			foreach($item['status']['flags'] as $f)
			{
				if($f['key'] === 'acceptance' && isset($f['detail']['schedules']))
				{
					foreach($f['detail']['schedules'] as $id => $title)
					{
						$acceptance_for[(int)$id] = true;
					}
				}
			}
		}
		$minutes_now = ((int)date('G', $now) * 60) + (int)date('i', $now);
		$out = array();
		foreach(phoromatic_server::schedules_today($account_id) as $row)
		{
			$id = (int)$row['ScheduleID'];
			$parts = explode('.', (string)$row['RunAt']);
			$h = isset($parts[0]) && is_numeric($parts[0]) ? max(0, min(23, (int)$parts[0])) : 0;
			$m = isset($parts[1]) && is_numeric($parts[1]) ? max(0, min(59, (int)$parts[1])) : 0;
			$run_at = sprintf('%02d:%02d', $h, $m);
			$systems = phoromatic_server::systems_associated_with_schedule($account_id, $id);
			$done = 0;
			foreach($systems as $system_id)
			{
				$stmt = phoromatic_server::$db->prepare('SELECT PPRID FROM phoromatic_results WHERE AccountID = :a AND ScheduleID = :s AND SystemID = :y AND Trigger = :d AND COALESCE(InProgress, 0) = 0 AND (UploadID IS NULL OR UploadID NOT IN (SELECT UploadID FROM phoromatic_v2_jobs WHERE AccountID = :a AND UploadID IS NOT NULL AND State = \'ended\' AND EndStatus = \'cancelled\' AND EndReason IN (\'agent_stopped\', \'agent_restarted\'))) LIMIT 1');
				$stmt->bindValue(':a', $account_id);
				$stmt->bindValue(':s', $id);
				$stmt->bindValue(':y', $system_id);
				$stmt->bindValue(':d', date('Y-m-d', $now));
				$r = $stmt->execute();
				if($r && $r->fetchArray())
				{
					$done++;
				}
			}
			$total = count($systems);
			if(isset($running_on[$id]))
			{
				$state = 'running';
				$label = 'Running';
				$tone = 'info';
			}
			else if($total === 0)
			{
				$state = 'no_systems';
				$label = 'No systems';
				$tone = 'na';
			}
			else if(($h * 60) + $m > $minutes_now)
			{
				$state = 'next';
				$label = 'Next at ' . $run_at;
				$tone = 'neutral';
			}
			else
			{
				$state = 'done';
				$label = 'Done ' . $done . ' of ' . $total;
				$tone = $done >= $total ? 'good' : 'neutral';
			}
			$out[] = array('schedule' => $row, 'id' => $id, 'run_at' => $run_at, 'state' => $state, 'label' => $label, 'tone' => $tone, 'done' => $done, 'total' => $total, 'acceptance' => isset($acceptance_for[$id]));
		}
		return $out;
	}
	// The rows the ?results list is drawn from: WHERE AccountID = :a. The list (phoromatic_results.php)
	// filters on AccountID alone in SQL (its date range and limit are applied in PHP while listing, and it has no DisplayStatus test, so
	// results with DisplayStatus 0 are listed and therefore counted), and every count and MAX below (written out in each query so the SQL lint can read it) uses that same WHERE.
	// The Results band for $account_id: today (since local midnight), last_7_days (the last 7 x 24 hours), in_progress (InProgress = 1),
	// today_done and week_done (the same two counts without the in-progress results: what the list's Today group and the week hold),
	// last_upload (the newest UploadTime as stored, or null) and last_upload_age (seconds, or null when there is none)
	public static function results($account_id, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$stmt = phoromatic_server::$db->prepare('SELECT SUM(UploadTime >= :today) AS Today, SUM(UploadTime >= :week) AS Week, SUM(UploadTime >= :today AND COALESCE(InProgress, 0) != 1) AS TodayDone, SUM(UploadTime >= :week AND COALESCE(InProgress, 0) != 1) AS WeekDone, SUM(InProgress = 1) AS Running, MAX(UploadTime) AS Newest FROM phoromatic_results WHERE AccountID = :a');
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':today', date('Y-m-d 00:00:00', $now));
		$stmt->bindValue(':week', date('Y-m-d H:i:s', $now - 604800));
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		$newest = $row && $row['Newest'] !== null ? (string)$row['Newest'] : null;
		$t = $newest !== null ? strtotime($newest) : false;
		return array('today' => $row ? (int)$row['Today'] : 0, 'last_7_days' => $row ? (int)$row['Week'] : 0, 'in_progress' => $row ? (int)$row['Running'] : 0,
			'today_done' => $row ? (int)$row['TodayDone'] : 0, 'week_done' => $row ? (int)$row['WeekDone'] : 0,
			'last_upload' => $newest, 'last_upload_age' => $t === false ? null : max(0, $now - $t));
	}
	// The jobs that do not count as a run of their own (a loop's start and one that never started)
	const NOT_A_RUN = "('loop_started', 'not_started')";
	// The newest ended job of a system (of one schedule when given) when it ended without a result: array(text, ended_ts, status) or null.
	// A later successful run, or a job that uploaded something (partial included), is newer than the failure and shows nothing. The jobs table
	// is read through its (AccountID, SystemID) index, so the cost is that one system's jobs.
	public static function last_failure($account_id, $system_id, $schedule_id = null)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT EndStatus, EndReason, DeferredKind, UploadID, EndedOn FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y' . ($schedule_id === null ? '' : ' AND ScheduleID = :s') . ' AND State = \'ended\' AND COALESCE(EndStatus, \'\') NOT IN ' . self::NOT_A_RUN . ' ORDER BY JobID DESC LIMIT 1');
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':y', $system_id);
		if($schedule_id !== null)
		{
			$stmt->bindValue(':s', (int)$schedule_id);
		}
		$result = $stmt->execute();
		$job = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		if(!$job || $job['EndStatus'] === 'ok' || $job['UploadID'] !== null)
		{
			return null;
		}
		$t = strtotime((string)$job['EndedOn']);
		$parts = phoromatic_tickets::ended_parts($job);
		return array('text' => phoromatic_tickets::ended_text($job), 'state' => $parts['state'], 'reason' => $parts['reason'], 'ended_ts' => $t === false ? null : $t, 'status' => (string)$job['EndStatus']);
	}
	// ScheduleID => the systems whose newest ended job for it is a failure with no result (one pass over the account's ended jobs: about 50 ms for
	// 50,000 of them, measured). Only "failed" counts: a deferred job waits for an approval or setup, which the schedule's own state shows, and a
	// cancelled one is somebody's choice. The caller keeps the systems the schedule still targets.
	public static function failed_schedules($account_id)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT ScheduleID, SystemID, EndStatus, UploadID, MAX(JobID) AS J FROM phoromatic_v2_jobs WHERE AccountID = :a AND State = \'ended\' AND ScheduleID IS NOT NULL AND COALESCE(EndStatus, \'\') NOT IN ' . self::NOT_A_RUN . ' GROUP BY ScheduleID, SystemID');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		$out = array();
		while($result && $r = $result->fetchArray(SQLITE3_ASSOC))
		{
			if($r['EndStatus'] === 'failed' && $r['UploadID'] === null)
			{
				$out[(int)$r['ScheduleID']][] = (string)$r['SystemID'];
			}
		}
		return $out;
	}
	// The ids of the account's deleted systems (a deleted one can still be named in a schedule's targets)
	public static function deleted_system_ids($account_id)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT SystemID FROM phoromatic_systems WHERE AccountID = :a AND DeletedOn IS NOT NULL');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		$out = array();
		while($result && $r = $result->fetchArray(SQLITE3_ASSOC))
		{
			$out[] = (string)$r['SystemID'];
		}
		return $out;
	}
	// The Testing band and one row per schedule of the account, at $now:
	//   band: active (State = 1 and at least one test), running_now (distinct schedules a running system is working on), next_run_minutes / next_run_ts
	//         (the soonest next run over active schedules, week wrapping; null when none), needs_acceptance (distinct schedules a system is held on), inactive (State != 1)
	//   rows: list of {schedule (the row), id, title (plain text, escape it), active, running, acceptance, last_run (UploadTime or null), last_run_age (seconds or null),
	//         last_pprid (or null), next_run_minutes (int or null; only for active schedules), next_run_ts (int or null), systems: list of {id, name}}
	// TestCount is PHP tests plus native tests and native suites (one row each in phoromatic_schedules_native_tests): a schedule with only native work is not empty
	public static function testing($account_id, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$running_on = array();
		$acceptance_for = array();
		foreach(self::classify_all($account_id, $now) as $item)
		{
			$sid = (int)$item['row']['CurrentProcessSchedule'];
			if($item['status']['state'] === 'running' && $sid > 0)
			{
				$running_on[$sid] = true;
			}
			foreach($item['status']['flags'] as $f)
			{
				if($f['key'] === 'acceptance' && isset($f['detail']['schedules']))
				{
					foreach($f['detail']['schedules'] as $id => $title)
					{
						$acceptance_for[(int)$id] = true;
					}
				}
			}
		}

		$last = array();
		$stmt = phoromatic_server::$db->prepare('SELECT ScheduleID, MAX(UploadTime) AS T, PPRID FROM phoromatic_results WHERE AccountID = :a GROUP BY ScheduleID');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		while($result && $r = $result->fetchArray(SQLITE3_ASSOC))
		{
			$last[(int)$r['ScheduleID']] = $r;
		}

		$stmt = phoromatic_server::$db->prepare('SELECT s.*, (SELECT COUNT(*) FROM phoromatic_schedules_tests t WHERE t.AccountID = s.AccountID AND t.ScheduleID = s.ScheduleID) + (SELECT COUNT(*) FROM phoromatic_schedules_native_tests n WHERE n.AccountID = s.AccountID AND n.ScheduleID = s.ScheduleID) AS TestCount FROM phoromatic_schedules s WHERE s.AccountID = :a' . phoromatic_tickets::not_backing('s.') . ' ORDER BY s.RunAt ASC, s.ScheduleID ASC');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		$band = array('active' => 0, 'running_now' => 0, 'next_run_minutes' => null, 'next_run_ts' => null, 'needs_acceptance' => 0, 'inactive' => 0);
		$rows = array();
		$minute_now = $now - ($now % 60);
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$id = (int)$row['ScheduleID'];
			$active = (int)$row['State'] === 1 && (int)$row['TestCount'] > 0;
			$next = $active ? phoromatic_server::next_run($row['ActiveOn'], $row['RunAt'], $now, true) : false;
			$band['active'] += $active ? 1 : 0;
			$band['inactive'] += (int)$row['State'] !== 1 ? 1 : 0;
			if($next !== false && ($band['next_run_minutes'] === null || $next < $band['next_run_minutes']))
			{
				$band['next_run_minutes'] = (int)$next;
			}
			$systems = array();
			foreach(phoromatic_server::systems_associated_with_schedule($account_id, $id) as $system_id)
			{
				$name = phoromatic_server::system_id_to_name($system_id, $account_id);
				$systems[] = array('id' => $system_id, 'name' => $name === false ? '' : $name);
			}
			$t = isset($last[$id]) && $last[$id]['T'] !== null ? strtotime((string)$last[$id]['T']) : false;
			$rows[] = array('schedule' => $row, 'id' => $id, 'title' => phoromatic_catalog_sched::strip_unsafe($row['Title']), 'active' => $active, 'running' => isset($running_on[$id]), 'acceptance' => isset($acceptance_for[$id]),
				'last_run' => $t === false ? null : (string)$last[$id]['T'], 'last_run_age' => $t === false ? null : max(0, $now - $t), 'last_pprid' => $t === false ? null : (string)$last[$id]['PPRID'],
				'next_run_minutes' => $next === false ? null : (int)$next, 'next_run_ts' => $next === false ? null : $minute_now + ((int)$next * 60), 'systems' => $systems);
		}
		$band['running_now'] = count($running_on);
		$band['needs_acceptance'] = count($acceptance_for);
		$band['next_run_ts'] = $band['next_run_minutes'] === null ? null : $minute_now + ($band['next_run_minutes'] * 60);
		return array('band' => $band, 'rows' => $rows);
	}
	// Benches with something that stops their tests: no open session, awaiting a swap, or the class under test changed (each bench counted once)
	public static function benches_on_hold($account_id)
	{
		$benches = array();
		foreach(phoromatic_bench::attention_items($account_id) as $item)
		{
			if(in_array($item['kind'], array('no_session', 'awaiting', 'drift'), true))
			{
				$benches[(int)$item['bench']['BenchID']] = true;
			}
		}
		return count($benches);
	}
	// The one-line notes under the band cards (plain text or null; escape on output): running, idle, attention, offline, results
	public static function notes($account_id, $items, $c, $upload_age = null)
	{
		$running_schedules = array();
		$idle_max = null;
		$offline_max = null;
		foreach($items as $item)
		{
			$st = $item['status'];
			if($st['card'] === 'running' && $st['state'] === 'running')
			{
				$running_schedules[(int)$item['row']['CurrentProcessSchedule']] = true;
			}
			if($st['card'] === 'idle' && $st['age_seconds'] !== null)
			{
				$idle_max = max((int)$idle_max, $st['age_seconds']);
			}
			if($st['card'] === 'offline' && $st['age_seconds'] !== null)
			{
				$offline_max = max((int)$offline_max, $st['age_seconds']);
			}
		}
		$sched_ids = array_filter(array_keys($running_schedules));
		$running_note = null;
		$tickets_running = isset($running_schedules[0]);
		if(count($sched_ids) === 1 && !$tickets_running)
		{
			$name = phoromatic_server::schedule_id_to_name(reset($sched_ids), $account_id);
			$running_note = $name === false ? null : $name;
		}
		else if(count($sched_ids) > 0 || $tickets_running)
		{
			// several schedules, or a schedule beside a benchmark ticket, or only a ticket: a count, never a blank note
			$bits = array();
			if(count($sched_ids) > 0)
			{
				$bits[] = count($sched_ids) . (count($sched_ids) === 1 ? ' schedule' : ' schedules');
			}
			if($tickets_running)
			{
				$bits[] = 'a benchmark run';
			}
			$running_note = implode(' and ', $bits);
		}
		$parts = array();
		foreach(array('waiting_approval' => 'waiting for approval', 'not_responding' => 'not responding', 'acceptance' => 'need acceptance', 'not_set_up' => 'not set up') as $k => $text)
		{
			if($c[$k] > 0)
			{
				$parts[] = $c[$k] . ' ' . $text;
			}
		}
		$notes = array(
			'running' => $running_note,
			'idle' => $idle_max === null ? null : ucfirst('all checked in within ' . self::age_text($idle_max) . ($c['idle_other'] > 0 ? ' (incl. ' . $c['idle_other'] . ' other)' : '')),
			'attention' => empty($parts) ? null : implode(' · ', $parts),
			'offline' => $offline_max === null ? null : 'longest ' . self::age_text($offline_max),
			'results' => $upload_age === null ? null : 'last one ' . self::age_text($upload_age) . ' ago'
		);
		return $notes;
	}
	// Everything the Main page's band and panels need, for the session's account:
	//   band: counts (see counts()), results_today (finished results since midnight: the number ?results#rs-today shows), last_upload_age (seconds or null), benches_on_hold
	//   notes: running, idle, attention, offline, results (plain text or null; escape on output)
	//   systems: up to 10 rows of classify_all() (attention first), systems_total
	//   schedules: schedules_today() rows    latest: latest_results()
	public static function main($account_id, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$items = self::classify_all($account_id, $now);
		$c = self::counts($items);
		$upload_age = self::last_upload_age($account_id, $now);
		$band = array('counts' => $c, 'results_today' => self::results($account_id, $now)['today_done'], 'last_upload_age' => $upload_age, 'benches_on_hold' => self::benches_on_hold($account_id));

		$notes = self::notes($account_id, $items, $c, $upload_age);
		return array('band' => $band, 'notes' => $notes, 'systems' => array_slice($items, 0, 10), 'systems_total' => count($items), 'schedules' => self::schedules_today($account_id, $items, $now), 'latest' => self::latest_results($account_id, 5));
	}
	// One tile per system for the Dashboard (attention first, as classify_all()): a list of
	//   system_id, title, status (system()'s result), age_seconds, late, doing (plain text of the stored task; use phoromatic_task_html() to print it),
	//   schedule: {id, name} or null, ticket: {id, name} or null, percent (0-100), remaining_minutes (0 when unknown), next_job_minutes (int or null: shown only for systems that are not working),
	//   engine (ClientVersion), ip (LastIP, plain text)
	public static function dashboard($account_id, $now = null)
	{
		$now = $now === null ? time() : (int)$now;
		$tiles = array();
		foreach(self::classify_all($account_id, $now) as $item)
		{
			$row = $item['row'];
			$st = $item['status'];
			$schedule = null;
			$ticket = null;
			if(!empty($row['CurrentProcessSchedule']) && (int)$row['CurrentProcessSchedule'] > 0)
			{
				$id = (int)$row['CurrentProcessSchedule'];
				$name = phoromatic_server::schedule_id_to_name($id, $account_id);
				$schedule = array('id' => $id, 'name' => $name === false ? '' : $name);
			}
			else if(!empty($row['CurrentProcessTicket']) && (int)$row['CurrentProcessTicket'] > 0)
			{
				$id = (int)$row['CurrentProcessTicket'];
				$name = phoromatic_server::ticket_id_to_name($id, $account_id);
				$ticket = array('id' => $id, 'name' => $name === false ? '' : $name);
			}
			$next = null;
			if(in_array($st['state'], array('idle', 'other'), true))
			{
				$n = phoromatic_server::time_to_next_scheduled_job($account_id, $row['SystemID']);
				$next = $n !== false && $n > 0 ? (int)$n : null;
			}
			$remaining = phoromatic_server::estimated_time_remaining_diff($row['EstimatedTimeForTask'], $row['LastCommunication']);
			$tiles[] = array('system_id' => $row['SystemID'], 'title' => phoromatic_catalog_sched::strip_unsafe($row['Title']), 'status' => $st, 'age_seconds' => $st['age_seconds'], 'late' => $st['late'], 'doing' => (string)$row['CurrentTask'],
				'schedule' => $schedule, 'ticket' => $ticket, 'percent' => self::clamp_percent($row['TaskPercentComplete']), 'remaining_minutes' => (int)$remaining, 'next_job_minutes' => $next, 'engine' => (string)$row['ClientVersion'], 'ip' => isset($row['LastIP']) ? (string)$row['LastIP'] : '');
		}
		return $tiles;
	}
}

?>
