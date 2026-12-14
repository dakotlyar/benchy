<?php

/*
	Benchy
	Append-only audit trail for administrative events on systems (and later benches).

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

// Rows live in phoromatic.db (table phoromatic_admin_audit, created by a prepare_database() migration step), next to the data they
// describe, so a system delete can write its audit row in the SAME transaction as the change. Append-only: this class only INSERTs and
// SELECTs and the table has triggers that refuse UPDATE/DELETE. Every event is also mirrored to a log file next to the pts_logger logs.
// Modelled on phoromatic_private_repo_audit (whose action whitelist is deliberately not widened).

class phoromatic_admin_audit
{
	const ACTIONS = array('system_delete', 'system_delete_cleanup_failed', 'system_restore', 'system_adopt', 'system_register_new', 'system_adopt_refused', 'client_phone_home_set', 'pts_engine_set', 'https_cert_upload', 'https_mode_change', 'discovery_announce_change',
		'bench_create', 'bench_retire', 'bench_demote', 'bench_member_add', 'bench_token_create', 'bench_token_revoke', 'bench_cli_auth_failed', 'result_reassign', 'ticket_rerun_request', 'component_create', 'component_edit', 'component_retire', 'session_start', 'session_end',
		'bench_drift_ack', 'bench_drift_detected', 'bench_drift_cleared', 'bench_constant_changed', 'bench_constant_restored', 'bench_part_double_booked',
		'agent_code_create', 'agent_code_revoke', 'agent_enrolled', 'agent_enroll_failed', 'agent_enrol_failed', 'agent_auth_failed', 'agent_failures_capped', 'join_codes_paused', 'agent_token_revoke', 'agent_machine_mismatch', 'v2_allow_http_set', 'agent_policy_set', 'v2_mirrors_set', 'native_test_add', 'native_test_remove', 'native_test_version_set', 'native_suite_created', 'native_suite_changed', 'native_suite_deleted', 'native_suite_elevation_confirmed', 'admin_schedule_changed', 'web_login_failed', 'tenant_auto_approve_set', 'v1_account_unknown', 'claim_refused', 'feed_denied',
		'account_setting_set', 'account_env_set', 'client_script_set', 'member_level_changed', 'user_created', 'member_added', 'member_removed', 'server_admin_joined_tenant', 'server_admin_left_tenant', 'user_disabled', 'user_enabled', 'user_password_reset', 'sso_settings_set', 'loop_marked', 'loop_cancelled');
	// Server-wide settings: each change is also written to phoromatic_server_audit in the same transaction (the row here stays, so the
	// account whose administrator made it still sees it)
	const SERVER_WIDE = array('client_phone_home_set', 'pts_engine_set', 'https_cert_upload', 'https_mode_change', 'discovery_announce_change', 'v2_allow_http_set', 'v2_mirrors_set', 'tenant_auto_approve_set', 'sso_settings_set');
	// Actions an operator (root or a server admin) causes in a tenant's audit from the server console; the account page never shows their source IP
	const OPERATOR_ACTIONS = array('member_added', 'member_level_changed', 'member_removed', 'server_admin_joined_tenant', 'server_admin_left_tenant', 'user_disabled', 'user_enabled', 'user_password_reset');
	const MAX_FIELD = phoromatic_audit_core::MAX_FIELD;

	protected static $last_error = null;

	public static function last_error()
	{
		return self::$last_error;
	}
	protected static function clean($value, $max = self::MAX_FIELD)
	{
		return phoromatic_audit_core::clean($value, $max);
	}
	public static function record($account_id, $actor_type, $actor, $action, $fields = array())
	{
		// $fields may carry: actor_detail, source_ip, subject_type, subject_id, subject_label, detail (array, stored as JSON).
		// True only if BOTH the database row and the mirror log line were written; last_error() says what failed otherwise.
		// Safe to call inside an open transaction (it only INSERTs); the caller rolls back when this returns false.
		self::$last_error = null;
		try
		{
			$f = array();
			foreach(array('actor_detail', 'source_ip', 'subject_type', 'subject_id', 'subject_label') as $k)
			{
				$f[$k] = isset($fields[$k]) ? self::clean($fields[$k]) : null;
			}
			if($f['source_ip'] === null && isset($_SERVER['REMOTE_ADDR']))
			{
				$f['source_ip'] = self::clean($_SERVER['REMOTE_ADDR']);
			}
			$actor_type = self::clean($actor_type);
			$actor = self::clean($actor);
			$detail = isset($fields['detail']) ? phoromatic_audit_core::encode_detail($fields['detail']) : null;

			$line = 'admin audit: ' . $action . ' by ' . $actor_type . ' ' . $actor . ($f['source_ip'] ? ' from ' . $f['source_ip'] : '') .
				($f['subject_type'] !== null ? ' ' . $f['subject_type'] . ' ' . $f['subject_id'] . ' "' . $f['subject_label'] . '"' : '') . ($detail !== null ? ' ' . $detail : '');
			// Mirror first, so a line exists even when the database write (or the surrounding transaction) fails
			$mirrored = self::mirror($line);

			$stored = false;
			if(!in_array($action, self::ACTIONS, true))
			{
				self::$last_error = 'unknown audit action';
			}
			else if(!self::database_ready())
			{
				self::$last_error = 'audit database unavailable';
			}
			else if(($stmt = @phoromatic_server::$db->prepare('INSERT INTO phoromatic_admin_audit (AccountID, EventTime, ActorType, Actor, ActorDetail, SourceIP, Action, SubjectType, SubjectID, SubjectLabel, Detail) VALUES (:account_id, :event_time, :actor_type, :actor, :actor_detail, :source_ip, :action, :subject_type, :subject_id, :subject_label, :detail)')) === false)
			{
				self::$last_error = 'audit table unavailable';
			}
			else
			{
				$stmt->bindValue(':account_id', self::clean($account_id));
				$stmt->bindValue(':event_time', phoromatic_server::current_time());
				$stmt->bindValue(':actor_type', $actor_type);
				$stmt->bindValue(':actor', $actor);
				$stmt->bindValue(':action', $action);
				foreach($f as $k => $v)
				{
					$stmt->bindValue(':' . $k, $v);
				}
				$stmt->bindValue(':detail', $detail);
				$stored = @$stmt->execute() !== false;
				if(!$stored)
				{
					self::$last_error = 'audit row could not be written';
				}
				else if(in_array($action, self::SERVER_WIDE, true) && phoromatic_server::tenancy_ready())
				{
					$fields['detail'] = array_merge(array('change' => $action, 'from_account' => (string)$account_id), isset($fields['detail']) && is_array($fields['detail']) ? $fields['detail'] : array());
					$stored = phoromatic_server_audit::record(null, $actor_type, $actor, 'server_setting_changed', $fields + array('subject_type' => 'server_setting', 'subject_id' => $action));
					if(!$stored)
					{
						self::$last_error = 'server audit: ' . phoromatic_server_audit::last_error();
					}
				}
			}
			if(!$mirrored && self::$last_error === null)
			{
				self::$last_error = 'audit log file could not be written';
			}
			return $stored && $mirrored;
		}
		catch(Throwable $e)
		{
			self::$last_error = 'audit error: ' . $e->getMessage();
			return false;
		}
	}
	public static function mirror_path()
	{
		return pts_logger::default_log_file_path() . 'phoromatic-admin-audit.log';
	}
	public static function mirror_note($text)
	{
		// A follow-up line in the mirror log (e.g. "rolled back"); never throws
		try
		{
			return self::mirror('admin audit: ' . self::clean($text, 300));
		}
		catch(Throwable $e)
		{
			return false;
		}
	}
	protected static function mirror($line)
	{
		return phoromatic_audit_core::mirror(self::mirror_path(), $line);
	}
	protected static function database_ready()
	{
		if(phoromatic_server::$db == null)
		{
			phoromatic_server::prepare_database();
		}
		return phoromatic_server::$db != null;
	}
	public static function recent($account_id, $limit = 50)
	{
		// Newest first
		if(!self::database_ready())
		{
			return array();
		}
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_admin_audit WHERE AccountID = :account_id ORDER BY AuditID DESC LIMIT :limit');
		$stmt->bindValue(':account_id', $account_id);
		$stmt->bindValue(':limit', max(1, (int)$limit), SQLITE3_INTEGER);
		$result = $stmt->execute();
		$rows = array();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	public static function count_for_account($account_id)
	{
		// Read-only. $account_id must be $_SESSION['AccountID'], never a request value. An empty or non-string id counts 0 (rows with AccountID = '' never match).
		if(!is_string($account_id) || $account_id === '' || !self::database_ready())
		{
			return 0;
		}
		$stmt = phoromatic_server::$db->prepare('SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE AccountID = :a');
		$stmt->bindValue(':a', $account_id);
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		return $row ? (int)$row['n'] : 0;
	}
	public static function page_for_account($account_id, $offset, $limit)
	{
		// Read-only, newest first (EventTime, then AuditID). $account_id must be $_SESSION['AccountID'], never a request value.
		// $limit is clamped to 1-200 and $offset to 0 or more. Returns raw rows (unescaped; the caller escapes), or array() for an empty/non-string id.
		if(!is_string($account_id) || $account_id === '' || !self::database_ready())
		{
			return array();
		}
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_admin_audit WHERE AccountID = :a ORDER BY EventTime DESC, AuditID DESC LIMIT :limit OFFSET :offset');
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':limit', min(200, max(1, (int)$limit)), SQLITE3_INTEGER);
		$stmt->bindValue(':offset', max(0, (int)$offset), SQLITE3_INTEGER);
		$result = $stmt->execute();
		$rows = array();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		return $rows;
	}
	public static function ip_visible_on_account_page($row)
	{
		// The render-time rule (K1): an operator's address must not reach a tenant admin. False for root rows, the operator member actions
		// and server-wide setting changes (those IPs stay on the server audit); true for everything else.
		$row = is_array($row) ? $row : array();
		$actor_type = isset($row['ActorType']) ? $row['ActorType'] : '';
		$action = isset($row['Action']) ? $row['Action'] : '';
		return $actor_type !== 'root' && !in_array($action, self::OPERATOR_ACTIONS, true) && !in_array($action, self::SERVER_WIDE, true);
	}
	public static function detail_lines($detail_json, $max = 300)
	{
		// Plain text, NOT escaped: the caller must h() every part. Returns a list of array(key, full, short, was_cut): short is full cut at $max
		// characters (multibyte-safe, before escaping) and was_cut says whether it differs. Nested values become JSON. Invalid JSON is one line with key ''.
		if(!is_string($detail_json) || $detail_json === '')
		{
			return array();
		}
		$max = max(1, (int)$max);
		$decoded = json_decode($detail_json, true);
		$pairs = (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) ? $decoded : array('' => $detail_json);
		$lines = array();
		foreach($pairs as $k => $v)
		{
			if(is_array($v) || is_object($v))
			{
				$v = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			}
			else if($v === true || $v === false)
			{
				$v = $v ? 'true' : 'false';
			}
			else if($v === null)
			{
				$v = '';
			}
			$full = (string)$v;
			$cut = pts_strings::char_length($full) > $max;
			$lines[] = array((string)$k, $full, $cut ? pts_strings::char_prefix($full, $max) : $full, $cut);
		}
		return $lines;
	}
}

?>
