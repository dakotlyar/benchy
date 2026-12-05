<?php

/*
	Benchy
	phoromatic_catalog_web.php: the signed test catalog on the web (E4.4 C5, server design 8.1 and 3.5): the "Test catalog" page of server
	administrators (?server_catalog) and the same section on ?admin_config for the root login. The upload goes through
	phoromatic_catalog_import::run() like the command line does (via "web"); the page only reads what the C2 accessors hold.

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

class phoromatic_catalog_web
{
	const NAMES = array('public' => 'Free', 'private' => 'Non-free');
	const EVENTS = 20;

	protected static function h($text)
	{
		return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
	protected static function note($text, $bad = false)
	{
		return '<p' . ($bad ? ' class="bx-bad"' : '') . '><strong>' . self::h($text) . '</strong></p>';
	}

	// ---- the upload ----

	// The text of a POST to this page, or ''. Everything the import itself refuses ends up in the audit (via web); the problems before it (no file, a file
	// PHP dropped) never reached the verifier and say so here.
	// The "Signed by" cell. The key table also holds the standby generation, which is not current until a recovery moves to it, so the
	// text says only which generation signed the release and whether the server has retired it.
	public static function signed_by($generation, $retired_below)
	{
		return 'key generation ' . (int)$generation . ((int)$generation < (int)$retired_below ? ' (retired)' : '');
	}

	public static function process_post()
	{
		if(!phoromatic_auth::is_server_admin() || $_SERVER['REQUEST_METHOD'] !== 'POST')
		{
			return '';
		}
		$limit = phoromatic_private_repo_web::ini_bytes(ini_get('post_max_size'));
		if(empty($_POST) && empty($_FILES) && !empty($_SERVER['CONTENT_LENGTH']) && isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'multipart/form-data') === 0 && $limit > 0 && (int)$_SERVER['CONTENT_LENGTH'] > $limit)
		{
			// PHP throws away a request over post_max_size, token included
			return self::note('That file is larger than this page accepts (' . ini_get('post_max_size') . '). Nothing was changed. Use the command on this page, on the server.', true);
		}
		if(isset($_POST['engine_import']))
		{
			phoromatic_engine_web::process_post();
			return '';
		}
		if(isset($_POST['components_import']))
		{
			phoromatic_component_web::process_post();
			return '';
		}
		if(isset($_POST['catalog_grants']))
		{
			return self::process_grants();
		}
		if(!isset($_POST['catalog_import']))
		{
			return '';
		}
		if(!phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
		{
			return self::note('The form expired or was not submitted from this site; nothing was changed. Please try again.', true);
		}
		$f = isset($_FILES['catalog_bundle']) && is_array($_FILES['catalog_bundle']) ? $_FILES['catalog_bundle'] : null;
		if($f === null || !isset($f['error'], $f['tmp_name']) || is_array($f['error']) || !is_string($f['tmp_name']) || $f['error'] === UPLOAD_ERR_NO_FILE)
		{
			return self::note('Choose a catalog bundle (a .zip file) to import.', true);
		}
		if($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE)
		{
			return self::note('That file is larger than this page accepts (' . ini_get('upload_max_filesize') . '). Nothing was changed. Use the command on this page, on the server.', true);
		}
		if($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']))
		{
			return self::note('The file did not arrive whole. Nothing was changed. Please try again.', true);
		}
		list($account, $type, $actor, $detail) = phoromatic_auth::audit_actor();
		$detail = $type === 'root' ? $detail : $detail . ', account ' . $account;
		try
		{
			return self::note(phoromatic_catalog_status::import_text(phoromatic_catalog_import::run($f['tmp_name'], 'web', $type, $actor, $detail, $type === 'root' ? null : $account)));
		}
		catch(phoromatic_catalog_refusal $e)
		{
			return self::note('Refused (' . $e->reason . '): ' . $e->getMessage() . ' Nothing was changed.', true);
		}
	}

	// The grant grid's form (named catalogs, NC3): only a server administrator reaches it, with the page's token. The grid says which accounts and catalogs it showed, so
	// a catalog imported or an account made while the page was open is left as it is.
	protected static function process_grants()
	{
		if(!phoromatic_private_repo_web::origin_ok() || !verify_submission_token())
		{
			return self::note('The form expired or was not submitted from this site; nothing was changed. Please try again.', true);
		}
		$list = function($key)
		{
			return isset($_POST[$key]) && is_string($_POST[$key]) && $_POST[$key] !== '' ? array_slice(explode(',', $_POST[$key]), 0, 5000) : array();
		};
		$want = array();
		if(isset($_POST['grant']) && is_array($_POST['grant']))
		{
			foreach($_POST['grant'] as $account => $catalogs)
			{
				if(is_array($catalogs))
				{
					foreach($catalogs as $catalog => $on)
					{
						$want[(string)$account][(string)$catalog] = true;
					}
				}
			}
		}
		list($account, $type, $actor, $detail) = phoromatic_auth::audit_actor();
		$detail = $type === 'root' ? $detail : $detail . ', account ' . $account;
		list($changed, $why) = phoromatic_catalog_grants::apply($want, $list('grid_accounts'), $list('grid_catalogs'), $type, $actor, $detail);
		if($why !== null)
		{
			return self::note($why, true);
		}
		return self::note($changed == 0 ? 'Nothing changed.' : 'Saved. ' . $changed . ' change' . ($changed == 1 ? '' : 's') . '. Agents pick it up the next time they check in.');
	}
	// The tiers the page lists: Free and Non-free always, then any other catalog the server holds
	protected static function listed($rows)
	{
		return phoromatic_catalog::order_tiers(array_values(array_unique(array_merge(array_keys(self::NAMES), array_keys($rows)))));
	}
	// The grid of which account has which catalog. Free is on for everyone and can't be turned off; a catalog that was just imported is off for every account until it is turned on here.
	protected static function render_grants($rows, $page)
	{
		if(!phoromatic_catalog::grants_ready())
		{
			return '<h3 class="bx-h3">Who gets which catalog</h3>' . self::note('Update the database first: restart the server once on this version, then this grid appears.', true);
		}
		$have = phoromatic_catalog_grants::all();
		if($have === false)
		{
			// (never draw boxes from a failed read: a save would turn every empty one into a revocation)
			return '<h3 class="bx-h3">Who gets which catalog</h3>' . self::note('The grants could not be read, so the grid is not shown. Nothing was changed. Reload the page; if this stays, check the server log.', true);
		}
		$catalogs = phoromatic_catalog_grants::catalogs();
		$accounts = phoromatic_catalog_grants::accounts();
		$out = '<h3 class="bx-h3">Who gets which catalog</h3><p>Every account gets the Free catalog. Any other catalog is only seen by the accounts you turn it on for. A catalog you import later starts out off for every account. Turning one off stops that account from picking its tests for new schedules, and a schedule that already has one of its tests is held and shows why. Machines keep the tests they already have.</p>';
		if(empty($accounts))
		{
			return $out . '<p>There are no accounts yet.</p>';
		}
		$out .= '<form action="?' . self::h($page) . '" method="post">' . write_token_in_form() . '<input type="hidden" name="catalog_grants" value="1" />' .
			'<input type="hidden" name="grid_accounts" value="' . self::h(implode(',', array_keys($accounts))) . '" /><input type="hidden" name="grid_catalogs" value="' . self::h(implode(',', $catalogs)) . '" />' .
			'<div class="bx-table-wrap" role="region" aria-label="Who gets which catalog" tabindex="0"><table class="bx-table"><tr><th>Account</th><th>' . self::h(phoromatic_catalog::label('public')) . '</th>';
		foreach($catalogs as $c)
		{
			$out .= '<th>' . self::h(phoromatic_catalog::label($c, $rows)) . (self::unlisted_name($c) ? '<br /><small>' . self::h($c) . '</small>' : '') . '</th>';
		}
		$out .= '</tr>';
		foreach($accounts as $id => $name)
		{
			$out .= '<tr><td>' . self::h($name) . '</td><td><input type="checkbox" checked="checked" disabled="disabled" title="Every account gets this one" /></td>';
			foreach($catalogs as $c)
			{
				$out .= '<td><input type="checkbox" name="grant[' . self::h($id) . '][' . self::h($c) . ']" value="1"' . (!empty($have[$id][$c]) ? ' checked="checked"' : '') . ' /></td>';
			}
			$out .= '</tr>';
		}
		return $out . '</table></div><p><input type="submit" value="Save" /></p></form>';
	}
	// True when a catalog is shown by a title that isn't its name, so the grid prints the name too
	protected static function unlisted_name($tier)
	{
		return $tier !== 'private' && phoromatic_catalog::label($tier) !== $tier;
	}

	// ---- the section ----

	// $page is the ?page the form posts back to (server_catalog, or admin_config for the root login); $message is what process_post() returned
	public static function render_section($page, $message = '', $with_head = true)
	{
		if(!phoromatic_auth::is_server_admin())
		{
			return '';
		}
		// $with_head = false on the Test catalog page, whose own heading says it (the anchor stays for links)
		$out = ($with_head ? '<hr /><h2 id="test-catalog">Test catalog</h2>' : '<span id="test-catalog"></span>') . '
<p>These signed tests are kept on this server. Agents fetch them from here and check the publisher\'s signature themselves, so this server can\'t change them. Every account gets the Free catalog; the grid below turns the others on for the accounts you choose.</p>';
		if(!phoromatic_catalog::ready())
		{
			return $out . self::note('The catalog is not set up on this server yet. Restart the server once on this version.', true);
		}
		$out .= phoromatic_catalog::notices_html() . $message;
		$state = phoromatic_catalog::state_row();
		$rows = phoromatic_catalog::tier_rows();
		try
		{
			$trust = phoromatic_catalog_keys::load();
		}
		catch(phoromatic_catalog_refusal $e)
		{
			$trust = null;
		}
		$out .= '<div class="bx-table-wrap" role="region" aria-label="Catalogs" tabindex="0"><table class="bx-table"><tr><th>Catalog</th><th>Status</th><th>Release</th><th>Signed by</th><th>Issued</th><th>Tests</th><th>Suites</th><th>Withdrawn</th></tr>';
		foreach(self::listed($rows) as $tier)
		{
			$name = self::h(phoromatic_catalog::label($tier, $rows));
			if(!isset($rows[$tier]))
			{
				$out .= '<tr><td>' . $name . '</td><td>Not imported</td><td colspan="6"></td></tr>';
				continue;
			}
			$r = $rows[$tier];
			$s = phoromatic_catalog::tier_status($tier, $trust, $rows, (int)$state['RetiredBelow']);
			$why = array('denied_key' => 'Not served: its key is no longer trusted', 'retired_key' => 'Not served: its key is retired', 'file_missing' => 'Not served: its file is missing or damaged', 'key_table' => 'Not served: the key table is damaged');
			$out .= '<tr><td>' . $name . '</td><td>' . ($s['served'] ? 'Served' : '<span class="bx-bad">' . self::h($why[$s['why']]) . '</span>') . '</td><td>generation ' . (int)$r['Generation'] . ', ' . (int)$r['Sequence'] .
				'</td><td>' . self::signed_by((int)$r['Generation'], (int)$state['RetiredBelow']) . '</td><td>' . self::h(substr($r['Issued'], 0, 10)) . '</td><td>' . (int)$r['TestCount'] . '</td><td>' . (int)$r['SuiteCount'] . '</td><td>' . (int)$r['RevokedCount'] . '</td></tr>';
		}
		$out .= '</table></div><p>Retired keys: ' . ((int)$state['RetiredBelow'] > 1 ? 'generations below ' . (int)$state['RetiredBelow'] : 'none') . '</p>';

		$limit = ini_get('post_max_size');
		$out .= '<form action="?' . self::h($page) . '" method="post" enctype="multipart/form-data">' . write_token_in_form() . '<input type="hidden" name="catalog_import" value="1" />
<p><strong>Import a catalog bundle</strong> <input type="file" name="catalog_bundle" accept=".zip" /> <input type="submit" value="Import" /></p>
<p>A bundle is one catalog: Free, Non-free, or a named one such as gaming. A new named catalog is off for every account until you turn it on in the grid.</p>
<p>Bigger than this page accepts (' . self::h($limit) . ')? On the server, run: <code>' . self::h(phoromatic_tls::as_service_user('benchy server-catalog-import /path/to/bundle.zip')) . '</code></p></form>';

		$out .= self::render_grants($rows, $page);

		foreach(self::listed($rows) as $tier)
		{
			$name = self::h(phoromatic_catalog::label($tier, $rows));
			$out .= '<h3 class="bx-h3">' . $name . ' tests</h3>';
			$entries = isset($rows[$tier]) ? phoromatic_catalog::entries($tier, 'test') : array();
			if(empty($entries))
			{
				$out .= '<p>None.</p>';
				continue;
			}
			$out .= '<div class="bx-table-wrap" role="region" aria-label="' . $name . ' tests" tabindex="0"><table class="bx-table"><tr><th>Test</th><th>Version</th><th>Platforms</th><th>Notes</th></tr>';
			foreach($entries as $e)
			{
				$platforms = json_decode((string)$e['Platforms'], true);
				$notes = array();
				if($e['MachineInstall'] !== null && $e['MachineInstall'] !== '')
				{
					$notes[] = 'Installs ' . phoromatic_catalog_sched::clean($e['MachineInstall'], 80) . ' for all users';
				}
				if((int)$e['ElevatedRun'] == 1)
				{
					$notes[] = 'Runs as administrator (runs on systems set up for administrator tests; see each system\'s page)';
				}
				$out .= '<tr><td>' . self::h(phoromatic_catalog_sched::clean($e['ID'])) . '</td><td>' . self::h(phoromatic_catalog_sched::clean($e['Version'], 40)) . '</td><td>' .
					self::h(is_array($platforms) ? implode(', ', array_map(function($p) { return phoromatic_catalog_sched::clean($p, 40); }, $platforms)) : '') . '</td><td>' . self::h(implode('; ', $notes)) . '</td></tr>';
			}
			$out .= '</table></div>';
		}
		$suites = array();
		foreach(self::listed($rows) as $tier)
		{
			foreach(isset($rows[$tier]) ? phoromatic_catalog::entries($tier, 'suite') : array() as $e)
			{
				$suites[] = self::h(phoromatic_catalog_sched::clean($e['ID'])) . ' ' . self::h(phoromatic_catalog_sched::clean($e['Version'], 40)) . ' (' . self::h(self::lower_label($tier, $rows)) . ')';
			}
		}
		if(!empty($suites))
		{
			$out .= '<h3 class="bx-h3">Suites</h3><p>' . implode('<br />', $suites) . '</p>';
		}
		$withdrawn = array();
		foreach(self::listed($rows) as $tier)
		{
			foreach(isset($rows[$tier]) ? phoromatic_catalog::revoked($tier) : array() as $v)
			{
				$withdrawn[] = self::h(str_replace('@', ' ', phoromatic_catalog_sched::clean($v['Ref']))) . ' (' . self::h(self::lower_label($tier, $rows)) . '): ' . self::h(phoromatic_catalog_sched::clean($v['Reason']));
			}
		}
		$out .= '<h3 class="bx-h3">Withdrawn</h3>' . (empty($withdrawn) ? '<p>None.</p>' : '<p>' . implode('<br />', $withdrawn) . '</p>');
		$out .= '<h3 class="bx-h3">Recent catalog events</h3>';
		$events = array();
		foreach(phoromatic_server_audit::catalog_rows(self::EVENTS) as $row)
		{
			$events[] = '<tr><td>' . self::h($row['EventTime']) . '</td><td>' . self::h(self::event_text($row)) . '</td></tr>';
		}
		return $out . (empty($events) ? '<p>None yet.</p>' : '<div class="bx-table-wrap" role="region" aria-label="Recent catalog events" tabindex="0"><table class="bx-table">' . implode('', $events) . '</table></div>') . '<p>Everything is in the <a href="?server_audit">server audit</a>.</p>' . phoromatic_store_status::lines_html() . phoromatic_engine_web::render_section($page) . phoromatic_component_web::render_section($page);
	}
	// "free" and "non-free" in running text; another catalog by its title as signed
	protected static function lower_label($tier, $rows)
	{
		return $tier === 'public' || $tier === 'private' ? strtolower(phoromatic_catalog::label($tier)) : phoromatic_catalog::label($tier, $rows);
	}
	// One audit row in words
	public static function event_text($row)
	{
		$d = json_decode((string)$row['Detail'], true);
		$d = is_array($d) ? $d : array();
		$via = isset($d['via']) ? (string)$d['via'] : '';
		$who = $row['ActorType'] === 'root' ? 'the root login' : ($row['ActorType'] === 'system' ? ($via === 'package' ? 'the bundle that came with Benchy' : 'the server') : (string)$row['Actor']);
		$who .= $via !== '' && $via !== 'package' ? ' (' . $via . ')' : '';
		$rows = phoromatic_catalog::tier_rows();
		$tier = phoromatic_catalog::valid_name((string)$row['SubjectID']) ? self::lower_label($row['SubjectID'], $rows) : '';
		if($row['Action'] === 'catalog_grant_changed')
		{
			return $who . ' turned the ' . ($tier !== '' ? $tier : 'a') . ' catalog ' . (!empty($d['granted']) ? 'on' : 'off') . ' for ' . (isset($row['SubjectLabel']) && $row['SubjectLabel'] !== '' ? $row['SubjectLabel'] : 'an account');
		}
		if($row['Action'] === 'catalog_import_refused')
		{
			return $who . ' tried to import ' . ($tier !== '' ? 'the ' . $tier . ' catalog' : 'a bundle') . ' and was refused (' . (isset($d['reason']) ? $d['reason'] : 'unknown') . '): ' . (isset($d['message']) ? $d['message'] : '');
		}
		$pair = 'generation ' . (isset($d['generation']) ? (int)$d['generation'] : '?') . ' sequence ' . (isset($d['sequence']) ? (int)$d['sequence'] : '?');
		if(!empty($d['unchanged']))
		{
			$fixed = (isset($d['restored']['index']) ? (int)$d['restored']['index'] : 0) + (isset($d['restored']['packs']) ? (int)$d['restored']['packs'] : 0);
			return $who . ' imported the ' . $tier . ' catalog again, ' . $pair . ': ' . ($fixed > 0 ? 'missing files were put back' : 'nothing changed');
		}
		$from = isset($d['from']) && is_array($d['from']) && count($d['from']) == 2 ? ' (was ' . (int)$d['from'][0] . ' ' . (int)$d['from'][1] . ')' : '';
		$n = isset($d['tests_added']) ? (int)$d['tests_added'] : 0;
		$w = isset($d['revoked_added']) ? (int)$d['revoked_added'] : 0;
		return $who . ' imported the ' . $tier . ' catalog, ' . $pair . $from . ': ' . $n . ' test' . ($n == 1 ? '' : 's') . ' added, ' . $w . ' withdrawn';
	}
}

?>
