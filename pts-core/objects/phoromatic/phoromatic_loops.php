<?php

/*
	Benchy
	phoromatic_loops.php: Baseline mode loops (B10, checkpoint 1.4): the schema step (70), the suite's loop settings, what a PC's results and phase reports
	say about a loop, and what the loop list and loop page read back.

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

// A loop belongs to one account and one system: every statement below is bound to AccountID (and SystemID where a PC writes), and a loop is found by the
// token's own account and system, never by anything in the body. What a PC says is kept as codes and numbers: the sentences are this file's, and the
// one piece of free text, the label the person typed, is cleaned on the way in and must be escaped by whatever prints it (it is user text; C1, C5).

class phoromatic_loops
{
	const SCHEMA_STEP = 70;     // every "is the schema new enough" check uses this, so renumbering the step is one line
	const MAX_ITERATIONS = 20;
	const MAX_LABEL = 200;      // characters; the engine refuses a longer one
	const SILENCE_SECONDS = 1800;   // "No word since" after this long without a report or a result
	const CANCEL_ENGINE = '0.19.3'; // the first engine that reads `cancel` in a report's reply
	const SIGNIN_SECONDS = 600;     // a restarting loop not heard from for this long is waiting for someone to sign in
	const MAX_REPORT = 8192;
	const GRACE_SECONDS = 3600;     // a loop's deadline is at most this far past its start plus the engine's 24 hours

	const KINDS = array('restart', 'session');
	const SIDES = array('without', 'with');
	const PHASES = array('checking' => 'Checking this PC', 'settling' => 'Waiting for the PC to settle', 'running' => 'Running the tests', 'cooling' => 'Cooling down', 'sending' => 'Sending results',
		'countdown' => 'Counting down to a restart', 'restarting' => 'Restarting', 'paused' => 'Paused', 'ended' => 'Ended');
	// the outcome of one iteration, as the engine's loop_iteration event says it
	const OUTCOMES = array('counted', 'practice', 'failed', 'left_out');
	// what is stored for an iteration whose result was deleted
	const DELETED = 'result_deleted';
	// the engine's reason codes (internal/loop) and the sentence for each. A code that is not here is stored as "other": a later engine's word is no refusal that a PC would retry.
	const REASONS = array(
		'settle_boot' => 'Waiting after start-up before testing.',
		'settle_update' => 'Waiting after an update of Benchy before testing.',
		'settle_wake' => 'Waiting after the PC woke up before testing.',
		'settle_signin' => 'Waiting after someone signed in before testing.',
		'cooldown' => 'Cooling down between runs.',
		'pause_requested' => 'Paused by someone at the PC.',
		'locked' => 'The screen is locked.',
		'wake_during_test' => 'The PC went to sleep or woke up during this run, so it was left out.',
		'wake_unreadable' => 'The PC\'s wake log could not be read, so this run was left out.',
		'test_failed' => 'A test failed.',
		'two_failed' => 'Two runs in a row failed, so the loop stopped.',
		'deadline' => 'The loop ran out of time (24 hours at most).',
		'cancelled' => 'Canceled.',
		'install_failed' => 'A test could not be installed.',
		'engine_stopped' => 'The Benchy engine on the PC stopped.',
		'unlock_timeout' => 'The screen stayed locked for too long.',
		'restart_stopped' => 'A program stopped the restart.',
		'restart_refused' => 'Windows refused the restart.',
		'other_signed_in' => 'Someone else is signed in on the PC, so it was not restarted.',
		'activity' => 'Someone used the PC during the countdown, so the restart waited.',
		'restart_limit' => 'The loop reached its limit of restarts.',
		'restart_during_test' => 'The PC restarted during a run, so it was left out.',
		'practice_failed' => 'The practice run failed, so the loop stopped.',
		'engine_changed' => 'Benchy was updated during the loop, so it stopped.',
		'suite_changed' => 'The suite changed during the loop, so it stopped.',
		'state_unwritable' => 'The PC could not save the loop\'s progress, so it did not restart.',
		'agent_too_old' => 'The Unattended agent on this PC is too old for restart loops. Update it.',
		'pc_lock_admin' => 'Benchy is running as administrator; restart loops need it without.',
		'pc_lock_failed' => 'The PC-wide loop file couldn\'t be made, so the restart didn\'t happen.',
		'watch_not_running' => 'None of the watched software is running on the PC, and this loop needs it running.',
		'watch_running' => 'Some of the watched software is running on the PC, and this loop needs it stopped.',
		// loops started from the server (B10 Phase 4): why a PC refused the start, and why such a loop paused or ended
		'server_restarts_off' => '\'Benchy may restart this PC\' is switched off at the PC.',
		'needs_desktop_agent' => 'The PC needs the Benchy app\'s agent (desktop mode).',
		'too_soon' => 'A loop started from the server already ran on this PC in the last 20 hours.',
		'busy' => 'The PC was busy with another run or loop.',
		'others_signed_in' => 'Someone else is signed in on the PC. A loop started from the server never signs them out.',
		'bad_job' => 'The PC could not read the job.',
		'tray_gone' => 'The Benchy app closed before it could take the start.',
		'tray_too_old' => 'The Benchy app on the PC is too old. Update it.',
		'no_answer' => 'The Benchy app did not answer in time.',
		'not_offered' => 'The PC was no longer offering this start.',
		'cancelled_server' => 'Canceled from the server.',
		'suite_unknown' => 'The Benchy app on the PC does not have this suite yet.',
		'not_restart_suite' => 'The suite on the PC is not set to restart it.',
		'check_blocked' => 'Benchy\'s check of the PC found a problem. Open Benchy at the PC to see it.',
		'other' => 'Something else happened; the PC gave no reason this server knows.');
	const SETTLE_REASONS = array('settle_boot', 'settle_update', 'settle_wake', 'settle_signin');

	public static function schema_sql()
	{
		return array(
			'CREATE TABLE IF NOT EXISTS phoromatic_loops (AccountID TEXT NOT NULL, SystemID TEXT NOT NULL, LoopKey TEXT NOT NULL, LoopNo INTEGER NOT NULL, SuiteID INTEGER, SuiteTitle TEXT, TestsHash TEXT, ' .
				'Kind TEXT NOT NULL, Planned INTEGER NOT NULL, State TEXT NOT NULL, Reason TEXT, Side TEXT, Label TEXT, Engine TEXT, ScheduleID INTEGER, StartedOn INTEGER, LastHeardOn INTEGER, DeadlineOn INTEGER, ' .
				'EndedOn INTEGER, CancelOn INTEGER, CancelBy TEXT, PRIMARY KEY (AccountID, SystemID, LoopKey), UNIQUE (AccountID, LoopNo))',
			'CREATE TABLE IF NOT EXISTS phoromatic_loop_iterations (AccountID TEXT NOT NULL, SystemID TEXT NOT NULL, LoopKey TEXT NOT NULL, Iteration INTEGER NOT NULL, RunID TEXT, UploadID INTEGER, ' .
				'Status TEXT NOT NULL, Reason TEXT, BootID TEXT, BootOn INTEGER, Fresh INTEGER NOT NULL DEFAULT 0, EnvJSON TEXT, StartedOn INTEGER, EndedOn INTEGER, PRIMARY KEY (AccountID, SystemID, LoopKey, Iteration))');
	}
	// table => array(column => definition)
	public static function added_columns()
	{
		return array('phoromatic_native_suites' => array('LoopJSON' => 'TEXT'), 'phoromatic_v2_jobs' => array('LoopKey' => 'TEXT', 'LoopIteration' => 'INTEGER'));
	}
	public static function ready()
	{
		return phoromatic_server::$db != null && phoromatic_server::read_database_version() >= self::SCHEMA_STEP;
	}

	// ---- small helpers ----

	protected static function rows($sql, $binds = array())
	{
		if(($stmt = @phoromatic_server::$db->prepare($sql)) === false)
		{
			return array();
		}
		foreach($binds as $k => $v)
		{
			$stmt->bindValue($k, $v);
		}
		$result = @$stmt->execute();
		$rows = array();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	// One write; false on failure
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
	protected static function is_int_in($v, $lo, $hi)
	{
		return is_int($v) && $v >= $lo && $v <= $hi;
	}
	// A time the PC gave (RFC 3339) as seconds, or null when it isn't one or is not near now (a clock that is days out says nothing useful)
	protected static function time_of($v, $now, $back = 172800, $ahead = 90000)
	{
		if(!is_string($v) || strlen($v) > 40 || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:.]+(Z|[+-][0-9]{2}:[0-9]{2})\z/', $v) !== 1)
		{
			return null;
		}
		$t = strtotime($v);
		return $t === false || $t < $now - $back || $t > $now + $ahead ? null : $t;
	}
	// The label a person typed: valid UTF-8, no control, format or private-use characters and no line breaks (C4), one space between words, at most MAX_LABEL characters; null when nothing is left.
	// It is still user text: whatever prints it escapes it.
	public static function clean_label($v)
	{
		if(!is_string($v) || strlen($v) > 4 * self::MAX_LABEL * 2 || preg_match('//u', $v) !== 1)
		{
			return null;
		}
		$v = preg_replace('/[\p{Cf}\p{Co}\p{Cs}\p{Cn}]+/u', '', $v);          // invisible format characters (zero-width, right-to-left override) and private use: gone
		$v = $v === null ? null : preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $v);   // control characters and line breaks: a space
		$v = $v === null ? '' : trim(preg_replace('/\p{Zs}+/u', ' ', $v));
		$chars = preg_split('//u', $v, -1, PREG_SPLIT_NO_EMPTY);
		if($chars === false || count($chars) > self::MAX_LABEL)
		{
			return null;   // the engine refuses a longer one, so nothing honest sends it
		}
		return $v === '' ? null : $v;
	}
	// A short ASCII word or version from the machine (an OS build, a browser version), or null
	protected static function fact($v, $max)
	{
		if(!is_string($v))
		{
			return null;
		}
		$v = trim(preg_replace('/[^\x20-\x7e]/', '', $v));
		return $v === '' ? null : substr($v, 0, $max);
	}
	public static function reason_code($v)
	{
		return is_string($v) && isset(self::REASONS[$v]) ? $v : 'other';
	}
	public static function reason_text($code)
	{
		return $code === null || $code === '' ? '' : (isset(self::REASONS[$code]) ? self::REASONS[$code] : self::REASONS['other']);
	}
	public static function phase_text($state)
	{
		return isset(self::PHASES[$state]) ? self::PHASES[$state] : 'Unknown';
	}

	// ---- the suite's settings (design section 2) ----

	// Checks and normalizes settings given as an array (iterations, restart, settle_min, cooldown_min; every key optional). array(error or null, settings or null). A bad value refuses the
	// whole; `restart` counts only as a true boolean (N1). Without restarts the settle wait is 10 whatever was given, as the engine does for a loop done by hand.
	public static function settings_check($in)
	{
		if(!is_array($in))
		{
			return array('The Baseline mode settings are not a set of values.', null);
		}
		$restart = isset($in['restart']) && $in['restart'] === true;
		$read = function($key, $lo, $hi, $default, $name) use ($in)
		{
			if(!array_key_exists($key, $in) || $in[$key] === null || $in[$key] === '')
			{
				return array($default, null);
			}
			$v = $in[$key];
			if(is_string($v) && preg_match('/^[0-9]{1,3}\z/', $v) === 1)
			{
				$v = (int)$v;
			}
			return is_int($v) && $v >= $lo && $v <= $hi ? array($v, null) : array(null, $name . ' has to be a whole number from ' . $lo . ' to ' . $hi . '.');
		};
		list($iterations, $e1) = $read('iterations', 1, self::MAX_ITERATIONS, 3, 'The number of runs');
		list($settle, $e2) = $restart ? $read('settle_min', 5, 30, 10, 'The settle wait') : array(10, null);
		list($cooldown, $e3) = $read('cooldown_min', 0, 10, 1, 'The cooldown');
		foreach(array($e1, $e2, $e3) as $e)
		{
			if($e !== null)
			{
				return array($e, null);
			}
		}
		return array(null, array('v' => 1, 'iterations' => $iterations, 'restart' => $restart, 'settle_min' => $settle, 'cooldown_min' => $cooldown));
	}
	// What a suite form posts: loop_on ('1' to switch Baseline mode on), loop_iterations, loop_restart ('1'), loop_settle_min, loop_cooldown_min. array(error or null, settings or null); null settings is "off".
	public static function settings_from_form($post)
	{
		if(!is_array($post) || !isset($post['loop_on']) || $post['loop_on'] !== '1')
		{
			return array(null, null);
		}
		$in = array('restart' => isset($post['loop_restart']) && $post['loop_restart'] === '1');
		foreach(array('iterations' => 'loop_iterations', 'settle_min' => 'loop_settle_min', 'cooldown_min' => 'loop_cooldown_min') as $key => $field)
		{
			if(isset($post[$field]) && is_string($post[$field]))
			{
				$in[$key] = trim($post[$field]);
			}
			else if(isset($post[$field]))
			{
				return array('The Baseline mode settings are not valid.', null);
			}
		}
		return self::settings_check($in);
	}
	// The stored text of a suite's settings read back as settings, or null when it is empty or not in range (what GET /api/v2/suites sends as `loop`)
	public static function settings_of($json)
	{
		if($json === null || $json === '')
		{
			return null;
		}
		$d = json_decode((string)$json, true);
		if(!is_array($d) || !isset($d['v']) || $d['v'] !== 1)
		{
			return null;
		}
		list($why, $s) = self::settings_check($d);
		return $why === null && $s !== null && array_key_exists('restart', $d) && is_bool($d['restart']) ? $s : null;
	}
	public static function settings_json($settings)
	{
		return $settings === null ? null : json_encode($settings, JSON_UNESCAPED_SLASHES);
	}

	// ---- the loop object of a result (design section 3) ----

	// The loop object of a run, checked the way the engine writes it (internal/loopres), as array(...) of what is kept, or null when it is not one this server can use (the result is still stored, ungrouped)
	public static function parse_loop($l, $now = null)
	{
		$now = $now === null ? time() : $now;
		if(!is_array($l) || !isset($l['v']) || $l['v'] !== 1 || !isset($l['id']) || !is_string($l['id']) || preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{5,63}\z/', $l['id']) !== 1)
		{
			return null;
		}
		if(!isset($l['kind']) || !in_array($l['kind'], self::KINDS, true) || (isset($l['side']) && !in_array($l['side'], self::SIDES, true)))
		{
			return null;
		}
		if(!isset($l['planned'], $l['iteration']) || !self::is_int_in($l['planned'], 1, self::MAX_ITERATIONS) || !self::is_int_in($l['iteration'], 0, $l['planned']))
		{
			return null;
		}
		$s = isset($l['suite']) && is_array($l['suite']) ? $l['suite'] : array();
		if(!isset($s['id'], $s['revision'], $s['tests_sha256']) || !self::is_int_in($s['id'], 0, 2147483647) || !self::is_int_in($s['revision'], 0, 2147483647) || !is_string($s['tests_sha256']) || preg_match('/^[0-9a-f]{64}\z/', $s['tests_sha256']) !== 1)
		{
			return null;
		}
		$b = isset($l['boot']) && is_array($l['boot']) ? $l['boot'] : array();
		if(!isset($b['id'], $b['at'], $b['fresh']) || !is_string($b['id']) || preg_match('/^[0-9A-Za-z-]{8,64}\z/', $b['id']) !== 1 || !is_bool($b['fresh']) || ($at = self::time_of($b['at'], $now, 31536000, 86400)) === null)
		{
			return null;
		}
		$e = isset($l['env']) && is_array($l['env']) ? $l['env'] : array();
		$power = array('ac', 'battery', 'unknown');
		$mode = isset($e['power_mode']) && is_string($e['power_mode']) && preg_match('/^[a-z_-]{1,30}\z/', $e['power_mode']) === 1 ? $e['power_mode'] : 'unknown';
		$env = array('os_build' => (string)self::fact(isset($e['os_build']) ? $e['os_build'] : null, 40),
			'power_source' => isset($e['power_source']) && in_array($e['power_source'], $power, true) ? $e['power_source'] : 'unknown', 'power_mode' => $mode,
			'office' => self::fact(isset($e['office']) ? $e['office'] : null, 40), 'edge' => self::fact(isset($e['edge']) ? $e['edge'] : null, 40), 'locked' => isset($e['locked']) && $e['locked'] === true);
		// a label that can't be kept (too long, not text) is left off; the loop is still grouped
		$label = isset($l['label']) ? self::clean_label($l['label']) : null;
		return array('id' => $l['id'], 'kind' => $l['kind'], 'side' => isset($l['side']) ? $l['side'] : null, 'label' => $label, 'iteration' => $l['iteration'], 'planned' => $l['planned'],
			'suite_id' => $s['id'], 'suite_revision' => $s['revision'], 'tests_sha256' => $s['tests_sha256'], 'boot_id' => $b['id'], 'boot_at' => $at, 'fresh' => $b['fresh'], 'env' => $env,
			'left_out' => isset($l['left_out']) && is_string($l['left_out']) && $l['left_out'] !== '' ? self::reason_code($l['left_out']) : null);
	}

	// ---- writing: results and reports ----

	protected static function suite_title($account_id, $suite_id)
	{
		$r = self::rows('SELECT Title FROM phoromatic_native_suites WHERE AccountID = :a AND SuiteID = :s', array(':a' => $account_id, ':s' => (int)$suite_id));
		return empty($r) ? null : substr((string)$r[0]['Title'], 0, 100);
	}
	// The loop's row, made if it isn't there (inside the caller's transaction). $first has what a new row is made from: kind, planned, side, label, suite_id, tests_sha256, engine, schedule, started.
	// An existing row keeps what it has (a person may have set the side and label since); a loop the same PC names with another kind or suite is not the one this was made for, so null comes back and the caller leaves it ungrouped.
	protected static function ensure($account_id, $system_id, $key, $first, $now)
	{
		$have = self::rows('SELECT * FROM phoromatic_loops WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k', array(':a' => $account_id, ':y' => $system_id, ':k' => $key));
		if(!empty($have))
		{
			$h = $have[0];
			if($h['Kind'] !== $first['kind'] || (int)$h['SuiteID'] !== (int)$first['suite_id'] || $h['TestsHash'] !== $first['tests_sha256'])
			{
				return null;
			}
			if(($h['Side'] === null && $first['side'] !== null) || ($h['Label'] === null && $first['label'] !== null))
			{
				// a report that made the row without them: the first word that has them fills them in (never over a value that is there)
				return self::run('UPDATE phoromatic_loops SET Side = COALESCE(Side, :side), Label = COALESCE(Label, :label) WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k',
					array(':side' => $first['side'], ':label' => $first['label'], ':a' => $account_id, ':y' => $system_id, ':k' => $key)) ? array_merge($h, array('Side' => $h['Side'] === null ? $first['side'] : $h['Side'], 'Label' => $h['Label'] === null ? $first['label'] : $h['Label'])) : false;
			}
			if(isset($first['started']) && $first['started'] !== null && $h['StartedOn'] !== null && min($first['started'], $now) < (int)$h['StartedOn'])
			{
				// an earlier run arrived after a later one: the loop started when its earliest run did, and the 24-hour deadline follows
				$st = min($first['started'], $now);
				if(!self::run('UPDATE phoromatic_loops SET StartedOn = :st, DeadlineOn = :dl WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k', array(':st' => $st, ':dl' => $st + 86400 + self::GRACE_SECONDS, ':a' => $account_id, ':y' => $system_id, ':k' => $key)))
				{
					return false;
				}
				$h['StartedOn'] = $st;
				$h['DeadlineOn'] = $st + 86400 + self::GRACE_SECONDS;
			}
			return $h;
		}
		$no = self::rows('SELECT COALESCE(MAX(LoopNo), 0) + 1 AS n FROM phoromatic_loops WHERE AccountID = :a', array(':a' => $account_id));
		$started = isset($first['started']) && $first['started'] !== null ? min($first['started'], $now) : $now;
		$ok = self::run('INSERT INTO phoromatic_loops (AccountID, SystemID, LoopKey, LoopNo, SuiteID, SuiteTitle, TestsHash, Kind, Planned, State, Side, Label, Engine, ScheduleID, StartedOn, LastHeardOn, DeadlineOn) ' .
			'VALUES (:a, :y, :k, :n, :s, :t, :h, :kind, :p, \'running\', :side, :label, :eng, :sch, :st, :now, :dl)',
			array(':a' => $account_id, ':y' => $system_id, ':k' => $key, ':n' => (int)$no[0]['n'], ':s' => (int)$first['suite_id'], ':t' => self::suite_title($account_id, $first['suite_id']), ':h' => $first['tests_sha256'],
				':kind' => $first['kind'], ':p' => (int)$first['planned'], ':side' => $first['side'], ':label' => $first['label'], ':eng' => isset($first['engine']) ? $first['engine'] : null,
				':sch' => isset($first['schedule']) && $first['schedule'] ? (int)$first['schedule'] : null, ':st' => $started, ':now' => $now, ':dl' => $started + 86400 + self::GRACE_SECONDS));
		if(!$ok)
		{
			return false;
		}
		return self::rows('SELECT * FROM phoromatic_loops WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k', array(':a' => $account_id, ':y' => $system_id, ':k' => $key))[0];
	}
	// Notes a PC's word on a loop: the time heard, and never backwards
	protected static function heard($account_id, $system_id, $key, $now)
	{
		return self::run('UPDATE phoromatic_loops SET LastHeardOn = MAX(COALESCE(LastHeardOn, 0), :now) WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k', array(':now' => $now, ':a' => $account_id, ':y' => $system_id, ':k' => $key));
	}
	// The run of a saved result that has a valid loop object, filed in the caller's transaction (BEGIN IMMEDIATE is held, so the loop number and the iteration are taken without a race): the loop's row if
	// it is not there, and the iteration's. The same run again changes nothing. true when nothing is wrong (also for a result with no loop, or one this server leaves ungrouped); false only when a write failed, so the caller rolls back.
	public static function record_result($account_id, $system_id, $run, $upload_id, $schedule_id = null)
	{
		if(!self::ready() || !is_array($run) || !isset($run['loop']))
		{
			return true;
		}
		$now = time();
		if(($l = self::parse_loop($run['loop'], $now)) === null)
		{
			return true;
		}
		$engine = isset($run['engine']['version']) ? self::fact($run['engine']['version'], 40) : null;
		$loop = self::ensure($account_id, $system_id, $l['id'], array('kind' => $l['kind'], 'planned' => $l['planned'], 'side' => $l['side'], 'label' => $l['label'], 'suite_id' => $l['suite_id'],
			'tests_sha256' => $l['tests_sha256'], 'engine' => $engine, 'schedule' => $schedule_id, 'started' => self::time_of(isset($run['started']) ? $run['started'] : null, $now)), $now);
		if($loop === false)
		{
			return false;
		}
		if($loop === null)
		{
			return true;
		}
		$run_id = isset($run['run']) && is_string($run['run']) ? substr($run['run'], 0, 64) : null;
		$status = $l['left_out'] !== null ? 'left_out' : ($l['iteration'] === 0 ? 'practice' : 'counted');
		$have = self::rows('SELECT RunID, UploadID, Status FROM phoromatic_loop_iterations WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k AND Iteration = :i',
			array(':a' => $account_id, ':y' => $system_id, ':k' => $l['id'], ':i' => $l['iteration']));
		$binds = array(':a' => $account_id, ':y' => $system_id, ':k' => $l['id'], ':i' => $l['iteration'], ':run' => $run_id, ':u' => (int)$upload_id, ':st' => $status, ':reason' => $l['left_out'],
			':boot' => $l['boot_id'], ':bon' => $l['boot_at'], ':fresh' => $l['fresh'] ? 1 : 0, ':env' => json_encode($l['env'], JSON_UNESCAPED_SLASHES),
			':s' => self::time_of(isset($run['started']) ? $run['started'] : null, $now), ':e' => self::time_of(isset($run['ended']) ? $run['ended'] : null, $now));
		if(empty($have))
		{
			$ok = self::run('INSERT INTO phoromatic_loop_iterations (AccountID, SystemID, LoopKey, Iteration, RunID, UploadID, Status, Reason, BootID, BootOn, Fresh, EnvJSON, StartedOn, EndedOn) ' .
				'VALUES (:a, :y, :k, :i, :run, :u, :st, :reason, :boot, :bon, :fresh, :env, :s, :e)', $binds);
		}
		else if($have[0]['UploadID'] !== null && ($have[0]['RunID'] === $run_id || (int)$have[0]['UploadID'] === (int)$upload_id))
		{
			$ok = true;   // this run again: nothing changes
		}
		else if($have[0]['UploadID'] === null || $have[0]['Status'] !== 'counted' && $have[0]['Status'] !== 'practice')
		{
			// the place the PC reported ahead of its result, or an earlier try that did not count: this run takes it. A try that counted keeps it (the first result stands).
			$ok = self::run('UPDATE phoromatic_loop_iterations SET RunID = :run, UploadID = :u, Status = :st, Reason = :reason, BootID = :boot, BootOn = :bon, Fresh = :fresh, EnvJSON = :env, StartedOn = :s, EndedOn = :e ' .
				'WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k AND Iteration = :i', $binds);
		}
		else
		{
			$ok = true;
		}
		return $ok && self::heard($account_id, $system_id, $l['id'], $now);
	}
	// A result is deleted: the iteration that held it says so, and no longer waits for it (the loop can still read "All results are in")
	public static function result_deleted($account_id, $upload_id)
	{
		if(!self::ready())
		{
			return;
		}
		self::run('UPDATE phoromatic_loop_iterations SET UploadID = NULL, Status = :d WHERE AccountID = :a AND UploadID = :u AND Status IN (\'counted\', \'practice\')', array(':d' => self::DELETED, ':a' => $account_id, ':u' => (int)$upload_id));
	}

	// POST /api/v2/loops/<id>: what the body of a phase report (already checked against the schema) says, as array(status, body). The loop is the token's own account and system's; the report can make its row,
	// and nothing else. The reply says whether to stop: true once an administrator pressed Cancel loop.
	public static function report($account_id, $system_id, $key, $b)
	{
		$now = time();
		if(!self::ready())
		{
			return array(503, array('error' => array('code' => 'server_error', 'message' => 'The server is still upgrading its database; try again.')));
		}
		if(preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{5,63}\z/', $key) !== 1)
		{
			return array(404, array('error' => array('code' => 'not_found', 'message' => 'No such loop.')));
		}
		if($b['planned'] > self::MAX_ITERATIONS || isset($b['suite']['id']) && $b['suite']['id'] > 2147483647)
		{
			return array(400, array('error' => array('code' => 'bad_request', 'message' => 'The loop plans more runs than a loop may have.')));
		}
		$phase = $b['phase'];
		$reason = isset($b['reason']) && $b['reason'] !== null ? self::reason_code($b['reason']) : null;
		// an iteration's own reason: only from outcome_reason, never from the phase reason; absent leaves what is stored
		$outcome_reason = isset($b['outcome_reason']) && $b['outcome_reason'] !== null ? self::reason_code($b['outcome_reason']) : null;
		$suite = isset($b['suite']) && is_array($b['suite']) ? $b['suite'] : null;
		$label = isset($b['label']) ? self::clean_label($b['label']) : null;
		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			return array(503, array('error' => array('code' => 'server_error', 'message' => 'The server is busy; try again.')));
		}
		$ok = true;
		$cancel = false;
		$loop = self::ensure($account_id, $system_id, $key, array('kind' => $b['kind'], 'planned' => $b['planned'], 'side' => isset($b['side']) ? $b['side'] : null, 'label' => $label,
			'suite_id' => $suite['id'], 'tests_sha256' => $suite['tests_sha256'], 'engine' => isset($b['engine']) ? self::fact($b['engine'], 40) : null, 'schedule' => null,
			'started' => self::time_of(isset($b['started']) ? $b['started'] : null, $now)), $now);
		if($loop === false)
		{
			$ok = false;
		}
		else if($loop === null)
		{
			@$db->exec('ROLLBACK');
			return array(400, array('error' => array('code' => 'bad_request', 'message' => 'This loop was started as another kind of loop, or for another suite.')));
		}
		else
		{
			$ended = $loop['State'] === 'ended';
			$deadline = self::time_of(isset($b['deadline']) ? $b['deadline'] : null, $now);
			$cap = (int)$loop['StartedOn'] + 86400 + self::GRACE_SECONDS;
			// an ended loop stays ended (a late report about a result still changes its iterations); a loop that is going on takes the phase
			if(!$ended)
			{
				$ok = self::run('UPDATE phoromatic_loops SET State = :s, Reason = :r, DeadlineOn = :d, EndedOn = :e WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k',
					array(':s' => $phase, ':r' => $reason, ':d' => $deadline === null ? $loop['DeadlineOn'] : min($deadline, $cap), ':e' => $phase === 'ended' ? $now : null, ':a' => $account_id, ':y' => $system_id, ':k' => $key));
			}
			$ok = $ok && self::heard($account_id, $system_id, $key, $now);
			if($ok && isset($b['start_job']) && $loop['ScheduleID'] === null)
			{
				$ok = self::link_start($account_id, $system_id, $key, (int)$b['start_job']);
			}
			if($ok && isset($b['iteration']) && $b['iteration'] !== null)
			{
				$ok = self::note_iteration($account_id, $system_id, $key, (int)$b['iteration'], isset($b['outcome']) ? $b['outcome'] : null, $outcome_reason, isset($b['run']) ? $b['run'] : null, (int)$loop['Planned'], $now);
			}
			$cancel = $loop['CancelOn'] !== null;
		}
		if(!$ok || @$db->exec('COMMIT') === false)
		{
			@$db->exec('ROLLBACK');
			return array(500, array('error' => array('code' => 'server_error', 'message' => 'The report could not be saved.')));
		}
		return array(200, array('cancel' => $cancel));
	}
	// The schedule of a loop the server started comes from the start job's own row, never from the report: the job has to be this system's, a loop start that was issued
	// and not refused, and not another loop's already. A start job that is none of that is ignored.
	protected static function link_start($account_id, $system_id, $key, $job_id)
	{
		$job = self::rows('SELECT ScheduleID FROM phoromatic_v2_jobs WHERE JobID = :j AND AccountID = :a AND SystemID = :y AND Kind = \'loop_start\' AND State <> \'waiting\' ' .
			'AND COALESCE(EndStatus, \'\') NOT IN (\'refused\', \'not_started\') AND (LoopKey IS NULL OR LoopKey = :k)', array(':j' => $job_id, ':a' => $account_id, ':y' => $system_id, ':k' => $key));
		if(empty($job) || $job[0]['ScheduleID'] === null)
		{
			return true;
		}
		return self::run('UPDATE phoromatic_loops SET ScheduleID = :s WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k', array(':s' => (int)$job[0]['ScheduleID'], ':a' => $account_id, ':y' => $system_id, ':k' => $key)) &&
			self::run('UPDATE phoromatic_v2_jobs SET LoopKey = :k WHERE JobID = :j AND AccountID = :a AND SystemID = :y', array(':k' => $key, ':j' => $job_id, ':a' => $account_id, ':y' => $system_id));
	}
	// What a report says about one iteration: that it ended, how, and which run it was. A result that is already stored under it keeps its place; only the outcome of one that has none yet is taken.
	protected static function note_iteration($account_id, $system_id, $key, $iteration, $outcome, $reason, $run, $planned, $now)
	{
		if($outcome === null || !in_array($outcome, self::OUTCOMES, true) || $iteration < 0 || $iteration > $planned)
		{
			return true;
		}
		$have = self::rows('SELECT UploadID FROM phoromatic_loop_iterations WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k AND Iteration = :i', array(':a' => $account_id, ':y' => $system_id, ':k' => $key, ':i' => $iteration));
		if(!empty($have))
		{
			// a changed status takes its own reason (or none): the old reason belonged to the old status (locked left_out, then counted); the same status keeps what it has when this word has none
			return $have[0]['UploadID'] !== null || self::run('UPDATE phoromatic_loop_iterations SET Reason = CASE WHEN :s = Status THEN COALESCE(:r, Reason) ELSE :r END, Status = :s WHERE AccountID = :a AND SystemID = :y AND LoopKey = :k AND Iteration = :i AND UploadID IS NULL',
				array(':s' => $outcome, ':r' => $reason, ':a' => $account_id, ':y' => $system_id, ':k' => $key, ':i' => $iteration));
		}
		return self::run('INSERT INTO phoromatic_loop_iterations (AccountID, SystemID, LoopKey, Iteration, RunID, Status, Reason, Fresh) VALUES (:a, :y, :k, :i, :run, :s, :r, 0)',
			array(':a' => $account_id, ':y' => $system_id, ':k' => $key, ':i' => $iteration, ':run' => is_string($run) ? substr($run, 0, 64) : null, ':s' => $outcome, ':r' => $reason));
	}

	// ---- the job hold (design section 5): a PC with an open loop is given no job ----

	// The newest loop of this system, or of any system of the account whose live token was enrolled by the same machine id (the id the engine derives from the PC's own id, the same for
	// every Windows user on it, so the person's engine and the Unattended agent under another user agree), when that loop is open: not ended and not past its deadline. Only a system's
	// newest loop holds, and only until its deadline, which the report route keeps within 25 hours of the start. A row or null. No machine id on the token means the system alone.
	public static function open_on_pc($account_id, $system_id, $now = null)
	{
		if(!self::ready())
		{
			return null;
		}
		$now = $now === null ? time() : $now;
		$r = self::rows('SELECT l.* FROM phoromatic_loops l WHERE l.AccountID = :a AND l.State != \'ended\' AND l.CancelOn IS NULL AND l.DeadlineOn > :now ' .
			'AND l.LoopNo = (SELECT MAX(x.LoopNo) FROM phoromatic_loops x WHERE x.AccountID = l.AccountID AND x.SystemID = l.SystemID) ' .
			'AND (l.SystemID = :y OR l.SystemID IN (SELECT t2.SystemID FROM phoromatic_system_tokens t1 ' .
				'JOIN phoromatic_system_tokens t2 ON t2.AccountID = t1.AccountID AND t2.MachineID = t1.MachineID AND t2.RevokedOn IS NULL ' .
				'JOIN phoromatic_systems s ON s.AccountID = t2.AccountID AND s.SystemID = t2.SystemID AND s.DeletedOn IS NULL ' .
				'WHERE t1.AccountID = :a AND t1.SystemID = :y AND t1.RevokedOn IS NULL AND t1.MachineID IS NOT NULL AND t1.MachineID != \'\')) ' .
			'ORDER BY l.LoopNo DESC LIMIT 1', array(':a' => $account_id, ':y' => $system_id, ':now' => (int)$now));
		return empty($r) ? null : $r[0];
	}

	// ---- reading, for the loop list and the loop page ----

	// What a row of loops says about itself, worked out from the row and its iterations (the caller passes $counts: status => number, and $waiting: finished iterations with no stored result that can be opened)
	protected static function describe($row, $counts, $waiting, $last_iteration, $now)
	{
		$ended = $row['State'] === 'ended';
		$silent = !$ended && $row['LastHeardOn'] !== null && $now - (int)$row['LastHeardOn'] > self::SILENCE_SECONDS;
		$row['No'] = (int)$row['LoopNo'];
		$row['counts'] = $counts;
		$row['waiting_results'] = $waiting;
		$row['ended'] = $ended;
		// "All results are in" only when the loop has ended and every finished iteration has a stored result
		$row['all_in'] = $ended && $waiting === 0;
		// "No word since" after 30 minutes of silence, with the last iteration received
		$row['silent'] = $silent;
		$row['last_iteration'] = $last_iteration;
		$row['state_text'] = self::phase_text($row['State']);
		$row['reason_text'] = self::reason_text($row['Reason']);
		// B10 Phase 4: a restart loop that waits at the sign-in screen, or ran out of time there (worked out, never written)
		$row['wait'] = null;
		$row['wait_text'] = null;
		if(!$ended && $row['Kind'] === 'restart' && $row['DeadlineOn'] !== null)
		{
			$deadline = date('M j, g:i A', (int)$row['DeadlineOn']);
			if($now > (int)$row['DeadlineOn'])
			{
				$row['wait'] = 'expired';
				$row['wait_text'] = 'Ran out of time: nobody signed in before ' . $deadline . '.';
			}
			else if($row['State'] === 'restarting' && $row['CancelOn'] === null && $row['LastHeardOn'] !== null && $now - (int)$row['LastHeardOn'] > self::SIGNIN_SECONDS)
			{
				$row['wait'] = 'signin';
				$row['wait_text'] = 'Waiting for someone to sign in at ' . $row['SystemTitle'] . ' since ' . date('M j, g:i A', (int)$row['LastHeardOn']) . '. Ends by itself at ' . $deadline . '.';
			}
		}
		return $row;
	}
	// The account's loops, newest first: the loop rows with the system's title, the counts of their iterations by status and the derived words ("all_in", "silent"). Text fields (Label, SuiteTitle, SystemTitle) are
	// the person's or the PC's own and must be escaped by whatever prints them.
	public static function all($account_id, $limit = 200, $offset = 0)
	{
		if(!self::ready())
		{
			return array();
		}
		$limit = max(1, min(500, (int)$limit));
		$out = array();
		$now = time();
		foreach(self::rows('SELECT l.*, (SELECT s.Title FROM phoromatic_systems s WHERE s.AccountID = l.AccountID AND s.SystemID = l.SystemID) AS SystemTitle FROM phoromatic_loops l WHERE l.AccountID = :a ORDER BY l.LoopNo DESC LIMIT ' . $limit . ' OFFSET ' . max(0, (int)$offset), array(':a' => $account_id)) as $l)
		{
			$out[] = self::describe_row($account_id, $l, $now);
		}
		return $out;
	}
	protected static function describe_row($account_id, $l, $now)
	{
		$counts = array();
		$waiting = 0;
		$last = null;
		foreach(self::rows('SELECT Iteration, Status, UploadID, (SELECT p.PPRID FROM phoromatic_results p WHERE p.AccountID = i.AccountID AND p.UploadID = i.UploadID) AS PPRID FROM phoromatic_loop_iterations i WHERE i.AccountID = :a AND i.SystemID = :y AND i.LoopKey = :k ORDER BY i.Iteration', array(':a' => $account_id, ':y' => $l['SystemID'], ':k' => $l['LoopKey'])) as $i)
		{
			$counts[$i['Status']] = isset($counts[$i['Status']]) ? $counts[$i['Status']] + 1 : 1;
			$waiting += ($i['Status'] === 'counted' || $i['Status'] === 'practice') && ($i['UploadID'] === null || $i['PPRID'] === null) ? 1 : 0;
			$last = $i['UploadID'] !== null ? (int)$i['Iteration'] : $last;
		}
		return self::describe($l, $counts, $waiting, $last, $now);
	}
	// One loop by the number people see ("Loop 14") with its iterations (each with the result's PPRID when one is stored, the sentence for its reason and its environment as an array), or null
	public static function get($account_id, $loop_no)
	{
		if(!self::ready() || !is_int($loop_no) && !ctype_digit((string)$loop_no))
		{
			return null;
		}
		$r = self::rows('SELECT l.*, (SELECT s.Title FROM phoromatic_systems s WHERE s.AccountID = l.AccountID AND s.SystemID = l.SystemID) AS SystemTitle FROM phoromatic_loops l WHERE l.AccountID = :a AND l.LoopNo = :n', array(':a' => $account_id, ':n' => (int)$loop_no));
		if(empty($r))
		{
			return null;
		}
		$loop = self::describe_row($account_id, $r[0], time());
		$loop['iterations'] = array();
		foreach(self::rows('SELECT i.*, (SELECT p.PPRID FROM phoromatic_results p WHERE p.AccountID = i.AccountID AND p.UploadID = i.UploadID) AS PPRID FROM phoromatic_loop_iterations i WHERE i.AccountID = :a AND i.SystemID = :y AND i.LoopKey = :k ORDER BY i.Iteration',
			array(':a' => $account_id, ':y' => $r[0]['SystemID'], ':k' => $r[0]['LoopKey'])) as $i)
		{
			$env = json_decode((string)$i['EnvJSON'], true);
			$i['env'] = is_array($env) ? $env : array();
			$i['reason_text'] = self::reason_text($i['Reason']);
			$i['status_text'] = $i['Status'] === self::DELETED ? 'Result deleted' : ($i['Status'] === 'left_out' ? 'Left out' : ($i['Status'] === 'practice' ? 'Practice' : ucfirst($i['Status'])));
			$loop['iterations'][] = $i;
		}
		return $loop;
	}

	// ---- for the comparison page (B10 2.2) ----

	const MAX_PEERS = 40;   // loops one comparison reads (newest first); a person's own comparison has a handful

	// The loops the comparison can start from one loop: this account's, on the same system, with the same test list and kind, marked without or with. Newest first.
	// array of array('No', 'Side', 'Label'). Another account's loop is never here (every statement is bound to the account).
	public static function peers($account_id, $loop)
	{
		if(!self::ready())
		{
			return array();
		}
		$out = array();
		foreach(self::rows('SELECT LoopNo, Side, Label FROM phoromatic_loops WHERE AccountID = :a AND SystemID = :y AND Kind = :k AND TestsHash IS :t AND Side IN (\'without\', \'with\') ORDER BY LoopNo DESC LIMIT ' . self::MAX_PEERS,
			array(':a' => $account_id, ':y' => $loop['SystemID'], ':k' => $loop['Kind'], ':t' => $loop['TestsHash'])) as $r)
		{
			$out[] = array('No' => (int)$r['LoopNo'], 'Side' => $r['Side'], 'Label' => $r['Label']);
		}
		return $out;
	}
	// The loops the picker lists for one loop: this account's, newest first. 'same' is the same PC, test list and kind (any side or none); 'other' is every other
	// loop marked without or with, each with why it is not offered ('pc', 'tests' or 'kind'). Each row: No, Side, Label, State, StartedOn, ScheduleID, SystemTitle, SuiteTitle.
	// Every statement is bound to the account.
	public static function candidates($account_id, $loop)
	{
		$out = array('same' => array(), 'other' => array());
		if(!self::ready())
		{
			return $out;
		}
		foreach(self::rows('SELECT l.LoopNo, l.Side, l.Label, l.State, l.StartedOn, l.ScheduleID, l.SuiteTitle, l.SystemID, l.Kind, l.TestsHash, (SELECT s.Title FROM phoromatic_systems s WHERE s.AccountID = l.AccountID AND s.SystemID = l.SystemID) AS SystemTitle ' .
			'FROM phoromatic_loops l WHERE l.AccountID = :a ORDER BY l.LoopNo DESC LIMIT ' . (4 * self::MAX_PEERS), array(':a' => $account_id)) as $r)
		{
			$row = array('No' => (int)$r['LoopNo'], 'Side' => $r['Side'], 'Label' => $r['Label'], 'State' => $r['State'], 'StartedOn' => $r['StartedOn'], 'ScheduleID' => $r['ScheduleID'], 'SystemTitle' => $r['SystemTitle'], 'SuiteTitle' => $r['SuiteTitle']);
			if($r['SystemID'] === $loop['SystemID'] && $r['Kind'] === $loop['Kind'] && $r['TestsHash'] === $loop['TestsHash'])
			{
				if(count($out['same']) < self::MAX_PEERS)
				{
					$out['same'][] = $row;
				}
			}
			else if(($r['Side'] === 'without' || $r['Side'] === 'with') && count($out['other']) < self::MAX_PEERS)
			{
				$row['Why'] = $r['SystemID'] !== $loop['SystemID'] ? 'pc' : ($r['TestsHash'] !== $loop['TestsHash'] ? 'tests' : 'kind');
				$out['other'][] = $row;
			}
		}
		return $out;
	}
	// An administrator's mark on a loop that a schedule started (side 'without', 'with' or '' for none; the label as typed). Only a scheduled loop of this account can be marked:
	// a loop started at the PC says its own side and label there. The audit row is written first, in the same transaction. null on success, else why nothing was changed.
	public static function mark($account_id, $loop_no, $side, $label, $actor, $actor_detail)
	{
		if(!self::ready() || ($side !== 'without' && $side !== 'with' && $side !== ''))
		{
			return 'Pick Without, With or none; nothing was changed.';
		}
		$clean = null;
		if(is_string($label) && trim($label) !== '')
		{
			if(($clean = self::clean_label($label)) === null)
			{
				return 'That label is not allowed (at most ' . self::MAX_LABEL . ' characters, no control characters); nothing was changed.';
			}
		}
		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was changed.';
		}
		$r = self::rows('SELECT LoopNo, Side, Label, ScheduleID FROM phoromatic_loops WHERE AccountID = :a AND LoopNo = :n', array(':a' => $account_id, ':n' => (int)$loop_no));
		if(empty($r) || $r[0]['ScheduleID'] === null)
		{
			@$db->exec('ROLLBACK');
			return 'Only a loop that a schedule started can be marked here.';
		}
		if(!phoromatic_admin_audit::record($account_id, 'user', $actor, 'loop_marked', array('actor_detail' => $actor_detail, 'subject_type' => 'loop', 'subject_id' => (string)(int)$loop_no,
			'detail' => array('loop' => (int)$loop_no, 'side_before' => $r[0]['Side'], 'side_after' => $side === '' ? null : $side, 'label_changed' => $r[0]['Label'] !== $clean))))
		{
			$why = phoromatic_admin_audit::last_error();
			@$db->exec('ROLLBACK');
			return 'Nothing was changed: the audit record could not be written (' . $why . ').';
		}
		if(!self::run('UPDATE phoromatic_loops SET Side = :s, Label = :l WHERE AccountID = :a AND LoopNo = :n', array(':s' => $side === '' ? null : $side, ':l' => $clean, ':a' => $account_id, ':n' => (int)$loop_no)) || @$db->exec('COMMIT') === false)
		{
			@$db->exec('ROLLBACK');
			return 'Nothing was changed because of a database error.';
		}
		return null;
	}
	// Whether the loop's engine acts on a cancel from the server; an engine that did not say which it is gets the benefit of the doubt
	public static function hears_cancel($loop)
	{
		return phoromatic_catalog_sched::compare((string)$loop['Engine'], self::CANCEL_ENGINE) !== -1;
	}
	// Cancel loop (B10 R13): one way, set once. The audit row is written first, in the same transaction; the PC hears it in the reply to its next report.
	// null when the loop is now (or already was) canceled, else why nothing was changed.
	public static function cancel($account_id, $loop_no, $actor, $actor_detail)
	{
		if(!self::ready())
		{
			return 'This server has not been upgraded for Baseline mode yet; nothing was changed.';
		}
		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was changed.';
		}
		$r = self::rows('SELECT State, CancelOn, Engine FROM phoromatic_loops WHERE AccountID = :a AND LoopNo = :n', array(':a' => $account_id, ':n' => (int)$loop_no));
		if(empty($r) || $r[0]['State'] === 'ended' || $r[0]['CancelOn'] !== null)
		{
			@$db->exec('ROLLBACK');
			return empty($r) ? 'No such loop.' : ($r[0]['CancelOn'] !== null ? null : 'This loop has already ended.');
		}
		if(!self::hears_cancel($r[0]))
		{
			@$db->exec('ROLLBACK');
			return 'Cancel this loop at the PC: its Benchy engine can\'t be canceled from the server. Nothing was changed.';
		}
		if(!phoromatic_admin_audit::record($account_id, 'user', $actor, 'loop_cancelled', array('actor_detail' => $actor_detail, 'subject_type' => 'loop', 'subject_id' => (string)(int)$loop_no, 'detail' => array('loop' => (int)$loop_no))))
		{
			$why = phoromatic_admin_audit::last_error();
			@$db->exec('ROLLBACK');
			return 'Nothing was changed: the audit record could not be written (' . $why . ').';
		}
		if(!self::run('UPDATE phoromatic_loops SET CancelOn = :now, CancelBy = :by WHERE AccountID = :a AND LoopNo = :n AND CancelOn IS NULL', array(':now' => time(), ':by' => $actor, ':a' => $account_id, ':n' => (int)$loop_no)) || @$db->exec('COMMIT') === false)
		{
			@$db->exec('ROLLBACK');
			return 'Nothing was changed because of a database error.';
		}
		return null;
	}
	// ref => the test's title, from the catalogue this system reported (a ref with no title is left out: the caller shows the ref)
	public static function test_titles($account_id, $system_id)
	{
		$out = array();
		foreach(self::rows('SELECT Ref, TestJSON FROM phoromatic_system_catalogue WHERE AccountID = :a AND SystemID = :y', array(':a' => $account_id, ':y' => $system_id)) as $r)
		{
			$t = json_decode((string)$r['TestJSON'], true);
			if(is_array($t) && isset($t['title']) && is_string($t['title']) && $t['title'] !== '')
			{
				$out[$r['Ref']] = $t['title'];
			}
		}
		return $out;
	}
}

?>
