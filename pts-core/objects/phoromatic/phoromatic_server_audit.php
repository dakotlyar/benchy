<?php

/*
	Benchy
	phoromatic_server_audit.php: the append-only audit trail of server-wide events (settings, server roles, migrations), kept apart from any account's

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

// Rows live in phoromatic.db (table phoromatic_server_audit, created by prepare_database() at schema 59). TenantID is the AccountID an
// event concerns, or NULL for the server itself. Append-only like phoromatic_admin_audit: the table refuses UPDATE and DELETE and an
// insert that reuses an AuditID. Only a server administrator ever reads it; a tenant never sees these rows.

class phoromatic_server_audit
{
	const ACTIONS = array('server_role_granted', 'server_role_revoked', 'server_setting_changed', 'migration', 'tenant_created', 'tenant_renamed', 'tenant_suspended', 'tenant_resumed', 'tenant_deleted',
		'tenant_restored', 'tenant_purged', 'tenant_purge_cleanup_failed', 'tenant_purge_cleaned', 'notice_marker', 'notice_dismissed',
		'member_added', 'member_level_changed', 'member_removed', 'user_disabled', 'user_enabled', 'user_password_reset', 'server_admin_joined_tenant', 'server_admin_left_tenant',
		'catalog_imported', 'catalog_import_refused', 'catalog_grant_changed', 'password_legacy_dropped', 'engine_imported', 'engine_import_refused', 'components_imported', 'components_import_refused',
		'server_update_imported', 'server_update_import_refused', 'server_update_requested', 'server_update_reauth_failed', 'server_update_result',
		'sso_user_linked', 'sso_user_unlinked', 'sso_sign_in_failed');
	const ACTOR_TYPES = array('user', 'root', 'cli', 'migration', 'system');

	protected static $last_error = null;
	protected static $pending = array();
	protected static $shutdown_registered = false;

	public static function last_error()
	{
		return self::$last_error;
	}
	public static function mirror_path()
	{
		return pts_logger::default_log_file_path() . 'phoromatic-server-audit.log';
	}
	public static function record($tenant_id, $actor_type, $actor, $action, $fields = array())
	{
		// $fields may carry: actor_detail, source_ip, subject_type, subject_id, subject_label, detail (array, stored as JSON). True only if
		// both the database row and the mirror log line were written; last_error() says what failed. Safe inside an open transaction.
		self::$last_error = null;
		try
		{
			$f = array();
			foreach(array('actor_detail', 'source_ip', 'subject_type', 'subject_id', 'subject_label') as $k)
			{
				$f[$k] = isset($fields[$k]) ? phoromatic_audit_core::clean($fields[$k]) : null;
			}
			if($f['source_ip'] === null && isset($_SERVER['REMOTE_ADDR']))
			{
				$f['source_ip'] = phoromatic_audit_core::clean($_SERVER['REMOTE_ADDR']);
			}
			$actor_type = in_array($actor_type, self::ACTOR_TYPES, true) ? $actor_type : 'system';
			$actor = phoromatic_audit_core::clean($actor);
			$detail = isset($fields['detail']) ? phoromatic_audit_core::encode_detail($fields['detail']) : null;
			$line = 'server audit: ' . $action . ' by ' . $actor_type . ' ' . $actor . ($f['source_ip'] ? ' from ' . $f['source_ip'] : '') . ($tenant_id !== null && $tenant_id !== '' ? ' tenant ' . phoromatic_audit_core::clean($tenant_id) : '') .
				($f['subject_type'] !== null ? ' ' . $f['subject_type'] . ' ' . $f['subject_id'] . ' "' . $f['subject_label'] . '"' : '') . ($detail !== null ? ' ' . $detail : '');
			$stored = false;
			if(!phoromatic_server::tenancy_ready())
			{
				self::$last_error = 'the database upgrade that creates the server audit has not run';
			}
			else if(!in_array($action, self::ACTIONS, true))
			{
				self::$last_error = 'unknown audit action';
			}
			else if(self::database() == null)
			{
				self::$last_error = 'audit database unavailable';
			}
			else if(($stmt = @phoromatic_server::$db->prepare('INSERT INTO phoromatic_server_audit (EventTime, ActorType, Actor, ActorDetail, SourceIP, Action, TenantID, SubjectType, SubjectID, SubjectLabel, Detail) VALUES (:event_time, :actor_type, :actor, :actor_detail, :source_ip, :action, :tenant_id, :subject_type, :subject_id, :subject_label, :detail)')) === false)
			{
				self::$last_error = 'server audit table unavailable';
			}
			else
			{
				$now = phoromatic_server::current_time();
				$stmt->bindValue(':event_time', $now);
				$stmt->bindValue(':actor_type', $actor_type);
				$stmt->bindValue(':actor', $actor);
				$stmt->bindValue(':action', $action);
				$stmt->bindValue(':tenant_id', $tenant_id === null || $tenant_id === '' ? null : phoromatic_audit_core::clean($tenant_id));
				foreach($f as $k => $v)
				{
					$stmt->bindValue(':' . $k, $v);
				}
				$stmt->bindValue(':detail', $detail);
				$stored = @$stmt->execute() !== false;
				if(!$stored)
				{
					self::$last_error = 'server audit row could not be written';
				}
				else
				{
					// The line goes to the log only once the row is committed (flush()): a change that is rolled back leaves no line behind
					// Held with what identifies the row: after a rollback an id can be handed out again to another process's row
					self::$pending[(int)phoromatic_server::$db->lastInsertRowID()] = array('line' => $line, 'time' => $now, 'actor' => $actor, 'action' => $action,
						'subject' => $f['subject_id'], 'detail' => $detail);
					if(!self::$shutdown_registered)
					{
						self::$shutdown_registered = true;
						register_shutdown_function(array(__CLASS__, 'flush'));
					}
				}
			}
			return $stored;
		}
		catch(Throwable $e)
		{
			self::$last_error = 'server audit error: ' . $e->getMessage();
			return false;
		}
	}
	public static function discard()
	{
		// After a ROLLBACK: the lines held for the rows that no longer exist are dropped
		self::$pending = array();
	}
	public static function flush()
	{
		// Writes the log lines of the rows that are in the database for everybody (a second connection sees only what is committed) and
		// forgets the rest. Called after a commit, and at the end of the request for whatever is left.
		if(empty(self::$pending))
		{
			return true;
		}
		$ok = true;
		$committed = array();
		try
		{
			$other = new SQLite3(phoromatic_server::phoromatic_path(false) . 'phoromatic.db', SQLITE3_OPEN_READONLY);
			$other->busyTimeout(5000);
			$check = $other->prepare('SELECT 1 FROM phoromatic_server_audit WHERE AuditID = :id AND EventTime = :time AND Actor = :actor AND Action = :action AND IFNULL(SubjectID, \'\') = :subject AND IFNULL(Detail, \'\') = :detail');
			foreach(self::$pending as $id => $p)
			{
				$check->bindValue(':id', (int)$id);
				$check->bindValue(':time', $p['time']);
				$check->bindValue(':actor', $p['actor']);
				$check->bindValue(':action', $p['action']);
				$check->bindValue(':subject', (string)$p['subject']);
				$check->bindValue(':detail', (string)$p['detail']);
				$r = $check->execute();
				if($r && $r->fetchArray())
				{
					$committed[] = $id;
				}
			}
			$other->close();
		}
		catch(Throwable $e)
		{
			$committed = array();
		}
		foreach($committed as $id)
		{
			$ok = phoromatic_audit_core::mirror(self::mirror_path(), self::$pending[$id]['line']) && $ok;
		}
		self::$pending = array();
		return $ok;
	}
	protected static function database()
	{
		if(phoromatic_server::$db == null)
		{
			phoromatic_server::prepare_database();
		}
		return phoromatic_server::$db;
	}
	public static function count_all()
	{
		return phoromatic_server::$db == null ? 0 : (int)phoromatic_server::$db->querySingle('SELECT COUNT(*) FROM phoromatic_server_audit');
	}
	public static function page($offset, $limit)
	{
		// Newest first, one page of it (for the console's ?server_audit)
		$rows = array();
		if(phoromatic_server::$db == null || !phoromatic_server::tenancy_ready())
		{
			return $rows;
		}
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_server_audit ORDER BY AuditID DESC LIMIT :limit OFFSET :offset');
		$stmt->bindValue(':limit', max(1, (int)$limit), SQLITE3_INTEGER);
		$stmt->bindValue(':offset', max(0, (int)$offset), SQLITE3_INTEGER);
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	// The catalog rows (imports and refusals), newest first, for ?server_catalog (server administrators and root, never a tenant)
	public static function catalog_rows($limit = 20)
	{
		$rows = array();
		if(phoromatic_server::$db == null || !phoromatic_server::tenancy_ready())
		{
			return $rows;
		}
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_server_audit WHERE Action IN (\'catalog_imported\', \'catalog_import_refused\', \'catalog_grant_changed\') ORDER BY AuditID DESC LIMIT :limit');
		$stmt->bindValue(':limit', max(1, (int)$limit), SQLITE3_INTEGER);
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	// The engine rows (imports and refusals), newest first, for the engine section of ?server_catalog
	public static function engine_rows($limit = 10)
	{
		$rows = array();
		if(phoromatic_server::$db == null || !phoromatic_server::tenancy_ready())
		{
			return $rows;
		}
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_server_audit WHERE Action IN (\'engine_imported\', \'engine_import_refused\') ORDER BY AuditID DESC LIMIT :limit');
		$stmt->bindValue(':limit', max(1, (int)$limit), SQLITE3_INTEGER);
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	// The component rows (imports and refusals), newest first, for the Updates section of ?server_catalog
	public static function component_rows($limit = 10)
	{
		$rows = array();
		if(phoromatic_server::$db == null || !phoromatic_server::tenancy_ready())
		{
			return $rows;
		}
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_server_audit WHERE Action IN (\'components_imported\', \'components_import_refused\') ORDER BY AuditID DESC LIMIT :limit');
		$stmt->bindValue(':limit', max(1, (int)$limit), SQLITE3_INTEGER);
		$result = $stmt->execute();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	// The tiers whose last same_pair_differs refusal has no import of that tier after it (the notice of server design 8.1 stays until one succeeds)
	public static function same_pair_tiers()
	{
		$tiers = array();
		if(phoromatic_server::$db == null || !phoromatic_server::tenancy_ready())
		{
			return $tiers;
		}
		$result = phoromatic_server::$db->query('SELECT SubjectID, MAX(AuditID) AS Last FROM phoromatic_server_audit WHERE Action = \'catalog_import_refused\' AND SubjectID IS NOT NULL AND Detail LIKE \'%"reason":"same_pair_differs"%\' GROUP BY SubjectID');
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$stmt = phoromatic_server::$db->prepare('SELECT 1 FROM phoromatic_server_audit WHERE Action = \'catalog_imported\' AND SubjectID = :tier AND AuditID > :last AND Detail NOT LIKE \'%"unchanged":true%\' LIMIT 1');
			$stmt->bindValue(':tier', $row['SubjectID']);
			$stmt->bindValue(':last', (int)$row['Last'], SQLITE3_INTEGER);
			$later = $stmt->execute();
			if($later && $later->fetchArray() === false)
			{
				$tiers[] = $row['SubjectID'];
			}
		}
		return $tiers;
	}
	public static function recent($limit = 50)
	{
		// Newest first; for a server administrator's page or command, never for a tenant
		if(phoromatic_server::$db == null)
		{
			return array();
		}
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_server_audit ORDER BY AuditID DESC LIMIT :limit');
		$stmt->bindValue(':limit', max(1, (int)$limit), SQLITE3_INTEGER);
		$result = $stmt->execute();
		$rows = array();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
}

?>
