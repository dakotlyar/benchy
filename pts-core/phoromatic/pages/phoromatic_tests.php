<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2015 - 2021, Phoronix Media
	Copyright (C) 2015 - 2021, Michael Larabel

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

// Tests: the server's native tests, from phoromatic_native_suites::offer() (the signed catalog tiers this account is served, and what its own systems report), read on every load.
// ?tests/<ns>/<name> is a native test's page when the account is offered that ref, else a PHP engine profile's. Every string from a catalog or a system is escaped here.
class phoromatic_tests implements pts_webui_interface
{
	const PLATFORMS = array('linux' => 'Linux', 'windows' => 'Windows', 'macos' => 'macOS');
	const LENGTHS = array('short' => 'Short', 'medium' => 'Medium', 'long' => 'Long');
	// a ref that can be a GLOB pattern: two plain segments
	const REF_PATTERN = '~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\z~';

	public static function page_title()
	{
		return 'Tests';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	public static function render_page_process($PATH)
	{
		$identifier_item = isset($PATH[1]) ? $PATH[0] . '/' . $PATH[1] : false;
		if($identifier_item === false)
		{
			$main = self::native_list(phoromatic_native_suites::offer($_SESSION['AccountID']));
		}
		else
		{
			$offer = phoromatic_native_suites::offer($_SESSION['AccountID']);
			// exactly a key of the offer, from exactly two segments
			$ref = rawurldecode($PATH[0]) . '/' . rawurldecode($PATH[1]);
			if(count($PATH) == 2 && (isset($offer['catalog'][$ref]) || isset($offer['reported'][$ref])))
			{
				$main = self::native_detail($offer, $ref);
			}
			else if(pts_test_profile::is_test_profile($identifier_item))
			{
				$main = self::classic_detail($identifier_item);
			}
			else
			{
				http_response_code(404);
				// the same words for a test that doesn't exist and one in a catalog this account doesn't have
				$main = '<div class="bx-card"><div class="bx-empty"><h1 class="bx-empty__title">Test not found</h1><p><a href="?tests">All tests</a></p></div></div>';
			}
		}

		echo phoromatic_webui_header_logged_in();
		echo phoromatic_webui_bare($main);
		echo phoromatic_webui_footer();
	}

	// ---- the list ----

	// The filters of this request. Each value is one of a fixed list (the catalog: the account's own tiers); anything else is ignored.
	protected static function filters($tiers)
	{
		$get = function($k, $allowed) { return isset($_GET[$k]) && is_string($_GET[$k]) && in_array($_GET[$k], $allowed, true) ? $_GET[$k] : ''; };
		$q = isset($_GET['q']) && is_string($_GET['q']) && preg_match('//u', $_GET['q']) ? trim(substr($_GET['q'], 0, 100)) : '';
		return array('q' => $q, 'cat' => $get('cat', array_keys(self::categories())), 'os' => $get('os', array_keys(self::PLATFORMS)), 'catalog' => $get('catalog', $tiers),
			'admin' => $get('admin', array('hide', 'only')), 'len' => $get('len', array_keys(self::LENGTHS)));
	}
	protected static function categories()
	{
		return phoromatic_native_taxonomy::$categories + array(phoromatic_native_taxonomy::OTHER => 'Other');
	}
	protected static function matches($row, $f)
	{
		if($f['cat'] !== '' && $row['cat'] !== $f['cat'] || $f['os'] !== '' && !in_array($f['os'], $row['platforms'], true) || $f['len'] !== '' && $row['len'] !== $f['len'] ||
			$f['catalog'] !== '' && $row['tier'] !== $f['catalog'] || $f['admin'] === 'hide' && $row['admin'] || $f['admin'] === 'only' && !$row['admin'])
		{
			return false;
		}
		foreach(preg_split('/\s+/', $f['q'], -1, PREG_SPLIT_NO_EMPTY) as $word)
		{
			if(stripos($row['title'] . "\n" . $row['ref'] . "\n" . $row['description'], $word) === false)
			{
				return false;
			}
		}
		return true;
	}
	// The address of the list with these filters; '?tests' with none
	protected static function url($f)
	{
		$url = '?tests';
		foreach($f as $k => $v)
		{
			if($v !== '')
			{
				$url .= '&' . $k . '=' . rawurlencode($v);
			}
		}
		return $url;
	}
	protected static function filter_row($f, $key, $legend, $choices)
	{
		$h = '<div class="bx-filterrow" role="group" aria-label="' . phoromatic_ui::h($legend) . '"><span class="bx-filterrow__label">' . phoromatic_ui::h($legend) . '</span>';
		foreach(array('' => 'All') + $choices as $value => $label)
		{
			$value = (string)$value;
			$h .= '<a class="bx-chip" href="' . phoromatic_ui::h(self::url(array_merge($f, array($key => $value)))) . '"' . ($f[$key] === $value ? ' aria-current="true"' : '') . '>' . phoromatic_ui::h($label) . '</a>';
		}
		return $h . '</div>';
	}
	// A row of the table for each test the account is offered: array(ref, title, description, cat, tier, platforms, len, admin, ...)
	protected static function catalog_rows($offer)
	{
		$rows = array();
		foreach($offer['catalog'] as $ref => $c)
		{
			$newest = $c['versions'][$c['order'][0]];
			$rows[] = array('ref' => (string)$ref, 'title' => $c['title'], 'description' => $c['description'], 'cat' => $c['cat'], 'tier' => $c['tier'], 'platforms' => $newest['platforms'],
				'len' => $c['len'], 'admin' => $c['admin'], 'free' => $c['free'], 'license' => $c['license'], 'version' => $c['order'][0], 'older' => count($c['order']) - 1);
		}
		return $rows;
	}
	protected static function reported_rows($offer)
	{
		$rows = array();
		foreach($offer['reported'] as $ref => $r)
		{
			$rows[] = array('ref' => (string)$ref, 'title' => $r['title'], 'description' => $r['description'], 'cat' => $r['cat'], 'tier' => null, 'platforms' => $r['platforms'],
				'len' => $r['len'], 'admin' => $r['admin'], 'systems' => $r['systems']);
		}
		return $rows;
	}
	protected static function sort_rows($rows)
	{
		$order = array_keys(self::categories());
		usort($rows, function($a, $b) use ($order) { return array_search($a['cat'], $order) <=> array_search($b['cat'], $order) ?: strcasecmp($a['title'], $b['title']); });
		return $rows;
	}
	// Refs from systems' hello messages are network input: each segment of the address is encoded. One that isn't <ns>/<name> has no page.
	protected static function link($ref, $title)
	{
		$parts = explode('/', $ref);
		return count($parts) == 2 ? '<a href="?tests/' . rawurlencode($parts[0]) . '/' . rawurlencode($parts[1]) . '">' . phoromatic_ui::h($title) . '</a>' : phoromatic_ui::h($title);
	}
	protected static function table($id, $rows, $reported, $grouped, $labels)
	{
		$h = function($t) { return phoromatic_ui::h($t); };
		$cats = self::categories();
		$out = '<div class="bx-table-wrap" role="region" aria-labelledby="' . $id . '" tabindex="0"><table class="bx-table bx-table--tests"><thead><tr><th>Test</th><th>Version</th><th>Platforms</th><th>Category</th><th>Licence</th><th>' .
			($reported ? 'Catalog</th><th>Reported by' : 'Catalog') . '</th><th>Run length</th></tr></thead><tbody>';
		$last = null;
		foreach($rows as $r)
		{
			if($grouped && $r['cat'] !== $last)
			{
				$last = $r['cat'];
				$out .= '<tr class="bx-table__group"><th colspan="' . ($reported ? 8 : 7) . '" scope="rowgroup">' . $h($cats[$last]) . '</th></tr>';
			}
			$out .= '<tr><td class="bx-testname">' . self::link($r['ref'], $r['title']) . '<div class="bx-muted bx-mono bx-testref">' . $h($r['ref']) . '</div>' .
				($r['admin'] ? phoromatic_ui::pill('warn', 'Needs administrator', true) : '') . '</td>' .
				'<td class="bx-nowrap">' . ($reported ? '<span class="bx-muted">&mdash;</span>' : $h($r['version']) . ($r['older'] > 0 ? ' <span class="bx-muted">+' . (int)$r['older'] . ' older</span>' : '')) . '</td>' .
				'<td>' . $h(phoromatic_native_suites::platform_text($r['platforms'])) . '</td><td>' . $h($cats[$r['cat']]) . '</td>' .
				'<td>' . ($reported || $r['license'] === '' ? '<span class="bx-muted">&mdash;</span>' : $h($r['license'])) . (!$reported && !$r['free'] ? ' ' . phoromatic_ui::pill('info', 'Non-free', true) : '') . '</td>' .
				($reported ? '<td>On the system</td><td class="bx-wrap">' . $h(implode(', ', $r['systems'])) . '</td>' : '<td class="bx-nowrap">' . $h($labels[$r['tier']]) . '</td>') .
				'<td>' . ($r['len'] === '' ? '<span class="bx-muted">&mdash;</span>' : $h(self::LENGTHS[$r['len']])) . '</td></tr>';
		}
		return $out . '</tbody></table></div>';
	}
	protected static function native_list($offer)
	{
		$h = function($t) { return phoromatic_ui::h($t); };
		$tiers = phoromatic_catalog::ready() ? phoromatic_catalog::tiers_for_account($_SESSION['AccountID']) : array();
		$labels = array();
		$tier_rows = empty($tiers) ? array() : phoromatic_catalog::tier_rows();
		foreach($tiers as $tier)
		{
			$labels[$tier] = phoromatic_catalog::label($tier, $tier_rows);
		}
		$f = self::filters($tiers);
		$filtered = implode('', $f) !== '';
		$keep = function($row) use ($f) { return self::matches($row, $f); };
		$all = self::catalog_rows($offer);
		$all_reported = self::reported_rows($offer);
		$rows = self::sort_rows(array_values(array_filter($all, $keep)));
		$reported = self::sort_rows(array_values(array_filter($all_reported, $keep)));

		$main = '<div class="bx-pagehead"><div><h1 class="bx-title">Tests</h1><p class="bx-lede">The tests Benchy\'s own engine runs, from the signed catalog and from your systems.</p></div>';
		if(!PHOROMATIC_USER_IS_VIEWER)
		{
			$main .= '<div class="bx-actions"><a class="bx-btn" href="?build_suite">Build a suite</a><a class="bx-btn bx-btn--primary" href="?benchmark">Run a benchmark</a></div>';
		}
		$main .= '</div>';

		if(!empty($all) || !empty($all_reported))
		{
			$hidden = '';
			foreach($f as $k => $v)
			{
				if($k !== 'q' && $v !== '')
				{
					$hidden .= '<input type="hidden" name="' . $k . '" value="' . $h($v) . '" />';
				}
			}
			$main .= '<details class="bx-card bx-testfilters"' . ($filtered ? ' open="open"' : '') . '><summary>Filter and search</summary>' .
				'<form class="bx-searchrow" method="get" action="?" role="search"><input type="hidden" name="tests" value="" />' . $hidden .
				'<label class="bx-vh" for="tq">Search tests</label><input type="search" id="tq" name="q" maxlength="100" value="' . $h($f['q']) . '" placeholder="Name, identifier or what it measures" /><input type="submit" class="bx-btn" value="Search" /></form>' .
				self::filter_row($f, 'cat', 'Category', self::categories()) .
				self::filter_row($f, 'os', 'Platform', self::PLATFORMS) .
				(count($labels) > 1 ? self::filter_row($f, 'catalog', 'Catalog', $labels) : '') .
				self::filter_row($f, 'admin', 'Administrator', array('hide' => 'Not needed', 'only' => 'Needed')) .
				self::filter_row($f, 'len', 'Run length', self::LENGTHS) .
				($filtered ? '<p><a href="?tests">Clear filters</a></p>' : '') . '</details>';
		}

		if(!$offer['has_catalog'])
		{
			$main .= '<div class="bx-card"><div class="bx-empty"><h2 class="bx-empty__title">No test catalog is imported on this server yet</h2><p>' .
				(phoromatic_auth::is_server_admin() ? 'Import one in <a href="?server_catalog">Server settings, Test catalog</a>.' : 'Ask your server administrator.') . '</p></div></div>';
		}
		if($filtered && empty($rows) && empty($reported))
		{
			$main .= '<div class="bx-card"><div class="bx-empty"><h2 class="bx-empty__title">No tests match</h2><p><a href="?tests">Clear filters</a></p></div></div>';
		}
		else if($offer['has_catalog'] && empty($all))
		{
			$main .= '<div class="bx-card"><div class="bx-empty"><p>The catalog on this server offers no tests.</p></div></div>';
		}
		if(!empty($rows))
		{
			$main .= '<section class="bx-group" aria-labelledby="t-catalog-h"><h2 class="bx-h2" id="t-catalog-h">Catalog tests <span class="bx-count">' . count($rows) . '</span></h2><div class="bx-card bx-card--flush">' .
				self::table('t-catalog-h', $rows, false, !$filtered, $labels) . '</div></section>';
		}
		if(!empty($reported))
		{
			$main .= '<section class="bx-group" aria-labelledby="t-reported-h"><h2 class="bx-h2" id="t-reported-h">Reported by your systems <span class="bx-count">' . count($reported) . '</span></h2><div class="bx-card bx-card--flush">' .
				self::table('t-reported-h', $reported, true, !$filtered, $labels) . '</div></section>';
		}
		// always: the PHP engine's profiles stay reachable (old results link into them)
		return $main . '<p class="bx-muted"><a href="?tests_classic">Classic (PHP) tests</a></p>';
	}

	// ---- one test ----

	// The options a test declares, as a list in words. They come from a manifest or a system's report: every part is checked and escaped.
	protected static function options_list($options)
	{
		$text = function($v) { return is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : phoromatic_catalog_sched::clean((string)$v, 100)) : ''; };
		$items = '';
		foreach(is_array($options) ? $options : array() as $o)
		{
			if(!is_array($o) || !isset($o['key']))
			{
				continue;
			}
			$choices = array();
			foreach(isset($o['choices']) && is_array($o['choices']) ? $o['choices'] : array() as $c)
			{
				$choices[] = $text(is_array($c) ? (isset($c['label']) ? $c['label'] : (isset($c['key']) ? $c['key'] : '')) : $c);
			}
			$default = isset($o['default']) ? $text($o['default']) : '';
			$items .= '<li><strong>' . phoromatic_ui::h($text(isset($o['label']) ? $o['label'] : $o['key'])) . '</strong> <span class="bx-mono">' . phoromatic_ui::h($text($o['key'])) . '</span>' .
				($default !== '' ? ' &middot; default ' . phoromatic_ui::h($default) : '') . (!empty($choices) ? ' &middot; ' . phoromatic_ui::h(implode(', ', $choices)) : '') . '</li>';
		}
		return $items === '' ? '<p class="bx-muted">No options.</p>' : '<ul>' . $items . '</ul>';
	}
	protected static function native_detail($offer, $ref)
	{
		$h = function($t) { return phoromatic_ui::h($t); };
		$cats = self::categories();
		$c = isset($offer['catalog'][$ref]) ? $offer['catalog'][$ref] : null;
		$t = $c !== null ? $c : $offer['reported'][$ref];
		$main = '<p><a href="?tests">&larr; All tests</a></p><div class="bx-pagehead"><div><h1 class="bx-title">' . $h($t['title']) . '</h1><p class="bx-lede bx-mono">' . $h($ref) . '</p></div></div>';
		$facts = array('Catalog' => $h($c !== null ? phoromatic_catalog::label($c['tier']) : 'On the system'), 'Category' => $h($cats[$t['cat']]));
		if(!empty($t['tags']))
		{
			$facts['Tags'] = $h(phoromatic_native_taxonomy::tag_text($t['tags']));
		}
		if($t['len'] !== '')
		{
			$facts['Run length'] = $h(self::LENGTHS[$t['len']]);
		}
		if($c !== null)
		{
			$facts['Licence'] = ($c['license'] === '' ? '<span class="bx-muted">&mdash;</span>' : $h($c['license'])) . ($c['free'] ? '' : ' ' . phoromatic_ui::pill('info', 'Non-free', true));
		}
		else
		{
			$facts['Platforms'] = $h(phoromatic_native_suites::platform_text($t['platforms']));
			$facts['Reported by'] = $h(implode(', ', $t['systems']));
		}
		if($t['admin'])
		{
			$install = $c !== null ? $c['versions'][$c['order'][0]]['install'] : null;
			$facts['Rights'] = phoromatic_ui::pill('warn', 'Needs administrator', true) . ($install !== null ? ' installs ' . $h($install) . ' for all users' : '');
		}
		$main .= '<div class="bx-card">' . ($t['description'] !== '' ? '<p>' . $h($t['description']) . '</p>' : '') . '<dl class="bx-facts">';
		foreach($facts as $k => $v)
		{
			$main .= '<dt>' . $k . '</dt><dd>' . $v . '</dd>';
		}
		$main .= '</dl></div>';
		if($c !== null)
		{
			foreach($c['order'] as $version)
			{
				$v = $c['versions'][$version];
				$main .= '<section class="bx-card"><h2 class="bx-h2">Version ' . $h($version) . '</h2><p class="bx-muted">' . $h(phoromatic_native_suites::platform_text($v['platforms'])) .
					($v['min_engine'] !== '' ? ' &middot; engine ' . $h($v['min_engine']) . ' or later' : '') . ($v['license'] !== '' ? ' &middot; ' . $h($v['license']) : '') . '</p>' . self::options_list($v['options']) . '</section>';
			}
		}
		else
		{
			$main .= '<section class="bx-card"><h2 class="bx-h2">Options</h2>' . self::options_list($t['options']) . '</section>';
		}
		return $main . self::recent_results($ref, $t['title']);
	}
	// A native result files its test as <ref>-<version> (phoromatic_native_result), so this account's results with this test are those rows
	protected static function recent_results($ref, $title)
	{
		if(!preg_match(self::REF_PATTERN, $ref))
		{
			return '';
		}
		$stmt = phoromatic_server::$db->prepare('SELECT Title, PPRID FROM phoromatic_results WHERE AccountID = :account_id AND UploadID IN (SELECT DISTINCT UploadID FROM phoromatic_results_results WHERE AccountID = :account_id AND TestProfile GLOB :tp AND TestProfile NOT GLOB :other) ORDER BY UploadTime DESC LIMIT 30');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$stmt->bindValue(':tp', $ref . '-[0-9]*');
		$stmt->bindValue(':other', $ref . '-*-*'); // another test whose name goes on where this one ends ("x" and "x-7zip")
		$result = $stmt->execute();
		$recent = '';
		while($result && $row = $result->fetchArray())
		{
			$recent .= '<li><a href="/?result/' . phoromatic_ui::h($row['PPRID']) . '">' . phoromatic_task_html($row['Title']) . '</a></li>';
		}
		return '<section class="bx-card" aria-labelledby="tp-recent-h"><h2 class="bx-h2" id="tp-recent-h">Recent results with this test</h2>' .
			($recent === '' ? '<div class="bx-empty"><p>No results with ' . phoromatic_ui::h($title) . ' yet.</p></div>' : '<ul class="bx-linklist">' . $recent . '</ul>') . '</section>';
	}

	// ---- a PHP engine profile ----

	protected static function classic_detail($identifier_item)
	{
		$main = null;
		$h = function($t) { return phoromatic_ui::h($t); };
		$tp = new pts_test_profile($identifier_item);
		$tp_identifier = $tp->get_identifier(false);
		$main .= pts_web_embed::test_profile_overview($tp, true);
		$main .= '<section class="bx-card" aria-labelledby="tp-recent-h"><h2 class="bx-h2" id="tp-recent-h">Recent results with this test</h2>';
		$stmt = phoromatic_server::$db->prepare('SELECT Title, PPRID FROM phoromatic_results WHERE AccountID = :account_id AND UploadID IN (SELECT DISTINCT UploadID FROM phoromatic_results_results WHERE AccountID = :account_id AND TestProfile LIKE :tp) ORDER BY UploadTime DESC LIMIT 30');
		$stmt->bindValue(':account_id', $_SESSION['AccountID']);
		$stmt->bindValue(':tp', $tp_identifier . '%');
		$result = $stmt->execute();
		$recent_result_count = 0;
		$recent = '';
		while($result && $row = $result->fetchArray())
		{
			$recent_result_count++;
			$recent .= '<li><a href="/?result/' . $h($row['PPRID']) . '">' . phoromatic_task_html($row['Title']) . '</a></li>';
		}

		if($recent_result_count == 0)
		{
			$main .= '<div class="bx-empty"><p>No results found on this Phoromatic Server for the ' . $h($tp->get_title()) . ' test profile.</p></div>';
		}
		else
		{
			$main .= '<ul class="bx-linklist">' . $recent . '</ul>';
		}
		$main .= '</section>';
		return $main;
	}
}

?>
