<?php

/*
	Benchy
	Native benchmark tickets (R1b part 2).

	A native ticket is a phoromatic_benchmark_tickets row (Engine 'native') backed by a schedule of its own: no days, TicketID set (which keeps
	it out of the schedule lists and refuses every schedule edit), the ticket's tests as that schedule's native rows. Run, Repeat and a bench
	rerun are rows in phoromatic_schedules_triggers, so phoromatic_api_v2::issue() does everything it does for Run Now: holds, acceptance,
	elevation, benches, deferrals and results. No new job kind; agents in the field need no change.
*/

class phoromatic_tickets
{
	const SCHEMA_STEP = 71;   // every "is the schema new enough" check uses this
	const RUN_PRIORITY = 100;

	// Every column is nullable: an existing ticket reads as PTS and an existing schedule as a normal one.
	public static function added_columns()
	{
		return array('phoromatic_benchmark_tickets' => array('Engine' => 'TEXT', 'ScheduleID' => 'INTEGER'), 'phoromatic_schedules' => array('TicketID' => 'INTEGER'));
	}
	public static function ready()
	{
		return phoromatic_server::$db != null && phoromatic_server::read_database_version() >= self::SCHEMA_STEP;
	}
	// For a schedule list or count: leaves out the schedules that back a ticket. $alias is the table's alias with its dot, or ''.
	public static function not_backing($alias = '')
	{
		return self::ready() ? ' AND ' . $alias . 'TicketID IS NULL' : '';
	}
	// For the PHP client's and the PTS pages' ticket reads: a native ticket has no suite, a PHP client must never be handed one
	public static function pts_only()
	{
		return self::ready() ? ' AND (Engine IS NULL OR Engine = \'pts\')' : '';
	}
	public static function is_native($ticket)
	{
		return isset($ticket['Engine']) && $ticket['Engine'] === 'native';
	}
	public static function is_backing($schedule)
	{
		return isset($schedule['TicketID']) && $schedule['TicketID'] !== null && $schedule['TicketID'] !== '';
	}
	// The ticket a schedule backs, or null for a normal (or unknown) schedule
	public static function backing_of($account_id, $schedule_id)
	{
		if(!self::ready())
		{
			return null;
		}
		$r = self::one('SELECT TicketID, Title FROM phoromatic_schedules WHERE AccountID = :a AND ScheduleID = :s', array(':a' => $account_id, ':s' => (int)$schedule_id));
		return $r && self::is_backing($r) ? $r : null;
	}
	// What a page that would change a backing schedule says instead
	public static function refusal($schedule)
	{
		return 'This belongs to benchmark ticket <a href="?benchmark/' . (int)$schedule['TicketID'] . '">' . phoromatic_ui::title($schedule['Title']) . '</a>; change it there. Nothing was changed.';
	}

	protected static function rows($sql, $binds = array())
	{
		$stmt = phoromatic_server::$db->prepare($sql);
		$rows = array();
		if($stmt === false)
		{
			return $rows;
		}
		foreach($binds as $k => $v)
		{
			$stmt->bindValue($k, $v);
		}
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	protected static function one($sql, $binds = array())
	{
		$rows = self::rows($sql, $binds);
		return isset($rows[0]) ? $rows[0] : null;
	}
	// One write that must change exactly one row: both tables' unique keys are ON CONFLICT IGNORE, so a clash would otherwise pass in silence
	protected static function write_one($sql, $binds)
	{
		$stmt = phoromatic_server::$db->prepare($sql);
		if($stmt === false)
		{
			return false;
		}
		foreach($binds as $k => $v)
		{
			$stmt->bindValue($k, $v);
		}
		return @$stmt->execute() !== false && phoromatic_server::$db->changes() == 1;
	}
	// The next free id of the account, past every row that still points at an id: a removed ticket's results keep theirs, and must not turn up under a new one
	protected static function next_id($account_id, $columns)
	{
		$max = 9;
		foreach($columns as $table => $column)
		{
			$r = self::one('SELECT MAX(' . $column . ') AS m FROM ' . $table . ' WHERE AccountID = :a', array(':a' => $account_id));
			$max = max($max, $r ? (int)$r['m'] : 0);
		}
		return $max + 1;
	}
	protected static function end_tx($ok)
	{
		if($ok && @phoromatic_server::$db->exec('COMMIT') !== false)
		{
			return true;
		}
		@phoromatic_server::$db->exec('ROLLBACK');
		return false;
	}

	// ---- create ----

	// $posted is $_POST. array('ticket' => id) when it was made, else array('error' => why); nothing is written then. The caller has checked
	// that the session may make changes (not a viewer, its token, this site).
	public static function create($account_id, $posted)
	{
		$no = function($why) { return array('error' => $why . ' Nothing was created.'); };
		$text = function($k) use ($posted) { return isset($posted[$k]) && is_string($posted[$k]) ? trim($posted[$k]) : ''; };
		$list = function($k) use ($posted) { return isset($posted[$k]) && is_array($posted[$k]) ? array_values(array_filter($posted[$k], 'is_string')) : array(); };
		if(!self::ready() || !phoromatic_native_suites::ready())
		{
			return $no('This server has not been upgraded for native tickets yet.');
		}
		$title = phoromatic_catalog_sched::clean($text('benchmark_title'), 120);
		$description = phoromatic_catalog_sched::clean($text('benchmark_description'), 500);
		if(strlen($title) < 3)
		{
			return $no('Title must be at least three characters.');
		}
		$systems = array_values(array_unique($list('run_on_systems')));
		if(count(phoromatic_system_admin::live_system_ids($account_id, $systems)) != count($systems))
		{
			return $no('A system that was picked is not one of this account\'s.');
		}
		$groups = array_values(array_unique($list('run_on_groups')));
		foreach($groups as $g)
		{
			if($g === '' || strpos($g, ',') !== false || !self::one('SELECT GroupName FROM phoromatic_groups WHERE AccountID = :a AND GroupName = :g', array(':a' => $account_id, ':g' => $g)))
			{
				return $no('A group that was picked is not one of this account\'s.');
			}
		}
		if(empty($systems) && empty($groups))
		{
			return $no('Pick at least one system or group.');
		}
		$suite_id = $text('native_suite');
		$refs = array_values(array_unique($list('native_tests')));
		if(($suite_id === '') == empty($refs))
		{
			return $no('Pick either a suite or one or more tests.');
		}
		$offer = phoromatic_native_suites::offer($account_id);
		$suite = null;
		$tests = array();
		if($suite_id !== '')
		{
			$suite = ctype_digit($suite_id) && strlen($suite_id) <= 9 ? phoromatic_native_suites::get($account_id, (int)$suite_id) : null;
			if($suite === null || empty($suite['members']))
			{
				return $no('No such suite.');
			}
		}
		else
		{
			foreach($refs as $ref)
			{
				$t = isset($offer['catalog'][$ref]) ? $offer['catalog'][$ref] : (isset($offer['reported'][$ref]) ? $offer['reported'][$ref] : null);
				if($t === null)
				{
					return $no('A test that was picked is not one this server offers this account.');
				}
				if($t['block'] !== null)
				{
					return $no($t['block']);
				}
				// newest version, default options; the same option check the schedule editor makes
				$declared = isset($offer['catalog'][$ref]) ? $t['versions'][$t['order'][0]]['options'] : $t['options'];
				$options = phoromatic_native_admin::checked_options(array('options' => is_array($declared) ? $declared : array(), 'title' => $t['title']), array());
				if(is_string($options))
				{
					return $no($options);
				}
				$tests[] = array('ref' => $ref, 'title' => $t['title'], 'options' => json_encode((object)$options, JSON_UNESCAPED_SLASHES));
			}
		}

		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			return $no('The database is busy.');
		}
		$now = phoromatic_server::current_time();
		$user = $_SESSION['UserName'];
		$ticket_id = self::next_id($account_id, array('phoromatic_benchmark_tickets' => 'TicketID', 'phoromatic_schedules' => 'TicketID', 'phoromatic_results' => 'BenchmarkTicketID', 'phoromatic_v2_jobs' => 'TicketID'));
		$schedule_id = self::next_id($account_id, array('phoromatic_schedules' => 'ScheduleID', 'phoromatic_schedules_native_tests' => 'ScheduleID', 'phoromatic_schedules_triggers' => 'ScheduleID', 'phoromatic_results' => 'ScheduleID', 'phoromatic_v2_jobs' => 'ScheduleID'));
		// PublicKey stays NULL, so the trigger URL (event.php) can never fire it; no days, so it never fires on its own
		$ok = self::write_one('INSERT INTO phoromatic_schedules (AccountID, ScheduleID, Title, Description, State, ActiveOn, RunAt, RunTargetSystems, RunTargetGroups, RunPriority, LastModifiedBy, LastModifiedOn, PublicKey, TicketID) VALUES (:a, :s, :t, :d, 1, \'\', \'\', :sys, :grp, :prio, :by, :now, NULL, :tid)',
			array(':a' => $account_id, ':s' => $schedule_id, ':t' => $title, ':d' => $description, ':sys' => implode(',', $systems), ':grp' => implode(',', $groups), ':prio' => self::RUN_PRIORITY, ':by' => $user, ':now' => $now, ':tid' => $ticket_id));
		$rows = $suite !== null ? array(array('ref' => 'native:' . (int)$suite['SuiteID'], 'title' => $suite['Title'], 'options' => '{}', 'kind' => 'suite')) : $tests;
		foreach($rows as $position => $r)
		{
			$ok = $ok && self::write_one('INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, Description, AddedOn, AddedBy, Version, Kind) VALUES (:a, :s, :p, :r, :o, :d, :now, :by, NULL, :k)',
				array(':a' => $account_id, ':s' => $schedule_id, ':p' => $position, ':r' => $r['ref'], ':o' => $r['options'], ':d' => $r['title'], ':now' => $now, ':by' => $user, ':k' => isset($r['kind']) ? $r['kind'] : 'test'));
		}
		$trigger = self::trigger_name('Benchmark ticket');
		if($ok)
		{
			// a schedule that runs an administrator test (or restarts the PC) is an account administrator's to run, and audited
			$gate = phoromatic_catalog_sched::gate($account_id, $schedule_id);
			if(!$gate['allowed'])
			{
				self::end_tx(false);
				return $no(phoromatic_native_admin::NEEDS_ADMIN);
			}
			$ok = empty($gate['tests']) || phoromatic_native_admin::admin_change_audit($account_id, $schedule_id, 'run_now', null, $trigger, $gate['tests']);
		}
		$ok = $ok && self::write_one('INSERT INTO phoromatic_benchmark_tickets (AccountID, TicketID, TicketIssueTime, Title, ResultIdentifier, SuiteToRun, Description, State, LastModifiedBy, LastModifiedOn, RunTargetGroups, RunTargetSystems, Engine, ScheduleID) VALUES (:a, :tid, :time, :t, \'\', :suite, :d, 1, :by, :now, :grp, :sys, \'native\', :s)',
			array(':a' => $account_id, ':tid' => $ticket_id, ':time' => time(), ':t' => $title, ':suite' => $suite !== null ? $suite['Title'] : '', ':d' => $description, ':by' => $user, ':now' => $now, ':grp' => implode(',', $groups), ':sys' => implode(',', $systems), ':s' => $schedule_id));
		$ok = $ok && self::insert_trigger($account_id, $schedule_id, $trigger);
		if($ok)
		{
			phoromatic_add_activity_stream_event('benchmark', $ticket_id, 'added');
		}
		return self::end_tx($ok) ? array('ticket' => $ticket_id) : $no('The database did not take the ticket.');
	}
	protected static function trigger_name($what)
	{
		// seconds, so that a Repeat in the same minute is a new trigger
		return $_SESSION['UserName'] . ' - ' . $what . ' - ' . date('H:i:s j M Y');
	}
	protected static function insert_trigger($account_id, $schedule_id, $trigger, $sub_target = null)
	{
		return self::write_one('INSERT INTO phoromatic_schedules_triggers (AccountID, ScheduleID, Trigger, TriggeredOn, SubTarget) VALUES (:a, :s, :t, :now, :sub)',
			array(':a' => $account_id, ':s' => $schedule_id, ':t' => $trigger, ':now' => phoromatic_server::current_time(), ':sub' => $sub_target));
	}

	// ---- repeat, end, remove ----

	public static function ticket($account_id, $ticket_id)
	{
		return self::one('SELECT * FROM phoromatic_benchmark_tickets WHERE AccountID = :a AND TicketID = :t', array(':a' => $account_id, ':t' => (int)$ticket_id));
	}
	// null on success, else why nothing was changed
	public static function repeat($account_id, $ticket_id)
	{
		if(@phoromatic_server::$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was changed.';
		}
		$t = self::ticket($account_id, $ticket_id);
		if(!$t || !self::is_native($t))
		{
			self::end_tx(false);
			return 'Ticket not found.';
		}
		$trigger = self::trigger_name('Benchmark ticket');
		$gate = phoromatic_catalog_sched::gate($account_id, $t['ScheduleID']);
		if(!$gate['allowed'])
		{
			self::end_tx(false);
			return phoromatic_native_admin::NEEDS_ADMIN . ' Nothing was changed.';
		}
		$ok = empty($gate['tests']) || phoromatic_native_admin::admin_change_audit($account_id, $t['ScheduleID'], 'run_now', null, $trigger, $gate['tests']);
		$ok = $ok && self::set_state($account_id, $t, 1, time());
		$ok = $ok && self::insert_trigger($account_id, $t['ScheduleID'], $trigger);
		if($ok)
		{
			phoromatic_add_activity_stream_event('benchmark', (int)$t['TicketID'], 'modified');
		}
		return self::end_tx($ok) ? null : 'Nothing was changed: the database did not take it.';
	}
	// Nothing new is issued after this; a job already running finishes
	public static function end($account_id, $ticket_id)
	{
		if(@phoromatic_server::$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was changed.';
		}
		$t = self::ticket($account_id, $ticket_id);
		$ok = $t && self::is_native($t) && self::set_state($account_id, $t, 0, null);
		if($ok)
		{
			phoromatic_add_activity_stream_event('benchmark', (int)$t['TicketID'], 'modified');
		}
		return self::end_tx($ok) ? null : 'Nothing was changed.';
	}
	protected static function set_state($account_id, $t, $state, $issued)
	{
		$ok = self::write_one('UPDATE phoromatic_benchmark_tickets SET State = :st' . ($issued !== null ? ', TicketIssueTime = :time' : '') . ' WHERE AccountID = :a AND TicketID = :t',
			array(':a' => $account_id, ':t' => (int)$t['TicketID'], ':st' => $state) + ($issued !== null ? array(':time' => $issued) : array()));
		return $ok && self::write_one('UPDATE phoromatic_schedules SET State = :st WHERE AccountID = :a AND ScheduleID = :s AND TicketID = :t',
			array(':a' => $account_id, ':s' => (int)$t['ScheduleID'], ':t' => (int)$t['TicketID'], ':st' => $state));
	}
	// The ticket, its schedule, its rows and its triggers go; results stay as a removed PTS ticket's do
	public static function remove($account_id, $ticket_id, $stream = true)
	{
		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was changed.';
		}
		$t = self::ticket($account_id, $ticket_id);
		$ok = $t && self::is_native($t)
			&& self::write_one('DELETE FROM phoromatic_benchmark_tickets WHERE AccountID = :a AND TicketID = :t', array(':a' => $account_id, ':t' => (int)$ticket_id))
			&& self::write_one('DELETE FROM phoromatic_schedules WHERE AccountID = :a AND ScheduleID = :s AND TicketID = :t', array(':a' => $account_id, ':s' => (int)$t['ScheduleID'], ':t' => (int)$ticket_id));
		if($ok)
		{
			foreach(array('phoromatic_schedules_native_tests', 'phoromatic_schedules_triggers') as $table)
			{
				$stmt = $db->prepare('DELETE FROM ' . $table . ' WHERE AccountID = :a AND ScheduleID = :s');
				$stmt->bindValue(':a', $account_id);
				$stmt->bindValue(':s', (int)$t['ScheduleID']);
				$ok = $ok && $stmt->execute() !== false;
			}
			if($stream)
			{
				phoromatic_add_activity_stream_event('benchmark', (int)$ticket_id, 'removed');
			}
		}
		return self::end_tx($ok) ? null : 'Nothing was removed.';
	}

	// ---- bench rerun ----

	// "Run again on the current component" for a native ticket: one trigger per member, aimed at that member alone (it can only narrow who runs
	// it). Inside the caller's transaction. null, or why not.
	public static function bench_rerun($account_id, $ticket, $session_id, $system_ids)
	{
		// as the schedule page's Run Now does (gate(), the session's level)
		$gate = phoromatic_catalog_sched::gate($account_id, $ticket['ScheduleID']);
		if(!$gate['allowed'])
		{
			return phoromatic_native_admin::NEEDS_ADMIN . ' Nothing was changed.';
		}
		$what = 'Bench rerun S' . (int)$session_id;
		// one name for the whole request: the audit records it, and each member's trigger is it plus " - <SystemID>"
		$name = self::trigger_name($what);
		if(!empty($gate['tests']) && !phoromatic_native_admin::admin_change_audit($account_id, $ticket['ScheduleID'], 'run_now', null, $name, $gate['tests']))
		{
			return 'Nothing was changed: the audit record could not be written.';
		}
		foreach($system_ids as $system_id)
		{
			if(!self::insert_trigger($account_id, $ticket['ScheduleID'], $name . ' - ' . $system_id, $system_id))
			{
				return 'Nothing was changed: the database did not take the request.';
			}
		}
		return null;
	}
	// Whether a rerun of the ticket in this bench session was asked for in the last day
	public static function bench_rerun_requested($account_id, $ticket, $session_id)
	{
		return self::one('SELECT Trigger, TriggeredOn AS RequestedOn FROM phoromatic_schedules_triggers WHERE AccountID = :a AND ScheduleID = :s AND Trigger LIKE :like AND TriggeredOn >= :since',
			array(':a' => $account_id, ':s' => (int)$ticket['ScheduleID'], ':like' => '% - Bench rerun S' . (int)$session_id . ' - %', ':since' => date('Y-m-d H:i:s', time() - 86400)));
	}

	// ---- what each target has done ----

	// How a job that ended without success is worded, on a ticket and on the schedule and system pages: plain text (escape it on output),
	// the reason cleaned as the desk sent it
	public static function ended_text($job)
	{
		$p = self::ended_parts($job);
		return $p['state'] . ($p['reason'] !== '' ? ' (' . $p['reason'] . ')' : '');
	}
	// The same, in two pieces for the pages: the state ("Ended: failed", for a pill) and the reason as the desk sent it, cleaned and cut at 300
	// characters (the most the server keeps), for plain wrapped text beside or under the pill. Plain text, escape it on output.
	public static function ended_parts($job)
	{
		$why = trim((string)($job['EndStatus'] === 'deferred' ? $job['DeferredKind'] : $job['EndReason']));
		return array('state' => 'Ended: ' . $job['EndStatus'], 'reason' => $why !== '' ? phoromatic_catalog_sched::clean($why, 300) : '');
	}

	// SystemID => array(text, tone, upload PPRID or null) for the newest trigger that applies to the system
	public static function statuses($account_id, $ticket)
	{
		$out = array();
		$schedule = self::one('SELECT * FROM phoromatic_schedules WHERE AccountID = :a AND ScheduleID = :s', array(':a' => $account_id, ':s' => (int)$ticket['ScheduleID']));
		if(!$schedule)
		{
			return $out;
		}
		$triggers = self::rows('SELECT Trigger, TriggeredOn, SubTarget FROM phoromatic_schedules_triggers WHERE AccountID = :a AND ScheduleID = :s ORDER BY TriggeredOn DESC, rowid DESC', array(':a' => $account_id, ':s' => (int)$schedule['ScheduleID']));
		foreach(phoromatic_server::systems_associated_with_schedule($account_id, (int)$schedule['ScheduleID']) as $sid)
		{
			$sys = self::one('SELECT * FROM phoromatic_systems WHERE AccountID = :a AND SystemID = :y AND DeletedOn IS NULL', array(':a' => $account_id, ':y' => $sid));
			if(!$sys)
			{
				continue;
			}
			$trigger = null;
			foreach($triggers as $tr)
			{
				if($tr['SubTarget'] === null || in_array($sid, explode(',', $tr['SubTarget']), true))
				{
					$trigger = $tr;
					break;
				}
			}
			$job = $trigger === null ? null : self::one('SELECT State, EndStatus, EndReason, DeferredKind, UploadID FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y AND ScheduleID = :s AND Trigger = :t ORDER BY JobID DESC LIMIT 1',
				array(':a' => $account_id, ':y' => $sid, ':s' => (int)$schedule['ScheduleID'], ':t' => $trigger['Trigger']));
			$result = null;
			if($job !== null)
			{
				$r = self::one('SELECT PPRID FROM phoromatic_results WHERE AccountID = :a AND SystemID = :y AND BenchmarkTicketID = :t AND Trigger = :tr ORDER BY UploadID DESC LIMIT 1', array(':a' => $account_id, ':y' => $sid, ':t' => (int)$ticket['TicketID'], ':tr' => $trigger['Trigger']));
				$result = $r ? $r['PPRID'] : null;
			}
			if($job !== null && $job['State'] === 'issued')
			{
				$state = array('Issued', 'info');
			}
			else if($job !== null && $job['State'] === 'running')
			{
				$state = array('Running', 'info');
			}
			else if($job !== null && $job['EndStatus'] === 'ok')
			{
				$state = array('Done', 'good');
			}
			else if($job !== null)
			{
				$parts = self::ended_parts($job);
				$state = array($parts['state'], 'warn', $parts['reason']);
			}
			else if((int)$ticket['State'] != 1)
			{
				$state = array('Not run (the ticket was ended)', 'na');
			}
			else if($sys['EnginePolicy'] !== 'native')
			{
				$state = array('On the PHP engine, won\'t run this', 'warn');
			}
			else if(($hold = phoromatic_catalog_sched::hold($account_id, $sys, $schedule)) !== null)
			{
				$state = array($hold['text'], 'warn');
			}
			else if($trigger === null || substr($trigger['TriggeredOn'], 0, 10) < date('Y-m-d', time() - 86400))
			{
				$state = array('Not started: the system did not check in in time. Repeat issues it again.', 'warn');
			}
			else
			{
				$state = array('Waiting for the system to check in', 'info');
			}
			$out[$sid] = array('title' => $sys['Title'], 'text' => $state[0], 'tone' => $state[1], 'reason' => isset($state[2]) ? $state[2] : '', 'result' => $result);
		}
		return $out;
	}
}

?>
