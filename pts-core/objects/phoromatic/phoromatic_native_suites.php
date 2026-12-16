<?php

/*
	Benchy
	Native suites (Benchy 0.10.0, catalog suites CS0-CS3): a suite of native tests (catalog tests, built-in and repository tests), kept in two account tables, and the one
	seam a schedule reads its native rows through (expanded_rows). Design: ideas/testing/benchy-catalog-suites.md.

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

// A suite belongs to one account: every read and write below is bound to AccountID, including the resolution of `native:<SuiteID>` at issue, so a SuiteID from
// another account resolves to nothing. A suite holds either catalog/native tests or (a different kind, in a different place) Phoronix profiles, never both.
// The server works the offer out again on every save; the page's own checks are for the person using it.

class phoromatic_native_suites
{
	const SCHEMA_STEP = 65;   // every "is the schema new enough" check uses this, so renumbering the step is one line
	const MAX_MEMBERS = 50;
	const PLATFORMS = array('linux', 'windows', 'macos');
	const NAMES = array('linux' => 'Linux', 'windows' => 'Windows', 'macos' => 'macOS');

	public static function schema_sql()
	{
		return array(
			'CREATE TABLE IF NOT EXISTS phoromatic_native_suites (AccountID TEXT NOT NULL, SuiteID INTEGER NOT NULL, Title TEXT NOT NULL, Description TEXT, Revision INTEGER NOT NULL DEFAULT 1, CreatedOn TEXT NOT NULL, CreatedBy TEXT NOT NULL, ChangedOn TEXT, ChangedBy TEXT, ' .
				'ConfirmedRevision INTEGER, ConfirmedOn TEXT, ConfirmedBy TEXT, ConfirmAuditID INTEGER, ConfirmedJSON TEXT, PRIMARY KEY (AccountID, SuiteID))',
			'CREATE UNIQUE INDEX IF NOT EXISTS phoromatic_native_suites_title ON phoromatic_native_suites (AccountID, Title COLLATE NOCASE)',
			'CREATE TABLE IF NOT EXISTS phoromatic_native_suite_members (AccountID TEXT NOT NULL, SuiteID INTEGER NOT NULL, Position INTEGER NOT NULL, Ref TEXT NOT NULL, Version TEXT, OptionsJSON TEXT NOT NULL DEFAULT \'{}\', UNIQUE (AccountID, SuiteID, Ref, OptionsJSON))');
	}
	public static function ready()
	{
		return phoromatic_server::$db != null && phoromatic_server::read_database_version() >= self::SCHEMA_STEP;
	}

	// The Baseline mode settings of a suite row (from get() or all()): array(v, iterations, restart, settle_min, cooldown_min), or null when Baseline mode is off for it (or the stored value is not in range)
	public static function loop_of($suite)
	{
		return is_array($suite) && isset($suite['LoopJSON']) ? phoromatic_loops::settings_of($suite['LoopJSON']) : null;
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
	protected static function clean($text, $max = 200)
	{
		return phoromatic_catalog_sched::clean($text, $max);
	}
	// The platform name the catalog uses (linux, windows, macos) for the OS name a system reported at its last hello, or null when it isn't known. The engine runs on three platforms only.
	public static function os_platform($os_name)
	{
		$os = strtolower(trim((string)$os_name));
		if($os === '')
		{
			return null;
		}
		if(strpos($os, 'windows') !== false)
		{
			return 'windows';
		}
		if(strpos($os, 'mac') !== false || strpos($os, 'darwin') !== false || strpos($os, 'os x') !== false)
		{
			return 'macos';
		}
		return 'linux';
	}
	// The platform of a systems row, from its last hello (SystemProperties.benchy_system_info.os.name), or null
	public static function system_platform($sys)
	{
		$props = is_array($sys) && isset($sys['SystemProperties']) ? json_decode((string)$sys['SystemProperties'], true) : null;
		return is_array($props) && isset($props['benchy_system_info']['os']['name']) && is_string($props['benchy_system_info']['os']['name']) ? self::os_platform($props['benchy_system_info']['os']['name']) : null;
	}
	public static function platform_text($platforms)
	{
		$names = array();
		foreach($platforms as $p)
		{
			$names[] = isset(self::NAMES[$p]) ? self::NAMES[$p] : self::clean($p, 20);
		}
		return implode(', ', $names);
	}
	public static function lower_platforms($json)
	{
		return self::lower_list($json);
	}
	protected static function lower_list($json)
	{
		$list = is_array($json) ? $json : json_decode((string)$json, true);
		$out = array();
		foreach(is_array($list) ? $list : array() as $p)
		{
			if(is_string($p) && $p !== '')
			{
				$out[] = strtolower($p);
			}
		}
		return array_values(array_unique($out));
	}
	// A sentence for a test the builder can't take (section 8), or null. $install is the product a machine-wide install is for.
	public static function block_text()
	{
		return 'An account administrator has to add this, because it needs administrator rights.';
	}

	// ---- the offer ----

	// What a suite of this account may be built from: array(catalog (ref => array(ref, title, tier, label, description, versions (version => array(platforms, options, install, elevated, min_engine)), order (newest first), block)),
	// reported (ref => array(ref, title, description, options, systems (names), platforms (list; every platform when none of the reporters has a known OS), block)), has_catalog)
	public static function offer($account_id)
	{
		$out = array('catalog' => array(), 'reported' => array(), 'has_catalog' => false);
		$held = array();
		if(phoromatic_catalog::ready())
		{
			// a test this server holds only in catalogs the account isn't granted is not offered, even when one of its systems reports it (the held rule, 11.1)
			foreach(phoromatic_catalog::ungranted_ids($account_id) as $id)
			{
				$held[$id] = true;
			}
			$tiers = phoromatic_catalog::tiers_for_account($account_id);
			$out['has_catalog'] = !empty($tiers);
			foreach($tiers as $tier)
			{
				foreach(phoromatic_catalog::entries($tier, 'test') as $e)
				{
					$id = $e['ID'];
					$held[$id] = true;
					if(!phoromatic_catalog_sched::valid_version($e['Version']) || phoromatic_catalog_sched::withdrawn($account_id, $id, $e['Version'], $tiers) !== null)
					{
						continue;
					}
					$json = json_decode((string)$e['EntryJSON'], true);
					$m = is_array($json) && isset($json['manifest']) && is_array($json['manifest']) ? $json['manifest'] : array();
					$install = $e['MachineInstall'] !== null && $e['MachineInstall'] !== '' ? self::clean($e['MachineInstall'], 80) : null;
					if(!isset($out['catalog'][$id]))
					{
						$out['catalog'][$id] = array('ref' => $id, 'title' => self::clean($e['Title'], 120), 'tier' => $e['Tier'], 'free' => $e['LicenseClass'] === 'free', 'license' => '', 'description' => '', 'versions' => array(), 'order' => array(), 'block' => null);
					}
					$out['catalog'][$id]['versions'][$e['Version']] = array('platforms' => self::lower_list($e['Platforms']), 'options' => isset($m['options']) && is_array($m['options']) ? $m['options'] : array(),
						'install' => $install, 'elevated' => (int)$e['ElevatedRun'] == 1, 'free' => $e['LicenseClass'] === 'free', 'license' => isset($json['software_license']) && is_string($json['software_license']) ? self::clean($json['software_license'], 200) : '', 'min_engine' => self::clean($e['MinEngine'], 40), 'description' => isset($m['description']) && is_string($m['description']) ? self::clean($m['description'], 400) : '') +
						phoromatic_native_taxonomy::facts(isset($m['category']) ? $m['category'] : null, isset($m['tags']) ? $m['tags'] : null, isset($m['estimated_run_s']) ? $m['estimated_run_s'] : null);
				}
			}
			foreach($out['catalog'] as $id => &$c)
			{
				$order = array_keys($c['versions']);
				usort($order, function($a, $b) { return phoromatic_catalog_sched::compare($b, $a); });
				$c['order'] = $order;
				$newest = $c['versions'][$order[0]];
				$c['description'] = $newest['description'];
				$c['free'] = $newest['free'];
				$c['license'] = $newest['license'];
				$c['cat'] = $newest['cat'];
				$c['tags'] = $newest['tags'];
				$c['len'] = $newest['len'];
				// Add is offered to an account administrator (level 1) only; a level-2 user sees the test and why it can't go in. The save checks again.
				// 'admin' is what labels the test and feeds the "Needs administrator" filter, whether the catalog or a system's report says so
				$c['admin'] = phoromatic_catalog_sched::is_admin_ref($account_id, $id);
				$c['block'] = $c['admin'] && !phoromatic_catalog_sched::level_one() ? self::block_text() : null;
			}
			unset($c);
			uasort($out['catalog'], function($a, $b) { return strcasecmp($a['title'], $b['title']); });
			// a catalog test whose every version is withdrawn is not offered, and is not "reported by your systems" either
			foreach(array_keys($out['catalog']) as $id)
			{
				if(empty($out['catalog'][$id]['versions']))
				{
					unset($out['catalog'][$id]);
				}
			}
		}
		// the tests the account's systems report that no served tier holds, with the OS of each reporter
		$systems = array();
		foreach(self::rows('SELECT SystemID, Title, SystemProperties FROM phoromatic_systems WHERE AccountID = :a AND DeletedOn IS NULL', array(':a' => $account_id)) as $s)
		{
			$systems[$s['SystemID']] = $s;
		}
		foreach(phoromatic_native_admin::catalogue($account_id) as $ref => $t)
		{
			if(isset($held[$ref]))
			{
				continue;
			}
			$platforms = array();
			$unknown = false;
			foreach(array_keys($t['systems']) as $sid)
			{
				$p = isset($systems[$sid]) ? self::system_platform($systems[$sid]) : null;
				if($p === null)
				{
					$unknown = true;
				}
				else
				{
					$platforms[$p] = true;
				}
			}
			// "If none of those systems has a known OS, the test counts as every platform"; an unknown one beside a known one adds nothing
			$platforms = empty($platforms) ? self::PLATFORMS : array_values(array_intersect(self::PLATFORMS, array_keys($platforms)));
			$admin = phoromatic_catalog_sched::is_admin_ref($account_id, $ref);
			$title = self::clean($t['title'], 120);
			$facts = phoromatic_native_taxonomy::facts($t['category'], $t['tags'], $t['estimated_run_s']);
			$out['reported'][$ref] = array('ref' => $ref, 'title' => $title, 'description' => isset($t['description']) ? self::clean($t['description'], 400) : '', 'options' => $t['options'],
				'systems' => array_map(function($x) { return self::clean($x, 60); }, array_values($t['systems'])), 'platforms' => $platforms,
				'cat' => $facts['cat'], 'tags' => $facts['tags'], 'len' => $facts['len'], 'admin' => $admin,
				'block' => $admin && !phoromatic_catalog_sched::level_one() ? self::block_text() : null);
		}
		uasort($out['reported'], function($a, $b) { return strcasecmp($a['title'], $b['title']); });
		return $out;
	}
	// The platforms of a member of a suite (section 4): array of platform names. $version null is "not pinned". null when the ref is in neither list.
	public static function member_platforms($offer, $ref, $version)
	{
		if(isset($offer['catalog'][$ref]))
		{
			$c = $offer['catalog'][$ref];
			$v = $version !== null ? $version : $c['order'][0];
			return isset($c['versions'][$v]) ? $c['versions'][$v]['platforms'] : null;
		}
		return isset($offer['reported'][$ref]) ? $offer['reported'][$ref]['platforms'] : null;
	}
	// The options a member can have, from the manifest at its version (a catalog test) or the report
	public static function member_options($offer, $ref, $version)
	{
		if(isset($offer['catalog'][$ref]))
		{
			$c = $offer['catalog'][$ref];
			$v = $version !== null ? $version : $c['order'][0];
			return isset($c['versions'][$v]) ? $c['versions'][$v]['options'] : null;
		}
		return isset($offer['reported'][$ref]) ? $offer['reported'][$ref]['options'] : null;
	}
	public static function title_of($offer, $ref)
	{
		return isset($offer['catalog'][$ref]) ? $offer['catalog'][$ref]['title'] : (isset($offer['reported'][$ref]) ? $offer['reported'][$ref]['title'] : self::clean($ref, 80));
	}
	// The suite's platforms: the intersection over its members' platforms (a list of member arrays with ref and version)
	public static function suite_platforms($offer, $members)
	{
		$set = null;
		foreach($members as $m)
		{
			$p = self::member_platforms($offer, $m['ref'], $m['version']);
			if($p === null)
			{
				continue;
			}
			$set = $set === null ? $p : array_values(array_intersect($set, $p));
		}
		return $set === null ? self::PLATFORMS : $set;
	}

	// ---- reading suites ----

	public static function get($account_id, $suite_id)
	{
		if(!self::ready() || !is_int($suite_id) && !ctype_digit((string)$suite_id))
		{
			return null;
		}
		$r = self::rows('SELECT * FROM phoromatic_native_suites WHERE AccountID = :a AND SuiteID = :s', array(':a' => $account_id, ':s' => (int)$suite_id));
		if(empty($r))
		{
			return null;
		}
		$r[0]['members'] = self::members($account_id, (int)$suite_id);
		return $r[0];
	}
	public static function members($account_id, $suite_id)
	{
		return self::rows('SELECT Position, Ref, Version, OptionsJSON FROM phoromatic_native_suite_members WHERE AccountID = :a AND SuiteID = :s ORDER BY Position', array(':a' => $account_id, ':s' => (int)$suite_id));
	}
	public static function all($account_id)
	{
		if(!self::ready())
		{
			return array();
		}
		return self::rows('SELECT s.*, (SELECT COUNT(*) FROM phoromatic_native_suite_members m WHERE m.AccountID = s.AccountID AND m.SuiteID = s.SuiteID) AS MemberCount FROM phoromatic_native_suites s WHERE s.AccountID = :a ORDER BY s.Title COLLATE NOCASE', array(':a' => $account_id));
	}
	// What GET /api/v2/suites sends for the account: its suites by id, at most MAX_DESK of them, with the fields a desk needs (`loop` is the Baseline mode settings, or null for a suite that has none) and no names, dates or audit ids. Each member carries `confirmed`: true only when
	// the suite's confirmation is for its current revision and the confirmed snapshot holds an administrator entry with the member's own check_key() (ref, version, options). It is worked out from the stored
	// suite, member and snapshot rows alone, never from the catalog, the offer or the systems' reports. The suites and members are read in one transaction, so a revision comes with its own members.
	const MAX_DESK = 200;
	public static function for_desk($account_id)
	{
		$out = array();
		if(!self::ready())
		{
			return $out;
		}
		$db = phoromatic_server::$db;
		$open = @$db->exec('BEGIN') !== false;
		try
		{
			foreach(self::rows('SELECT * FROM phoromatic_native_suites WHERE AccountID = :a ORDER BY SuiteID LIMIT ' . self::MAX_DESK, array(':a' => $account_id)) as $s)
			{
				$held = array();
				$snap = $s['ConfirmedRevision'] !== null && (int)$s['ConfirmedRevision'] === (int)$s['Revision'] ? json_decode((string)$s['ConfirmedJSON'], true) : null;
				foreach(is_array($snap) ? $snap : array() as $m)
				{
					if(is_array($m) && isset($m['ref']) && !empty($m['admin']))
					{
						$held[self::check_key($m['ref'], isset($m['version']) ? $m['version'] : null, isset($m['options']) ? $m['options'] : array())] = true;
					}
				}
				$members = array();
				foreach(self::members($account_id, (int)$s['SuiteID']) as $m)
				{
					$options = array();
					$decoded = json_decode((string)$m['OptionsJSON'], true);
					foreach(is_array($decoded) ? $decoded : array() as $k => $v)
					{
						if(is_scalar($v))
						{
							$options[(string)$k] = (string)$v;
						}
					}
					$version = $m['Version'] === null || $m['Version'] === '' ? null : $m['Version'];
					$members[] = array('ref' => $m['Ref'], 'version' => $version, 'options' => (object)$options, 'confirmed' => isset($held[self::check_key($m['Ref'], $m['Version'], $m['OptionsJSON'])]));
				}
				$out[] = array('id' => (int)$s['SuiteID'], 'revision' => (int)$s['Revision'], 'title' => (string)$s['Title'], 'description' => (string)$s['Description'], 'members' => $members, 'loop' => self::loop_of($s));
			}
		}
		finally
		{
			if($open)
			{
				@$db->exec('COMMIT');
			}
		}
		return $out;
	}
	// The id a new suite gets: one more than the highest the account has ever used. A deleted suite's row is gone, but the audit row written when it was created is not (the table refuses deletes),
	// so the id of the newest suite is never given out again; a desk that kept native:<id> can't meet a different suite under it.
	protected static function next_id($account_id)
	{
		$n = self::rows('SELECT MAX(COALESCE((SELECT MAX(SuiteID) FROM phoromatic_native_suites WHERE AccountID = :a), 0), COALESCE((SELECT MAX(CAST(SubjectID AS INTEGER)) FROM phoromatic_admin_audit WHERE AccountID = :a AND SubjectType = \'native_suite\'), 0)) + 1 AS n', array(':a' => $account_id));
		return (int)$n[0]['n'];
	}
	// The titles of the account's schedules that hold the suite: array(ScheduleID => Title)
	public static function used_by($account_id, $suite_id)
	{
		$out = array();
		if(!self::ready())
		{
			return $out;
		}
		foreach(self::rows('SELECT s.* FROM phoromatic_schedules s WHERE s.AccountID = :a AND EXISTS (SELECT 1 FROM phoromatic_schedules_native_tests n WHERE n.AccountID = s.AccountID AND n.ScheduleID = s.ScheduleID AND n.Kind = \'suite\' AND n.Ref = :r) ORDER BY s.Title',
			array(':a' => $account_id, ':r' => 'native:' . (int)$suite_id)) as $r)
		{
			$out[(int)$r['ScheduleID']] = phoromatic_tickets::is_backing($r) ? 'ticket "' . $r['Title'] . '"' : $r['Title'];
		}
		return $out;
	}
	// The rows a job for the schedule would carry (section 5): the loose rows in Position order, each suite row replaced by its members in order. Every row: Ref, Version, OptionsJSON,
	// Suite (null, or array(id, title, revision)). A row with the same Ref, Version and OptionsJSON as an earlier one is dropped (the job carries it once). $override is array(suite id =>
	// member rows) to expand a suite as it would be after an edit that isn't saved yet.
	public static function expanded_rows($account_id, $schedule_id, $override = array())
	{
		$have_kind = self::ready();
		$out = array();
		$seen = array();
		foreach(self::rows('SELECT Ref, Version, OptionsJSON' . ($have_kind ? ', Kind' : '') . ' FROM phoromatic_schedules_native_tests WHERE AccountID = :a AND ScheduleID = :s ORDER BY Position, Ref', array(':a' => $account_id, ':s' => (int)$schedule_id)) as $r)
		{
			$suite = null;
			$list = array($r);
			if($have_kind && isset($r['Kind']) && $r['Kind'] === 'suite')
			{
				$list = array();
				if(preg_match('/^native:([0-9]{1,9})\z/', $r['Ref'], $m) === 1 && ($s = self::get($account_id, (int)$m[1])) !== null)
				{
					$suite = array('id' => (int)$s['SuiteID'], 'title' => $s['Title'], 'revision' => (int)$s['Revision']);
					$list = isset($override[(int)$s['SuiteID']]) ? $override[(int)$s['SuiteID']] : $s['members'];
				}
			}
			foreach($list as $row)
			{
				$key = $row['Ref'] . "\0" . ($row['Version'] === null ? '' : $row['Version']) . "\0" . $row['OptionsJSON'];
				if(isset($seen[$key]))
				{
					continue;
				}
				$seen[$key] = true;
				$out[] = array('Ref' => $row['Ref'], 'Version' => $row['Version'], 'OptionsJSON' => $row['OptionsJSON'], 'Suite' => $suite);
			}
		}
		return $out;
	}
	// Whether two expanded rows are the same test with the same options at different versions (not allowed in one schedule): the first such pair as array(row, row), or null
	public static function version_conflict($rows)
	{
		$by = array();
		foreach($rows as $r)
		{
			$k = $r['Ref'] . "\0" . $r['OptionsJSON'];
			if(isset($by[$k]) && $by[$k]['Version'] !== $r['Version'])
			{
				return array($by[$k], $r);
			}
			if(!isset($by[$k]))
			{
				$by[$k] = $r;
			}
		}
		return null;
	}
	public static function conflict_text($offer, $pair)
	{
		list($a, $b) = $pair;
		$options = json_decode($a['OptionsJSON'], true);
		$with = empty($options) ? '' : ' with ' . self::options_text($offer, $a['Ref'], $a['Version'], $a['OptionsJSON']);
		return self::title_of($offer, $a['Ref']) . $with . ' is already in this schedule at ' . ($a['Version'] !== null ? $a['Version'] : 'not pinned') . ($a['Suite'] !== null ? ' (suite ' . self::clean($a['Suite']['title'], 60) . ')' : '') . ', and this would add ' .
			($b['Version'] !== null ? $b['Version'] : 'not pinned') . '. Use one version.';
	}
	// "level 3" for the options of a member, in the manifest's labels where they are known
	public static function options_text($offer, $ref, $version, $json)
	{
		$options = json_decode($json, true);
		$list = array();
		$declared = self::member_options($offer, $ref, $version);
		foreach(is_array($options) ? $options : array() as $k => $v)
		{
			$label = $k;
			$shown = $v;
			foreach(is_array($declared) ? $declared : array() as $o)
			{
				if(is_array($o) && isset($o['key']) && $o['key'] === $k)
				{
					$label = isset($o['label']) && is_string($o['label']) ? $o['label'] : $k;
					foreach(isset($o['choices']) && is_array($o['choices']) ? $o['choices'] : array() as $c)
					{
						if(isset($c['key']) && (string)$c['key'] === (string)$v && isset($c['label']) && is_string($c['label']))
						{
							$shown = $c['label'];
						}
					}
				}
			}
			$list[] = self::clean($label, 60) . ' ' . self::clean($shown, 60);
		}
		return implode(', ', $list);
	}

	// ---- checking and saving ----

	// The members a form posted, as array(ref, version or null, options (posted key => value)): m[i][ref], m[i][version] ('' is not pinned), m[i][opt][key]. Strings only; the rest is the server's check.
	public static function posted_members($posted)
	{
		$out = array();
		if(!is_array($posted))
		{
			return $out;
		}
		foreach($posted as $m)
		{
			if(!is_array($m) || !isset($m['ref']) || !is_string($m['ref']))
			{
				continue;
			}
			$opts = array();
			foreach(isset($m['opt']) && is_array($m['opt']) ? $m['opt'] : array() as $k => $v)
			{
				if(is_string($v) || is_int($v))
				{
					$opts[(string)$k] = (string)$v;
				}
			}
			$out[] = array('ref' => $m['ref'], 'version' => isset($m['version']) && is_string($m['version']) && $m['version'] !== '' ? $m['version'] : null, 'options' => $opts);
		}
		return $out;
	}
	// Checks a draft the way section 4 says, against an offer worked out now. array(error or null, rows (Ref, Version, OptionsJSON, Position), platforms)
	public static function check($account_id, $suite_id, $title, $members, $offer = null)
	{
		$offer = $offer === null ? self::offer($account_id) : $offer;
		$rows = array();
		if(count($members) < 1)
		{
			return array('Add at least one test.', array(), array());
		}
		if(count($members) > self::MAX_MEMBERS)
		{
			return array('A suite holds at most ' . self::MAX_MEMBERS . ' tests.', array(), array());
		}
		$title = trim((string)$title);
		// K4: invisible formatting characters (right-to-left overrides, zero-width) are dropped; control characters are still refused below
		$stripped = preg_match('/[\x00-\x1f\x7f]/', $title) ? $title : phoromatic_catalog_sched::strip_unsafe($title);
		$title = $stripped;
		if($title === '' || strlen($title) > 100 || preg_match('/[\x00-\x1f\x7f]/', $title))
		{
			return array($title === '' ? 'Give the suite a title.' : 'The title is too long (100 characters at most) or has control characters.', array(), array());
		}
		foreach(self::rows('SELECT SuiteID FROM phoromatic_native_suites WHERE AccountID = :a AND Title = :t COLLATE NOCASE', array(':a' => $account_id, ':t' => $title)) as $same)
		{
			if($suite_id === null || (int)$same['SuiteID'] !== (int)$suite_id)
			{
				return array('A suite with that title exists.', array(), array());
			}
		}
		$seen = array();
		$pinned = array();
		foreach($members as $i => $m)
		{
			$ref = $m['ref'];
			$label = self::clean($ref, 80);
			// 1. a native ref of the offer: a pts/ or local/ ref (or anything else) never gets in
			if(strpos($ref, 'pts/') === 0 || strpos($ref, 'local/') === 0)
			{
				return array($label . ' is a Phoronix profile. A native suite takes native tests only; Phoronix profiles go in a Phoronix suite.', array(), array());
			}
			if(!isset($offer['catalog'][$ref]) && !isset($offer['reported'][$ref]))
			{
				return array($label . ' is not a test this server\'s catalog or your systems offer.', array(), array());
			}
			// 2. (an administrator test is the save's to gate: level 1 and the final check, see admin_gate())
			// 3. the pinned version is in the offer, and the options are valid for it
			$version = $m['version'];
			if(isset($offer['catalog'][$ref]))
			{
				if($version !== null && !isset($offer['catalog'][$ref]['versions'][$version]))
				{
					return array(self::title_of($offer, $ref) . ' ' . self::clean($version, 40) . ' is not offered by this server\'s catalog (withdrawn, or no longer listed). Pick another version.', array(), array());
				}
			}
			else if($version !== null)
			{
				return array(self::title_of($offer, $ref) . ' is reported by your systems, not held by the catalog, so it can\'t be pinned to a version.', array(), array());
			}
			$declared = self::member_options($offer, $ref, $version);
			$options = phoromatic_native_admin::checked_options(array('options' => $declared), $m['options']);
			if(is_string($options))
			{
				return array(self::title_of($offer, $ref) . ': ' . $options, array(), array());
			}
			foreach(array_keys($m['options']) as $k)
			{
				$known = false;
				foreach($declared as $o)
				{
					$known = $known || (is_array($o) && isset($o['key']) && $o['key'] === (string)$k);
				}
				if(!$known)
				{
					return array(self::title_of($offer, $ref) . ' has no option called ' . self::clean($k, 60) . ' at ' . ($version !== null ? $version : 'its newest version') . '.', array(), array());
				}
			}
			$json = json_encode((object)$options, JSON_UNESCAPED_SLASHES);
			// 5. no two members with the same ref and options, whatever their versions
			$key = $ref . "\0" . $json;
			if(isset($seen[$key]))
			{
				return array(self::title_of($offer, $ref) . ' is in this suite twice with the same options (tests ' . $seen[$key] . ' and ' . ($i + 1) . '). A suite holds one version of each test setting, so change an option or remove one.', array(), array());
			}
			$seen[$key] = $i + 1;
			$rows[] = array('Position' => $i, 'Ref' => $ref, 'Version' => $version, 'OptionsJSON' => $json);
			$pinned[] = array('ref' => $ref, 'version' => $version);
		}
		// 4. one platform for the whole suite
		$platforms = self::suite_platforms($offer, $pinned);
		if(empty($platforms))
		{
			$names = array();
			foreach($pinned as $m)
			{
				$names[self::title_of($offer, $m['ref'])] = true;
			}
			return array('These tests have no platform in common (' . implode(', ', array_slice(array_keys($names), 0, 3)) . (count($names) > 3 ? ' and others' : '') . '), so the suite would run nowhere. A suite runs on one machine at a time; build a separate suite for each platform.', array(), array());
		}
		return array(null, $rows, $platforms);
	}
	protected static function member_text($offer, $r)
	{
		return $r['Ref'] . ($r['Version'] !== null ? '@' . $r['Version'] : '') . ' ' . $r['OptionsJSON'];
	}
	// The save of a native suite: null and the suite id on success, else why nothing was changed. $suite_id null makes a new suite. $actor is array(name, detail).
	// $confirm is the revision of the suite the person confirmed on the final check (0 for a new suite), or null. A suite with a test that needs administrator rights is saved only at level 1, and
	// with $confirm when an administrator test was added or moved to another version or the suite isn't confirmed at its current revision (6.6, section 4), whoever calls (the page, Update,
	// Update all), so no path around the check. $needs is set when only the confirmation was missing (or out of date), so the caller can show the final check.
	public static function save($account_id, $suite_id, $title, $description, $members, $actor, &$new_id = null, $confirm = null, &$needs = null, $loop = false)
	{
		$needs = false;
		if(!self::ready())
		{
			return 'This server has not been upgraded for native suites yet (start it once on this version); nothing was saved.';
		}
		// $loop is the Baseline mode settings (phoromatic_loops::settings_from_form gives them), null for Baseline mode off, or false (the default) for "not given: leave what the suite has"
		// (Update and Update all never touch them)
		$set_loop = $loop !== false;
		if($set_loop && $loop !== null)
		{
			list($why, $loop) = phoromatic_loops::settings_check($loop);
			if($why !== null)
			{
				return $why . ' Nothing was saved.';
			}
		}
		if($set_loop && !phoromatic_loops::ready())
		{
			if($loop !== null)
			{
				return 'This server has not been upgraded for Baseline mode yet (start it once on this version); nothing was saved.';
			}
			$set_loop = false;
		}
		$offer = self::offer($account_id);
		list($why, $rows, $platforms) = self::check($account_id, $suite_id, $title, $members, $offer);
		if($why !== null)
		{
			return $why;
		}
		if($set_loop && $loop !== null && $loop['restart'] && !in_array('windows', $platforms, true))
		{
			return 'Restarting before each iteration works only on Windows, and this suite has no test that runs on Windows. Turn off the restarts, or add tests that run on Windows. Nothing was saved.';
		}
		$title = phoromatic_catalog_sched::strip_unsafe($title);
		$description = self::clean((string)$description, 500);
		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was saved.';
		}
		$now = phoromatic_server::current_time();
		$before = null;
		if($suite_id !== null)
		{
			$before = self::get($account_id, (int)$suite_id);
			if($before === null)
			{
				@$db->exec('ROLLBACK');
				return 'No such suite; nothing was saved.';
			}
		}
		// An unchanged resave changes nothing, so it is told so before the administrator gate asks anything of the person, unless the suite still needs its final check: then it goes to the gate
		$loop_before = self::loop_of($before);
		$loop_after = $set_loop ? $loop : $loop_before;
		$unchanged = $before !== null && self::unchanged($before, $title, $description, $rows) && (!$set_loop || json_encode($loop_before) === json_encode($loop_after));
		if($unchanged && !self::confirm_needed($account_id, $before, $rows))
		{
			@$db->exec('ROLLBACK');
			return 'Nothing changed; the suite was not saved again.';
		}
		// A suite that restarts the PC is switched on, and changed afterwards, by an account administrator only (L6)
		if((($loop_after !== null && $loop_after['restart']) || ($loop_before !== null && $loop_before['restart'])) && !phoromatic_catalog_sched::level_one())
		{
			@$db->exec('ROLLBACK');
			return 'An account administrator has to save this suite, because it restarts the PC between runs. Nothing was saved.';
		}
		$state = 'none';
		if(($why = self::admin_gate($account_id, $rows, $before, $confirm, $state)) !== null)
		{
			@$db->exec('ROLLBACK');
			$needs = $state === 'needs';
			return $why;
		}
		if($unchanged)
		{
			// confirmed on the final check with nothing else changed: the revision stays, the suite and its members are not rewritten, and only the confirmation (a fresh snapshot and its audit row) is stored
			$revision = (int)$before['Revision'];
			if(!self::store_confirmation($account_id, (int)$suite_id, $revision, $title, $actor, $now, $offer, $rows) || @$db->exec('COMMIT') === false)
			{
				@$db->exec('ROLLBACK');
				return 'The confirmation could not be saved; nothing was changed.';
			}
			$new_id = (int)$suite_id;
			return null;
		}
		if($suite_id === null)
		{
			$suite_id = self::next_id($account_id);
			$stmt = $db->prepare('INSERT INTO phoromatic_native_suites (AccountID, SuiteID, Title, Description, Revision, CreatedOn, CreatedBy) VALUES (:a, :s, :t, :d, 1, :now, :by)');
			$revision = 1;
		}
		else
		{
			// an edit that would give a schedule that holds the suite two versions of one test setting is refused, naming the schedule
			foreach(self::used_by($account_id, (int)$suite_id) as $sid => $stitle)
			{
				$override = array((int)$suite_id => $rows);
				if(($pair = self::version_conflict(self::expanded_rows($account_id, $sid, $override))) !== null)
				{
					@$db->exec('ROLLBACK');
					return 'Schedule "' . self::clean($stitle, 80) . '": ' . self::conflict_text($offer, $pair);
				}
			}
			$revision = (int)$before['Revision'] + 1;
			$stmt = $db->prepare('UPDATE phoromatic_native_suites SET Title = :t, Description = :d, Revision = :rev, ChangedOn = :now, ChangedBy = :by WHERE AccountID = :a AND SuiteID = :s');
			$stmt->bindValue(':rev', $revision);
			$del = $db->prepare('DELETE FROM phoromatic_native_suite_members WHERE AccountID = :a AND SuiteID = :s');
			$del->bindValue(':a', $account_id);
			$del->bindValue(':s', (int)$suite_id);
			if(@$del->execute() === false)
			{
				@$db->exec('ROLLBACK');
				return 'The suite could not be saved.';
			}
		}
		foreach(array(':a' => $account_id, ':s' => (int)$suite_id, ':t' => $title, ':d' => $description, ':now' => $now, ':by' => $actor[0]) as $k => $v)
		{
			$stmt->bindValue($k, $v);
		}
		$ok = @$stmt->execute() !== false;
		$ins = $db->prepare('INSERT INTO phoromatic_native_suite_members (AccountID, SuiteID, Position, Ref, Version, OptionsJSON) VALUES (:a, :s, :p, :r, :v, :o)');
		foreach($rows as $i => $r)
		{
			foreach(array(':a' => $account_id, ':s' => (int)$suite_id, ':p' => $i, ':r' => $r['Ref'], ':v' => $r['Version'], ':o' => $r['OptionsJSON']) as $k => $v)
			{
				$ins->bindValue($k, $v);
			}
			$ok = $ok && @$ins->execute() !== false;
		}
		if($ok && $set_loop)
		{
			$lj = $db->prepare('UPDATE phoromatic_native_suites SET LoopJSON = :j WHERE AccountID = :a AND SuiteID = :s');
			$lj->bindValue(':j', phoromatic_loops::settings_json($loop));
			$lj->bindValue(':a', $account_id);
			$lj->bindValue(':s', (int)$suite_id);
			$ok = @$lj->execute() !== false;
		}
		$after = array_map(function($r) use ($offer) { return self::member_text($offer, $r); }, $rows);
		$audit = $before === null ?
			array('native_suite_created', array('suite' => (int)$suite_id, 'title' => $title, 'revision' => 1, 'members' => $after)) :
			array('native_suite_changed', array('suite' => (int)$suite_id, 'title' => $title, 'revision_from' => (int)$before['Revision'], 'revision_to' => $revision,
				'members_before' => array_map(function($r) use ($offer) { return self::member_text($offer, $r); }, $before['members']), 'members_after' => $after));
		// every administrator schedule that holds the suite changes with it (K2): one audit row each, for an edit that adds, changes or removes an administrator member
		foreach($before === null ? array() : self::used_by($account_id, (int)$suite_id) as $sid => $stitle)
		{
			// the members are already replaced in this transaction, so the old ones are given back as the override
			$from = phoromatic_catalog_sched::admin_tests($account_id, $sid, array((int)$suite_id => $before['members']));
			$to = phoromatic_catalog_sched::admin_tests($account_id, $sid, array((int)$suite_id => $rows));
			// a suite that stops restarting is gone from both lists by now (the setting is already written), and is still audited
			$restarts = ($loop_before !== null && $loop_before['restart']) || ($loop_after !== null && $loop_after['restart']) ? array('native:' . (int)$suite_id) : array();
			$tests = array_values(array_unique(array_merge($from, $to, $restarts)));
			$ok = $ok && (empty($tests) || phoromatic_native_admin::admin_change_audit($account_id, $sid, 'tests', array_map(function($r) use ($offer) { return self::member_text($offer, $r); }, $before['members']), $after, $tests));
		}
		$ok = $ok && phoromatic_admin_audit::record($account_id, 'user', $actor[0], $audit[0], array('actor_detail' => $actor[1], 'subject_type' => 'native_suite', 'subject_id' => (string)(int)$suite_id, 'subject_label' => $title, 'detail' => $audit[1] + (self::$audit_via !== null ? array('via' => self::$audit_via) : array()) + ($loop_before !== $loop_after ? array('loop_before' => $loop_before, 'loop_after' => $loop_after) : array())));
		if($ok && $state === 'confirm')
		{
			$ok = self::store_confirmation($account_id, (int)$suite_id, $revision, $title, $actor, $now, $offer, $rows);
		}
		else if($ok && $state === 'carry')
		{
			// only ordinary members changed since the confirmation, so it still covers the suite: it moves to the new revision
			$up = $db->prepare('UPDATE phoromatic_native_suites SET ConfirmedRevision = :rev WHERE AccountID = :a AND SuiteID = :s');
			$up->bindValue(':rev', $revision);
			$up->bindValue(':a', $account_id);
			$up->bindValue(':s', (int)$suite_id);
			$ok = @$up->execute() !== false;
		}
		if(!$ok || @$db->exec('COMMIT') === false)
		{
			@$db->exec('ROLLBACK');
			return 'The suite could not be saved (a suite with that title may exist, or the audit record could not be written); nothing was changed.';
		}
		$new_id = (int)$suite_id;
		return null;
	}
	// The five confirmation columns and the audit row, for $revision of the suite, in the caller's transaction: what was shown on the final check is what is stored. true on success.
	protected static function store_confirmation($account_id, $suite_id, $revision, $title, $actor, $now, $offer, $rows)
	{
		$db = phoromatic_server::$db;
		$snapshot = self::snapshot($account_id, $offer, $rows);
		if(!phoromatic_admin_audit::record($account_id, 'user', $actor[0], 'native_suite_elevation_confirmed', array('actor_detail' => $actor[1], 'subject_type' => 'native_suite', 'subject_id' => (string)(int)$suite_id, 'subject_label' => $title,
			'detail' => array('suite' => (int)$suite_id, 'revision' => $revision, 'by' => $actor[0], 'members' => $snapshot))))
		{
			return false;
		}
		$audit_id = (int)$db->lastInsertRowID();
		$up = $db->prepare('UPDATE phoromatic_native_suites SET ConfirmedRevision = :rev, ConfirmedOn = :now, ConfirmedBy = :by, ConfirmAuditID = :aid, ConfirmedJSON = :j WHERE AccountID = :a AND SuiteID = :s');
		if($up === false || $audit_id <= 0)
		{
			return false;
		}
		foreach(array(':rev' => $revision, ':now' => $now, ':by' => $actor[0], ':aid' => $audit_id, ':j' => json_encode($snapshot, JSON_UNESCAPED_SLASHES), ':a' => $account_id, ':s' => (int)$suite_id) as $k => $v)
		{
			$up->bindValue($k, $v);
		}
		return @$up->execute() !== false;
	}
	// Whether a list of member rows (Ref, ...) holds a test that needs administrator rights: the refs of those tests
	public static function admin_refs($account_id, $rows)
	{
		$out = array();
		foreach($rows as $r)
		{
			if(!in_array($r['Ref'], $out, true) && phoromatic_catalog_sched::is_admin_ref($account_id, $r['Ref']))
			{
				$out[] = $r['Ref'];
			}
		}
		return $out;
	}
	// Whether $title, $description and the checked $rows are exactly what $before already stores
	protected static function unchanged($before, $title, $description, $rows)
	{
		$same = $before['Title'] === $title && (string)$before['Description'] === $description && count($before['members']) == count($rows);
		foreach($before['members'] as $i => $m)
		{
			$same = $same && isset($rows[$i]) && $m['Ref'] === $rows[$i]['Ref'] && $m['Version'] === $rows[$i]['Version'] && $m['OptionsJSON'] === $rows[$i]['OptionsJSON'];
		}
		return $same;
	}
	// The key of a member in the confirmed snapshot
	protected static function member_key($ref, $version)
	{
		return $ref . "\0" . ($version === null ? '' : $version);
	}
	// A member's identity for the final check: ref, version and options (decoded, key-sorted, so the stored JSON and the snapshot's array compare equal)
	protected static function check_key($ref, $version, $options)
	{
		$o = is_string($options) ? json_decode($options, true) : $options;
		$o = is_array($o) ? $o : array();
		ksort($o);
		return self::member_key($ref, $version) . "\0" . json_encode($o);
	}
	// Whether saving $rows (Ref, Version, OptionsJSON, ...) as the next state of $before (null for a new suite) needs the final check: the suite isn't confirmed at its current revision, or an administrator member
	// isn't held both by the suite as it is now ($before['members']) and by the administrator members of the confirmed snapshot (ref, version, options; one match per copy). It covers a new member, another
	// version, other options, one more copy, and a member that wasn't an administrator test when confirmed. A missing or unreadable snapshot needs it. false when no member needs administrator rights.
	public static function confirm_needed($account_id, $before, $rows)
	{
		$admin = array();
		foreach($rows as $r)
		{
			if(phoromatic_catalog_sched::is_admin_ref($account_id, $r['Ref']))
			{
				$admin[] = self::check_key($r['Ref'], $r['Version'], $r['OptionsJSON']);
			}
		}
		if(empty($admin))
		{
			return false;
		}
		if($before === null || $before['ConfirmedRevision'] === null || (int)$before['ConfirmedRevision'] !== (int)$before['Revision'])
		{
			return true;
		}
		$snap = json_decode((string)$before['ConfirmedJSON'], true);
		if(!is_array($snap))
		{
			return true;
		}
		$held = array();
		foreach($before['members'] as $m)
		{
			$k = self::check_key($m['Ref'], $m['Version'], $m['OptionsJSON']);
			$held[$k] = isset($held[$k]) ? $held[$k] + 1 : 1;
		}
		$confirmed = array();
		foreach($snap as $m)
		{
			if(is_array($m) && isset($m['ref']) && !empty($m['admin']))
			{
				$k = self::check_key($m['ref'], isset($m['version']) ? $m['version'] : null, isset($m['options']) ? $m['options'] : array());
				$confirmed[$k] = isset($confirmed[$k]) ? $confirmed[$k] + 1 : 1;
			}
		}
		foreach($admin as $k)
		{
			if(empty($held[$k]) || empty($confirmed[$k]))
			{
				return true;
			}
			$held[$k]--;
			$confirmed[$k]--;
		}
		return false;
	}
	// What an administrator test needs, as "elevated_run", "machine_install", "both" or null (an ordinary test): from the catalog entry of the pinned version, else from what the systems report, else (another version of the test, or a
	// report with no detail) "elevated_run"
	public static function admin_kind($account_id, $ref, $version)
	{
		$d = $version === null ? null : phoromatic_catalog_sched::admin_detail($account_id, $ref, $version);
		if($d === null)
		{
			if(!phoromatic_catalog_sched::is_admin_ref($account_id, $ref))
			{
				return null;
			}
			$d = array('elevated_run' => false, 'machine_install' => false);
			foreach(phoromatic_native_admin::rows_of('SELECT TestJSON FROM phoromatic_system_catalogue WHERE AccountID = :a AND Ref = :r LIMIT 50', array(':a' => $account_id, ':r' => $ref)) as $row)
			{
				$t = json_decode($row['TestJSON'], true);
				if(is_array($t) && isset($t['admin']) && is_array($t['admin']))
				{
					$d['elevated_run'] = $d['elevated_run'] || !empty($t['admin']['elevated_run']);
					$d['machine_install'] = $d['machine_install'] || !empty($t['admin']['machine_install']);
				}
			}
			if(!$d['elevated_run'] && !$d['machine_install'])
			{
				$d['elevated_run'] = true;
			}
		}
		return $d['elevated_run'] && $d['machine_install'] ? 'both' : ($d['machine_install'] ? 'machine_install' : 'elevated_run');
	}
	// The members as the final check shows them and the confirmation stores them: array of array(ref, version, options (the stored JSON), admin (admin_kind), signed (a member of the signed catalog), source ('catalog' or 'reported'))
	public static function snapshot($account_id, $offer, $rows)
	{
		$out = array();
		foreach($rows as $r)
		{
			$signed = isset($offer['catalog'][$r['Ref']]);
			$out[] = array('ref' => $r['Ref'], 'version' => $r['Version'], 'options' => json_decode($r['OptionsJSON'], true) ?: new stdClass(), 'admin' => self::admin_kind($account_id, $r['Ref'], $r['Version']), 'signed' => $signed, 'source' => $signed ? 'catalog' : 'reported');
		}
		return $out;
	}
	// What the final check page needs for a draft ($members as posted_members gives them): null when no final check is due (nothing to confirm, the draft is refused anyway, or the person isn't
	// a level-1 account administrator, whom save() refuses with its own text), else array(revision (what save() takes as $confirm), title, members (snapshot plus a title and the options as text), used (titles of schedules that hold it))
	public static function final_check($account_id, $suite_id, $title, $description, $members)
	{
		if(!self::ready() || !phoromatic_catalog_sched::level_one())
		{
			return null;
		}
		$offer = self::offer($account_id);
		list($why, $rows) = self::check($account_id, $suite_id, $title, $members, $offer);
		$before = $suite_id === null ? null : self::get($account_id, (int)$suite_id);
		if($why !== null || ($suite_id !== null && $before === null) || !self::confirm_needed($account_id, $before, $rows))
		{
			return null;
		}
		$list = self::snapshot($account_id, $offer, $rows);
		foreach($list as $i => $m)
		{
			$list[$i]['title'] = self::title_of($offer, $m['ref']);
			$list[$i]['options_text'] = self::options_text($offer, $m['ref'], $m['version'], $rows[$i]['OptionsJSON']);
		}
		return array('revision' => $before === null ? 0 : (int)$before['Revision'], 'title' => trim((string)$title), 'members' => $list, 'used' => $before === null ? array() : array_map(function($t) { return self::clean($t, 60); }, array_values(self::used_by($account_id, (int)$suite_id))));
	}
	// The members of a list of rows (Ref, Version) that need administrator rights, as text for a label: "PassMark runs as administrator", "A needs administrator rights"; empty when none do
	public static function admin_phrases($account_id, $offer, $rows)
	{
		$out = array();
		foreach($rows as $r)
		{
			$kind = self::admin_kind($account_id, $r['Ref'], $r['Version']);
			if($kind !== null)
			{
				$t = self::title_of($offer, $r['Ref']);
				$out[$t] = $t . ($kind === 'machine_install' ? ' installs for all users' : ' runs as administrator');
			}
		}
		return array_values($out);
	}
	// What a suite page says about the confirmation of a suite that holds a test needing administrator rights (plain text, the caller escapes it); null for any other suite
	public static function confirmation_text($account_id, $suite)
	{
		if(!self::ready() || empty(self::admin_refs($account_id, $suite['members'])))
		{
			return null;
		}
		if(!self::confirm_needed($account_id, $suite, $suite['members']))
		{
			return 'Confirmed by ' . $suite['ConfirmedBy'] . ' on ' . $suite['ConfirmedOn'] . ' (revision ' . (int)$suite['ConfirmedRevision'] . ').';
		}
		return $suite['ConfirmedRevision'] === null ? 'Not confirmed yet. Edit and save the suite to confirm it.' : 'Not confirmed since revision ' . (int)$suite['ConfirmedRevision'] . '. Edit and save the suite to confirm it.';
	}
	// The gate on saving a suite that holds a test that needs administrator rights (K1, K3): null, or why not. $state says what the save does with the confirmation: 'none' (no administrator test),
	// 'carry' (still covered by the confirmation, which moves to the new revision), 'confirm' (the person confirmed it now), 'needs' (refused only for want of the confirmation).
	// Taking the last administrator test out of a suite is allowed at any level (it narrows what runs).
	protected static function admin_gate($account_id, $rows, $before, $confirm, &$state)
	{
		$state = 'none';
		if(empty(self::admin_refs($account_id, $rows)))
		{
			return null;
		}
		if(!phoromatic_catalog_sched::level_one())
		{
			return 'An account administrator has to save this suite, because it has a test that needs administrator rights. Nothing was saved.';
		}
		if(!self::confirm_needed($account_id, $before, $rows))
		{
			$state = 'carry';
			return null;
		}
		if($confirm === null || (int)$confirm !== ($before === null ? 0 : (int)$before['Revision']))
		{
			$state = 'needs';
			return 'This suite has a test that needs administrator rights, so saving it needs the final check first. Nothing was saved.';
		}
		$state = 'confirm';
		return null;
	}
	// Deletes a suite no schedule uses: null on success, else why not
	public static function delete($account_id, $suite_id, $actor)
	{
		$s = self::get($account_id, (int)$suite_id);
		if($s === null)
		{
			return 'No such suite.';
		}
		$used = self::used_by($account_id, (int)$suite_id);
		if(!empty($used))
		{
			return 'Used by ' . implode(', ', array_map(function($t) { return self::clean($t, 60); }, array_values($used))) . '. Remove it there first.';
		}
		if(!empty(self::admin_refs($account_id, $s['members'])) && !phoromatic_catalog_sched::level_one())
		{
			return 'An account administrator has to delete this suite, because it has a test that needs administrator rights.';
		}
		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			return 'The database is busy; nothing was deleted.';
		}
		$ok = true;
		foreach(array('phoromatic_native_suite_members', 'phoromatic_native_suites') as $table)
		{
			$d = $db->prepare('DELETE FROM ' . $table . ' WHERE AccountID = :a AND SuiteID = :s');
			$d->bindValue(':a', $account_id);
			$d->bindValue(':s', (int)$suite_id);
			$ok = $ok && @$d->execute() !== false;
		}
		$ok = $ok && phoromatic_admin_audit::record($account_id, 'user', $actor[0], 'native_suite_deleted', array('actor_detail' => $actor[1], 'subject_type' => 'native_suite', 'subject_id' => (string)(int)$suite_id, 'subject_label' => $s['Title'],
			'detail' => array('suite' => (int)$suite_id, 'title' => $s['Title'], 'revision' => (int)$s['Revision'], 'members' => array_map(function($r) { return self::member_text(array(), $r); }, $s['members']))));
		if(!$ok || @$db->exec('COMMIT') === false)
		{
			@$db->exec('ROLLBACK');
			return 'The suite could not be deleted; nothing was changed.';
		}
		return null;
	}

	// ---- what a member says about its pin (section 6) ----

	// The state of a member's pin: array(state ('ok', 'superseded', 'withdrawn', 'dropped', 'unpinned', 'other'), newest, why). 'superseded' when a newer version is in the offer.
	public static function pin_state($account_id, $offer, $r)
	{
		if($r['Version'] !== null && ($why = phoromatic_catalog_sched::withdrawn($account_id, $r['Ref'], $r['Version'])) !== null)
		{
			return array('state' => 'withdrawn', 'newest' => isset($offer['catalog'][$r['Ref']]) ? $offer['catalog'][$r['Ref']]['order'][0] : null, 'why' => $why);
		}
		if(!isset($offer['catalog'][$r['Ref']]))
		{
			return array('state' => $r['Version'] === null ? 'other' : 'dropped', 'newest' => null, 'why' => null);
		}
		$newest = $offer['catalog'][$r['Ref']]['order'][0];
		if($r['Version'] === null)
		{
			return array('state' => 'unpinned', 'newest' => $newest, 'why' => null);
		}
		if(!isset($offer['catalog'][$r['Ref']]['versions'][$r['Version']]))
		{
			return array('state' => 'dropped', 'newest' => $newest, 'why' => null);
		}
		return array('state' => phoromatic_catalog_sched::compare($newest, $r['Version']) > 0 ? 'superseded' : 'ok', 'newest' => $newest, 'why' => null);
	}
	// Moves members of a saved suite to the newest version of their tests (section 6, CS3): $only is a position (one member) or null (every member that can move). array(error or null, moved, refused (list of text), final check or null).
	// $confirm is the revision confirmed on the final check, as save() takes it. A move of an administrator test (or of any test of a suite not confirmed at its current revision) comes back with the final check to show and changes nothing.
	// A member whose options the new manifest doesn't offer, or that would leave the suite without a platform, stays where it is and is listed.
	// $switch (the Switch to button of one member, $only given): a member pinned to a withdrawn version moves to the newest version of its own major series. Update and Update all never move a withdrawn one.
	// What asked for the save in the audit record (the Switch to button), set around one call of update()
	protected static $audit_via = null;
	public static function update($account_id, $suite_id, $only, $actor, $confirm = null, $switch = false)
	{
		$s = self::get($account_id, (int)$suite_id);
		if($s === null)
		{
			return array('No such suite.', 0, array(), null);
		}
		$offer = self::offer($account_id);
		$members = array();
		$moved = 0;
		$refused = array();
		foreach($s['members'] as $i => $m)
		{
			$members[] = array('ref' => $m['Ref'], 'version' => $m['Version'], 'options' => json_decode($m['OptionsJSON'], true) ?: array());
		}
		foreach($members as $i => $m)
		{
			if($only !== null && $i !== (int)$only)
			{
				continue;
			}
			$st = self::pin_state($account_id, $offer, $s['members'][$i]);
			if($m['version'] === null || $st['newest'] === null)
			{
				continue;
			}
			if($st['state'] === 'withdrawn')
			{
				$target = phoromatic_catalog_sched::switch_target($account_id, $m['ref'], $m['version']);
				if($target !== null && !$switch)
				{
					continue;   // it has a Switch to button; Update and Update all leave it alone
				}
				if(!$switch || $only === null || $target !== $st['newest'])
				{
					$refused[] = self::title_of($offer, $m['ref']) . ' ' . $m['version'] . ' stays where it is because there is no newer version in the same series; pick another version yourself';
					continue;
				}
			}
			else if($st['state'] !== 'superseded')
			{
				continue;
			}
			$try = $members;
			$try[$i]['version'] = $st['newest'];
			$bad = null;
			// the stored values are checked against the new manifest; a key that is gone is found below
			$t = phoromatic_native_admin::checked_options(array('options' => self::member_options($offer, $m['ref'], $st['newest'])), $m['options']);
			if(is_string($t))
			{
				$bad = $t;
			}
			else
			{
				$declared = array();
				foreach(self::member_options($offer, $m['ref'], $st['newest']) as $o)
				{
					$declared[] = is_array($o) && isset($o['key']) ? (string)$o['key'] : '';
				}
				foreach(array_keys($m['options']) as $k)
				{
					if(!in_array((string)$k, $declared, true))
					{
						$bad = 'the option ' . self::clean($k, 60) . ' is not offered by ' . $st['newest'];
					}
				}
			}
			if($bad === null)
			{
				list($why) = self::check($account_id, (int)$suite_id, $s['Title'], $try, $offer);
				$bad = $why;
			}
			if($bad !== null)
			{
				$refused[] = self::title_of($offer, $m['ref']) . ' ' . $st['newest'] . ' stays where it is because ' . $bad;
				continue;
			}
			$members = $try;
			$moved++;
		}
		if($moved == 0)
		{
			return array(null, 0, $refused, null);
		}
		$posted = array();
		foreach($members as $m)
		{
			$posted[] = $m;
		}
		$needs = false;
		self::$audit_via = $switch ? 'withdrawn_switch' : null;
		$e = self::save($account_id, (int)$suite_id, $s['Title'], (string)$s['Description'], $posted, $actor, $new_id, $confirm, $needs);
		self::$audit_via = null;
		// the fourth value is the final check to show when only the confirmation was missing (see final_check)
		return array($e, $e === null ? $moved : 0, $refused, $needs ? self::final_check($account_id, (int)$suite_id, $s['Title'], (string)$s['Description'], $posted) : null);
	}
}

?>
