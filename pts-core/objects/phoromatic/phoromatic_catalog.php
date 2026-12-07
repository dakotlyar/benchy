<?php

/*
	Benchy
	phoromatic_catalog.php: what the server keeps of the signed test catalog (E4.4 C2, server design 2 and 4.1): the tables, the files, and what is served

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

// The catalog belongs to the server, not to an account: its tables have no AccountID and its files sit under <storage>/catalog/, outside
// accounts/, so a tenant purge cannot reach them. The tables hold exactly what the engine keeps in state.json (the pair, the ledger and the
// revocations, split by tier) plus the entries of each served index for the pages and the picker. phoromatic_catalog_import writes them.

class phoromatic_catalog
{
	const SCHEMA_STEP = 63;   // every "is the schema new enough" check uses this, so renumbering the step is one line
	const STATE_VERSION = 1;
	const TIERS = array('public', 'private');
	const GRANTS_STEP = 68;   // named catalogs (NC3): the tiers table without its two-name CHECK and with a Title, and the grants table; the step after the legacy password drop (67)

	public static function schema_sql()
	{
		return array(
			'CREATE TABLE IF NOT EXISTS phoromatic_catalog_state (Singleton INTEGER PRIMARY KEY CHECK (Singleton = 1), StateVersion INTEGER NOT NULL, RetiredBelow INTEGER NOT NULL DEFAULT 0, ChangedOn TEXT, PackagedSHA256 TEXT, PackagedOutcome TEXT, PackagedOn TEXT)',
			self::tiers_sql(),
			'CREATE TABLE IF NOT EXISTS phoromatic_catalog_ledger (Tier TEXT NOT NULL, Kind TEXT NOT NULL CHECK (Kind IN (\'test\', \'suite\')), Ref TEXT NOT NULL, Hash TEXT NOT NULL, PRIMARY KEY (Tier, Kind, Ref))',
			'CREATE TABLE IF NOT EXISTS phoromatic_catalog_revoked (Tier TEXT NOT NULL, Ref TEXT NOT NULL, Reason TEXT NOT NULL, PRIMARY KEY (Tier, Ref))',
			'CREATE TABLE IF NOT EXISTS phoromatic_catalog_entries (Tier TEXT NOT NULL, Kind TEXT NOT NULL CHECK (Kind IN (\'test\', \'suite\')), ID TEXT NOT NULL, Version TEXT NOT NULL, PackSHA256 TEXT, PackSize INTEGER, MinEngine TEXT NOT NULL, Platforms TEXT, LicenseClass TEXT, Title TEXT NOT NULL, MachineInstall TEXT, ElevatedRun INTEGER NOT NULL DEFAULT 0, EntryJSON TEXT NOT NULL, PRIMARY KEY (Tier, Kind, ID, Version))',
			'CREATE INDEX IF NOT EXISTS phoromatic_catalog_entries_pack ON phoromatic_catalog_entries (PackSHA256)');
	}
	// The tiers table: any catalog name is a Tier (checked in PHP by valid_name()); Title is the catalog's signed display name, null when its index has none
	public static function tiers_sql()
	{
		return 'CREATE TABLE IF NOT EXISTS phoromatic_catalog_tiers (Tier TEXT PRIMARY KEY, Generation INTEGER NOT NULL, Sequence INTEGER NOT NULL, SignedSHA256 TEXT NOT NULL, KeyID TEXT NOT NULL, Issued TEXT NOT NULL, MinGeneration INTEGER, TestCount INTEGER NOT NULL, SuiteCount INTEGER NOT NULL, RevokedCount INTEGER NOT NULL, BundleSHA256 TEXT NOT NULL, ImportedOn TEXT NOT NULL, ImportedBy TEXT NOT NULL, ImportedVia TEXT NOT NULL CHECK (ImportedVia IN (\'cli\', \'web\', \'package\')), ImportedAccount TEXT, Title TEXT)';
	}
	// Which catalogs an account has beyond public (NC3). `public` is never in it.
	public static function grants_sql()
	{
		return array('CREATE TABLE IF NOT EXISTS phoromatic_catalog_grants (AccountID TEXT NOT NULL, Catalog TEXT NOT NULL, GrantedBy TEXT NOT NULL, GrantedOn TEXT NOT NULL, PRIMARY KEY (AccountID, Catalog))');
	}
	public static function ready()
	{
		return phoromatic_server::$db != null && phoromatic_server::read_database_version() >= self::SCHEMA_STEP;
	}
	// True once the grants table exists (schema 68). Before it every tenant is served every catalog the server holds, as in 0.14.0.
	public static function grants_ready()
	{
		return phoromatic_server::$db != null && phoromatic_server::read_database_version() >= self::GRANTS_STEP;
	}
	// A catalog name (catalog spec 3): lower-case letters and digits, a letter first, 2 to 24 long, and none of the reserved names
	public static function valid_name($name)
	{
		return phoromatic_catalog_verify::valid_name($name);
	}

	// ---- the files ----

	public static function dir($sub = '')
	{
		return phoromatic_server::phoromatic_path(false) . 'catalog/' . $sub;
	}
	public static function signed_path($sha)
	{
		return self::dir('signed/' . $sha . '.signed');
	}
	public static function pack_path($sha)
	{
		return self::dir('packs/' . $sha . '.zip');
	}
	public static function ensure_dirs()
	{
		foreach(array('', 'signed/', 'packs/', 'work/') as $sub)
		{
			$d = self::dir($sub);
			if(!is_dir($d) && !@mkdir($d, 0700) && !is_dir($d))
			{
				throw new phoromatic_catalog_refusal(phoromatic_catalog_refusal::STORAGE, 'The catalog folder ' . $d . ' could not be made.');
			}
			@chmod($d, 0700);
		}
	}

	// ---- the tables ----

	// Every row of a query, or false when it failed (a caller that deletes files on what it reads must tell "none" from "could not read")
	protected static function rows($sql, $binds = array())
	{
		if(!self::ready() || ($stmt = @phoromatic_server::$db->prepare($sql)) === false)
		{
			return false;
		}
		foreach($binds as $k => $v)
		{
			$stmt->bindValue($k, $v);
		}
		$result = @$stmt->execute();
		if($result === false)
		{
			return false;
		}
		$rows = array();
		while($row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	public static function tier_rows()
	{
		$rows = self::rows('SELECT * FROM phoromatic_catalog_tiers ORDER BY Tier');
		$out = array();
		foreach($rows ?: array() as $r)
		{
			$out[$r['Tier']] = $r;
		}
		return $out;
	}
	public static function state_row()
	{
		$rows = self::rows('SELECT * FROM phoromatic_catalog_state WHERE Singleton = 1');
		return $rows ? $rows[0] : array('StateVersion' => self::STATE_VERSION, 'RetiredBelow' => 0, 'ChangedOn' => null, 'PackagedSHA256' => null, 'PackagedOutcome' => null, 'PackagedOn' => null);
	}
	// The engine's state.json as the verifier takes it (phoromatic_catalog_verify's header says its shape), read from the tables. An integer
	// column that came back as anything else is the verifier's to refuse (state_corrupt), not this function's to fix.
	// A SELECT that fails is a refusal here, never "no rows": the rollback, ledger and revocation checks must not fail open on a table they could not read.
	protected static function strict_rows($sql)
	{
		$rows = self::rows($sql);
		if($rows === false)
		{
			throw new phoromatic_catalog_refusal(phoromatic_catalog_refusal::STATE_CORRUPT, 'the stored catalog state could not be read (' . substr($sql, 0, 60) . ')');
		}
		return $rows;
	}
	public static function state()
	{
		$state = phoromatic_catalog_verify::new_state();
		foreach(array('phoromatic_catalog_state', 'phoromatic_catalog_tiers', 'phoromatic_catalog_ledger', 'phoromatic_catalog_revoked') as $t)
		{
			self::strict_rows('SELECT 1 FROM ' . $t . ' LIMIT 1');
		}
		$state['retired_below'] = (int)self::state_row()['RetiredBelow'];
		foreach(self::strict_rows('SELECT * FROM phoromatic_catalog_tiers ORDER BY Tier') as $r)
		{
			$tier = $r['Tier'];
			$state['tiers'][$tier] = array('generation' => $r['Generation'], 'sequence' => $r['Sequence'], 'signed_sha256' => $r['SignedSHA256'], 'tests' => array(), 'suites' => array(), 'revoked' => array());
		}
		foreach(self::strict_rows('SELECT Tier, Kind, Ref, Hash FROM phoromatic_catalog_ledger') as $r)
		{
			if(isset($state['tiers'][$r['Tier']]))
			{
				$state['tiers'][$r['Tier']][$r['Kind'] === 'suite' ? 'suites' : 'tests'][$r['Ref']] = $r['Hash'];
			}
		}
		foreach(self::strict_rows('SELECT Tier, Ref FROM phoromatic_catalog_revoked ORDER BY Ref') as $r)
		{
			if(isset($state['tiers'][$r['Tier']]))
			{
				$state['tiers'][$r['Tier']]['revoked'][] = $r['Ref'];
			}
		}
		return $state;
	}
	public static function entries($tier, $kind = null)
	{
		return self::rows('SELECT * FROM phoromatic_catalog_entries WHERE Tier = :tier' . ($kind !== null ? ' AND Kind = :kind' : '') . ' ORDER BY Kind, ID, Version', $kind !== null ? array(':tier' => $tier, ':kind' => $kind) : array(':tier' => $tier)) ?: array();
	}
	// Every entry (test kind) of one id in the given tiers, newest rows in no particular order; for the schedule picker and its rules (C4)
	public static function entries_of_id($tiers, $id)
	{
		if(empty($tiers) || !is_string($id) || $id === '')
		{
			return array();
		}
		$binds = array(':id' => $id);
		$marks = array();
		foreach(array_values($tiers) as $i => $tier)
		{
			$binds[':t' . $i] = $tier;
			$marks[] = ':t' . $i;
		}
		return self::rows('SELECT * FROM phoromatic_catalog_entries WHERE Kind = \'test\' AND ID = :id AND Tier IN (' . implode(', ', $marks) . ') ORDER BY Tier, Version', $binds) ?: array();
	}
	// Why an id@version was withdrawn, or null. A withdrawal in any catalog holds a schedule (a revocation crosses tiers, catalog spec 8.5), but its reason is shown only when the withdrawing
	// catalog is one this account is served; otherwise the text is generic ($tiers is the account's served tiers when the caller already has them).
	const WITHDRAWN_GENERIC = 'this version is not offered any more';
	public static function revoked_reason($ref_at_version, $account_id, $tiers = null)
	{
		$rows = self::rows('SELECT Tier, Reason FROM phoromatic_catalog_revoked WHERE Ref = :r ORDER BY Tier', array(':r' => $ref_at_version));
		if(empty($rows))
		{
			return null;
		}
		$tiers = $tiers === null ? self::tiers_for_account($account_id) : $tiers;
		foreach($rows as $r)
		{
			if(in_array($r['Tier'], $tiers, true))
			{
				return (string)$r['Reason'];
			}
		}
		return self::WITHDRAWN_GENERIC;
	}
	public static function revoked($tier)
	{
		return self::rows('SELECT Ref, Reason FROM phoromatic_catalog_revoked WHERE Tier = :tier ORDER BY Ref', array(':tier' => $tier)) ?: array();
	}

	// ---- what is stored and what is served ----

	// The stored index.signed of a tier, or null when the file is missing or isn't the file the row names (a damaged file is no file)
	public static function stored_signed($tier)
	{
		$rows = self::tier_rows();
		if(!isset($rows[$tier]) || !preg_match('/^[0-9a-f]{64}$/', $rows[$tier]['SignedSHA256']) || !is_file($path = self::signed_path($rows[$tier]['SignedSHA256'])) || ($bytes = @file_get_contents($path)) === false)
		{
			return null;
		}
		return hash('sha256', $bytes) === $rows[$tier]['SignedSHA256'] ? $bytes : null;
	}
	// A stored pack file is whole enough when it is there at the size the index gave (the engine hashes every byte it takes)
	public static function pack_present($sha, $size)
	{
		return is_file($path = self::pack_path($sha)) && filesize($path) === (int)$size;
	}
	// array('served' => bool, 'why' => string|null) for one tier (server design 4.1): the row exists, its key isn't denied, its generation
	// isn't retired, and its stored file is there. The floor is not applied again, and the key need not be in the table: a planned rotation
	// that drops a key leaves a stored tier served.
	public static function tier_status($tier, $trust = null, $rows = null, $retired_below = null)
	{
		$rows = $rows === null ? self::tier_rows() : $rows;
		if(!isset($rows[$tier]))
		{
			return array('served' => false, 'why' => 'none');
		}
		$r = $rows[$tier];
		if($trust === null)
		{
			try
			{
				$trust = phoromatic_catalog_keys::load();
			}
			catch(phoromatic_catalog_refusal $e)
			{
				return array('served' => false, 'why' => 'key_table');
			}
		}
		$retired_below = $retired_below === null ? (int)self::state_row()['RetiredBelow'] : $retired_below;
		if($trust->is_denied($r['KeyID']))
		{
			return array('served' => false, 'why' => 'denied_key');
		}
		if($r['Generation'] < $retired_below)
		{
			return array('served' => false, 'why' => 'retired_key');
		}
		if(self::stored_signed($tier) === null)
		{
			return array('served' => false, 'why' => 'file_missing');
		}
		return array('served' => true, 'why' => null);
	}
	public static function served_tiers()
	{
		$out = array();
		foreach(array_keys(self::tier_rows()) as $tier)
		{
			if(self::tier_status($tier)['served'])
			{
				$out[] = $tier;
			}
		}
		return $out;
	}
	// public, private, then the rest by name (catalog spec 5.3)
	public static function order_tiers($tiers)
	{
		usort($tiers, function($a, $b)
		{
			$rank = function($t) { return $t === 'public' ? 0 : ($t === 'private' ? 1 : 2); };
			return $rank($a) <=> $rank($b) ?: strcmp($a, $b);
		});
		return $tiers;
	}
	// The catalogs an account has been granted besides public, or false when the table could not be read
	public static function granted($account_id)
	{
		$rows = self::rows('SELECT Catalog FROM phoromatic_catalog_grants WHERE AccountID = :a', array(':a' => (string)$account_id));
		return $rows === false ? false : array_column($rows, 'Catalog');
	}
	// The tiers an account is served (server design 4.1, NC3): the served catalogs that are public or granted to it, in order. Every catalog read goes
	// through this one function: hello, the list route, both file routes, the picker, the suites and the local result checks. A grants table that
	// can't be read serves public only (the boundary fails closed); one that doesn't exist yet (the schema step is waiting) changes nothing from 0.14.0.
	public static function tiers_for_account($account_id)
	{
		return self::granted_of(self::served_tiers(), $account_id);
	}
	// The part of a list of served tiers an account has, in order
	protected static function granted_of($served, $account_id)
	{
		if(!self::grants_ready())
		{
			return self::order_tiers($served);
		}
		$granted = self::granted($account_id);
		$granted = $granted === false ? array() : $granted;
		return self::order_tiers(array_values(array_filter($served, function($t) use ($granted) { return $t === 'public' || in_array($t, $granted, true); })));
	}
	// The display name of a catalog (11.1): public and private are always Free and Non-free; any other is its signed title, or its name
	public static function label($tier, $rows = null)
	{
		if($tier === 'public' || $tier === 'private')
		{
			return $tier === 'public' ? 'Free' : 'Non-free';
		}
		$rows = $rows === null ? self::tier_rows() : $rows;
		return isset($rows[$tier]) && isset($rows[$tier]['Title']) && trim((string)$rows[$tier]['Title']) !== '' ? (string)$rows[$tier]['Title'] : $tier;
	}
	// The held rule (11.1): the labels of the served catalogs that hold this id when this account has none of them (so the id is not offered to it); empty when the account has
	// a catalog that holds the id, or when no catalog the server serves does. $split is split_tiers(), which a caller that asks about many ids makes once.
	public static function ungranted_holders($account_id, $id, $split = null)
	{
		list($mine, $others) = $split === null ? self::split_tiers($account_id) : $split;
		if(empty($others) || !empty(self::entries_of_id($mine, $id)))
		{
			return array();
		}
		$rows = self::tier_rows();
		$out = array();
		foreach(self::entries_of_id($others, $id) as $e)
		{
			$out[$e['Tier']] = self::label($e['Tier'], $rows);
		}
		return array_values($out);
	}
	// array(the tiers this account is served, the served tiers it is not): reading a stored index to check it is the expensive part, so it is done here once
	public static function split_tiers($account_id)
	{
		$served = self::served_tiers();
		$mine = self::granted_of($served, $account_id);
		return array($mine, array_values(array_diff($served, $mine)));
	}
	// Every id the server serves in catalogs this account has none of, for the picker (a system's report of such a test is not offered either)
	public static function ungranted_ids($account_id)
	{
		$out = array();
		foreach(self::split_tiers($account_id)[1] as $tier)
		{
			foreach(self::entries($tier, 'test') as $e)
			{
				$out[$e['ID']] = true;
			}
		}
		return array_keys($out);
	}
	// The size the entries give a pack, when an entry of one of $tiers names it; null otherwise (the pack route's "no entry names it")
	public static function pack_size($sha, $tiers)
	{
		if(!is_string($sha) || !preg_match('/^[0-9a-f]{64}\z/', $sha) || empty($tiers))
		{
			return null;
		}
		$binds = array(':sha' => $sha);
		$marks = array();
		foreach(array_values($tiers) as $i => $tier)
		{
			$binds[':t' . $i] = $tier;
			$marks[] = ':t' . $i;
		}
		$rows = self::rows('SELECT PackSize FROM phoromatic_catalog_entries WHERE PackSHA256 = :sha AND Tier IN (' . implode(', ', $marks) . ') LIMIT 1', $binds);
		return $rows ? (int)$rows[0]['PackSize'] : null;
	}
	// What hello tells an approved agent (server design 5.2, NC3): the pair of each catalog the account is served, or null when it has none. A name other than public and private
	// goes only to an agent that said catalog_named_v1 ($named), with its title when there is one; an older engine would refuse it.
	public static function hello_tiers($account_id, $named = true)
	{
		$rows = self::tier_rows();
		$out = array();
		foreach(self::tiers_for_account($account_id) as $tier)
		{
			if(!isset($rows[$tier]))
			{
				continue;
			}
			$item = array('tier' => $tier, 'generation' => (int)$rows[$tier]['Generation'], 'sequence' => (int)$rows[$tier]['Sequence']);
			if($tier !== 'public' && $tier !== 'private')
			{
				if(!$named)
				{
					continue;
				}
				if(isset($rows[$tier]['Title']) && (string)$rows[$tier]['Title'] !== '')
				{
					$item['title'] = (string)$rows[$tier]['Title'];
				}
			}
			$out[] = $item;
		}
		return empty($out) ? null : array('tiers' => $out);
	}
	// The catalogs this account is served that an agent without catalog_named_v1 is not told about: array of labels (the Systems page names them)
	public static function named_for_account($account_id)
	{
		$rows = self::tier_rows();
		$out = array();
		foreach(self::tiers_for_account($account_id) as $tier)
		{
			if($tier !== 'public' && $tier !== 'private' && isset($rows[$tier]))
			{
				$out[$tier] = self::label($tier, $rows);
			}
		}
		return array_values($out);
	}
	// True when the catalog changed after this system's last hello (server design 5.3): the poll then asks the agent to say hello again first
	public static function changed_since($changed_on, $hello_on)
	{
		return is_string($changed_on) && $changed_on !== '' && is_string($hello_on) && strcmp($changed_on, $hello_on) >= 0;   // (>=: a change in the second of a hello is announced too; the one extra hello is cheap)
	}
	// How many packs the entries name that are missing or the wrong size on disk
	public static function missing_packs()
	{
		$n = 0;
		foreach(self::rows('SELECT DISTINCT PackSHA256, PackSize FROM phoromatic_catalog_entries WHERE PackSHA256 IS NOT NULL') ?: array() as $r)
		{
			$n += self::pack_present($r['PackSHA256'], $r['PackSize']) ? 0 : 1;
		}
		return $n;
	}

	// ---- notices (red lines on the server settings page, and on the catalog page when it exists) ----

	public static function notices()
	{
		$out = array();
		if(!self::ready())
		{
			return $out;
		}
		$state = self::state_row();
		if(!empty($state['PackagedOutcome']) && preg_match('/^refused \(\w+\): (.*)$/s', $state['PackagedOutcome'], $m))
		{
			$out[] = 'The catalog bundle that came with this version of Benchy was not imported: ' . rtrim($m[1], '.') . '. The catalog you had is unchanged.';
		}
		$labels = array();
		$all_rows = self::tier_rows();
		foreach(array_keys($all_rows) as $tier)
		{
			$labels[$tier] = $tier === 'public' || $tier === 'private' ? strtolower(self::label($tier)) : self::label($tier, $all_rows);
		}
		foreach(self::tier_rows() as $tier => $r)
		{
			$s = self::tier_status($tier, null, null, (int)$state['RetiredBelow']);
			if($s['served'])
			{
				continue;
			}
			$name = 'The ' . $labels[$tier] . ' catalog';
			$out[] = array('denied_key' => $name . ' was signed with a key that is no longer trusted. Import a newer release.',
				'retired_key' => $name . ' was signed with a retired key (generation ' . (int)$r['Generation'] . '). Import a newer release.',
				'file_missing' => $name . '\'s stored file is missing or damaged. Import the same bundle again to repair it.',
				'key_table' => 'The server\'s catalog key table is damaged, so the stored catalog is not served.')[$s['why']];
		}
		foreach(self::tier_rows() as $tier => $r)
		{
			// (the issue date is the publisher's: a catalog issued over a year ago is old whether or not it is served)
			if(($t = strtotime($r['Issued'])) !== false && time() - $t > 365 * 86400)
			{
				$out[] = 'The ' . $labels[$tier] . ' catalog is more than a year old. Check for a newer release.';
			}
		}
		foreach(phoromatic_server_audit::same_pair_tiers() as $tier)
		{
			if(isset($labels[$tier]))
			{
				$out[] = 'Two different catalogs with the same release number were offered for the ' . $labels[$tier] . ' tier. That means the signing process or a key is broken. Tell the catalog\'s publisher.';
			}
		}
		if(($problem = phoromatic_catalog_import::this_php_problem()) !== null)
		{
			$out[] = $problem . ' Imports are refused until that is fixed; the stored catalog is still served.';
		}
		if(($n = self::missing_packs()) > 0)
		{
			$out[] = $n . ' test pack' . ($n == 1 ? ' is' : 's are') . ' missing from storage. Import the same bundle again to put ' . ($n == 1 ? 'it' : 'them') . ' back.';
		}
		return array_values(array_unique($out));
	}
	public static function notices_html()
	{
		$h = '';
		foreach(self::notices() as $n)
		{
			$h .= phoromatic_ui::message('warn', htmlspecialchars($n, ENT_QUOTES), '', null, false);
		}
		return $h;
	}
}

?>
