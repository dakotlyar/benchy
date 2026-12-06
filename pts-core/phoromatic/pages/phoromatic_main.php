<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2008 - 2015, Phoronix Media
	Copyright (C) 2008 - 2015, Michael Larabel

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

class phoromatic_main implements pts_webui_interface
{
	public static function page_title()
	{
		return 'Main';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	// The pill text of a system: the task text itself for "other" (stored already escaped), the fixed or computed label otherwise (plain text)
	protected static function status_html($st)
	{
		return $st['state'] === 'other' ? phoromatic_task_html($st['label']) : phoromatic_ui::h($st['label']);
	}
	protected static function status_cell($st)
	{
		$html = phoromatic_ui::pill($st['tone'], self::status_html($st), false, $st['state'] === 'other');
		foreach($st['flags'] as $f)
		{
			$html .= ' ' . phoromatic_ui::pill($f['tone'], phoromatic_ui::h($f['label']), true);
		}
		return $html;
	}
	protected static function systems_row($row, $st)
	{
		$id = phoromatic_ui::h($row['SystemID']);
		$pending = (int)$row['State'] === 0;
		$os = '';
		foreach(pts_result_file_analyzer::system_component_string_to_array((string)$row['Software'], array('OS')) as $c)
		{
			$os = ($x = stripos($c, ' (')) !== false ? substr($c, 0, $x) : $c;
		}
		$html = '<tr><td class="bx-trunc"><a href="?systems/' . $id . ($pending ? '/edit' : '') . '"><strong>' . phoromatic_ui::h($row['Title']) . '</strong></a>' . ($os !== '' ? '<br /><span class="bx-muted">' . phoromatic_ui::h($os) . '</span>' : '') . '</td>';
		$html .= '<td>' . self::status_cell($st) . '</td><td>';
		if($pending)
		{
			if(isset($row['AdoptionCandidate']) && $row['AdoptionCandidate'] !== null && $row['AdoptionCandidate'] !== '')
			{
				$html .= phoromatic_ui::h($st['label']) . '<br />' . phoromatic_system_admin::adoption_buttons($row['SystemID'], $row['NetworkMAC'], $row['CandidateTitle'], isset($row['CandidateLastCommunication']) ? $row['CandidateLastCommunication'] : null);
			}
		}
		else
		{
			$html .= $st['state'] === 'other' ? '' : phoromatic_task_html($row['CurrentTask']);
			if(!empty($row['CurrentProcessSchedule']) && (int)$row['CurrentProcessSchedule'] > 0)
			{
				$html .= '<br /><a href="?schedules/' . (int)$row['CurrentProcessSchedule'] . '">' . phoromatic_task_html(phoromatic_server::schedule_id_to_name((int)$row['CurrentProcessSchedule'])) . '</a><br />';
			}
			else if(!empty($row['CurrentProcessTicket']) && (int)$row['CurrentProcessTicket'] > 0)
			{
				$html .= '<br /><a href="/?benchmark/' . (int)$row['CurrentProcessTicket'] . '/&amp;view_log=' . $id . '">' . phoromatic_task_html(phoromatic_server::ticket_id_to_name((int)$row['CurrentProcessTicket'])) . '</a><br />';
			}
		}
		$html .= '</td><td>' . phoromatic_ui::age($st['age_seconds'], $st['late']) . '</td>';
		$html .= '<td class="bx-mono">' . phoromatic_ui::h(isset($row['ClientVersion']) ? $row['ClientVersion'] : '') . '</td></tr>';
		return $html;
	}
	protected static function steps_html()
	{
		return '<ol class="bx-steps">
			<li>Connect/sync Benchy client systems (the systems to be benchmarked) to this account. In the simplest form, you just need to run the following command on the test systems: <strong>benchy phoromatic.connect ' . phoromatic_ui::h(phoromatic_web_socket_server_addr()) . '</strong>. For more information view the instructions on the <a href="?systems">systems page</a>.</li>
			<li>Configure your <a href="?settings">account settings</a>.</li>
			<li><a href="?schedules">Create a test schedule</a>. A schedule is for running test(s) on selected system(s) on a routine, timed basis or whenever a custom trigger is passed to the Phoromatic server. A test schedule could be for running benchmarks on a daily basis, whenever a new Git commit is applied to a code-base, or other events occurred. You can also enrich the potential by adding pre/post-test hooks for ensuring the system is set to a proper state for benchmarking. Alternatively, you can <a href="?benchmark">create a benchmark ticket</a> for one-time testing on one or more systems.</li>
			<li>View the automatically generated <a href="?results">test results</a>.</li></ol>';
	}
	public static function render_page_process($PATH)
	{
		echo phoromatic_webui_header_logged_in();
		$account = $_SESSION['AccountID'];
		$now = time();
		$data = phoromatic_status::main($account, $now);
		$c = $data['band']['counts'];
		$notes = $data['notes'];
		$empty = $data['systems_total'] === 0;
		$group_name = phoromatic_server::account_id_to_group_name($account);

		$out = phoromatic_server_notice::render();
		$acceptance = phoromatic_native_admin::acceptance_notice($account);
		if($acceptance !== '')
		{
			$out .= phoromatic_ui::message('warn', '<strong>' . phoromatic_ui::h(strip_tags(substr($acceptance, 0, strpos($acceptance, '</strong>')))) . '</strong> <a href="?systems">See the systems list</a>.', '', null, false);
		}
		if(phoromatic_catalog::ready() && ($withdrawn = phoromatic_native_admin::withdrawn_notice($account)) !== null)
		{
			$out .= phoromatic_ui::message('warn', '<strong>' . phoromatic_ui::h($withdrawn[0]) . '</strong> <a href="' . phoromatic_ui::h($withdrawn[1]) . '">See the list</a>.', '', null, false);
		}

		$actions = '';
		if(!PHOROMATIC_USER_IS_VIEWER)
		{
			$actions = '<div class="bx-actions">' . ($empty ? '' : '<a class="bx-btn" href="?benchmark">Run a benchmark</a>') . '<a class="bx-btn bx-btn--primary" href="?sched">New schedule</a></div>';
		}
		$lede = $empty ? 'Welcome' . ($group_name ? ' to ' . phoromatic_ui::h($group_name) : '') . '. Nothing has checked in yet.' : 'What your systems are doing right now. <time datetime="' . date('Y-m-d\TH:i:s', $now) . '">As of ' . date('H:i', $now) . '</time>.';
		$out .= '<div class="bx-pagehead"><div><h1 class="bx-title">Main</h1><p class="bx-lede" id="bx-lede">' . $lede . '</p></div>' . $actions . '</div>';
		$out .= '<p class="bx-refresh" id="bx-refresh-opt" hidden="hidden"><label class="bx-check"><input type="checkbox" id="bx-refresh" data-page="main" data-default="off" /> Auto-refresh every 60 s</label></p>';

		$hold = $data['band']['benches_on_hold'];
		$att_note = $notes['attention'];
		if($hold > 0)
		{
			$att_note = ($att_note === null ? '' : $att_note . ' · ') . '+ ' . $hold . ($hold === 1 ? ' bench' : ' benches') . ' on hold';
		}
		$out .= '<section class="bx-band" aria-label="Main summary">';
		$out .= phoromatic_ui::stat('info', 'Running', $c['running'], $empty ? 'Nothing running' : ($notes['running'] === null ? ($c['running'] > 0 ? null : 'Nothing running') : $notes['running']), '?systems#st-running');
		$out .= phoromatic_ui::stat('good', 'Idle', $c['idle'], $empty ? 'No systems yet' : $notes['idle'], '?systems#st-idle');
		$out .= phoromatic_ui::stat($c['attention'] > 0 || $hold > 0 ? 'attention' : 'plain', 'Needs attention', $c['attention'], $c['attention'] > 0 || $hold > 0 ? $att_note : 'Nothing waiting', $c['attention'] == 0 && $hold > 0 ? '?benches#bn-hold' : '?systems#st-attention');
		$out .= phoromatic_ui::stat('na', 'Offline', $c['offline'], $notes['offline'] === null ? null : ucfirst($notes['offline']), '?systems#st-offline');
		$out .= phoromatic_ui::stat('plain', 'Results today', $data['band']['results_today'], $notes['results'] === null ? 'None yet' : ucfirst($notes['results']), '?results#rs-today');
		$out .= '</section>';

		$out .= '<div class="bx-cols2"><div class="bx-cols2__main">';
		if($empty)
		{
			$out .= '<section class="bx-card" aria-labelledby="sys-h"><div class="bx-empty"><h2 class="bx-empty__title" id="sys-h">No systems yet</h2>';
			if(PHOROMATIC_USER_IS_VIEWER)
			{
				$out .= '<p>Benchy shows what every machine is doing once the first one joins. An administrator of this account can connect one.</p>';
			}
			else
			{
				$out .= '<p>Benchy shows what every machine is doing once the first one joins. These steps get you there.</p>' . self::steps_html() . '<p><a class="bx-btn bx-btn--primary" href="?systems">Show the join code</a></p>';
			}
			$out .= '</div></section>';
		}
		else
		{
			$out .= '<section class="bx-card" aria-labelledby="sys-h"><div class="bx-card__head"><h2 class="bx-h2" id="sys-h">Systems</h2><a href="?systems">All ' . (int)$data['systems_total'] . ' systems</a></div>';
			$out .= '<div class="bx-table-wrap" role="region" aria-labelledby="sys-h" tabindex="0"><table class="bx-table bx-table--sys"><thead><tr><th>System</th><th>Status</th><th>Doing</th><th>Last seen</th><th>Engine</th></tr></thead><tbody>';
			foreach($data['systems'] as $item)
			{
				$out .= self::systems_row($item['row'], $item['status']);
			}
			$out .= '</tbody></table></div></section>';
		}
		$main_page_message = phoromatic_server::read_setting('main_page_message');
		if(!empty($main_page_message))
		{
			$out .= '<p class="bx-msgline"><strong>' . phoromatic_ui::h($main_page_message) . '</strong></p>';
		}
		$out .= '</div><div class="bx-cols2__side">';

		$out .= '<section class="bx-card" aria-labelledby="sch-h"><div class="bx-card__head"><h2 class="bx-h2" id="sch-h">Today\'s schedules</h2><a href="?schedules">All schedules</a></div>';
		if(empty($data['schedules']))
		{
			$out .= '<p class="bx-muted">No schedules today.</p>' . (PHOROMATIC_USER_IS_VIEWER ? '' : '<p><a href="?schedules">Create a schedule</a></p>');
		}
		else
		{
			$out .= '<ul class="bx-list">';
			foreach($data['schedules'] as $s)
			{
				$out .= '<li><a href="?schedules/' . (int)$s['id'] . '"><strong>' . phoromatic_task_html($s['schedule']['Title']) . '</strong></a> <span class="bx-muted">&middot; ' . phoromatic_ui::h($s['run_at']) . '</span><span class="bx-list__end">' . phoromatic_ui::pill($s['tone'], phoromatic_ui::h($s['label']), true) . ($s['acceptance'] ? ' ' . phoromatic_ui::pill('warn', 'Needs acceptance', true) : '') . '</span></li>';
			}
			$out .= '</ul>';
		}
		$out .= '</section>';

		$out .= '<section class="bx-card" aria-labelledby="lat-h"><div class="bx-card__head"><h2 class="bx-h2" id="lat-h">Latest results</h2><a href="?results">All results</a></div>';
		if(empty($data['latest']))
		{
			$out .= '<p class="bx-muted">No results yet. They appear here as soon as a system uploads one.</p>';
		}
		else
		{
			$out .= '<ul class="bx-list">';
			foreach($data['latest'] as $r)
			{
				$t = strtotime((string)$r['UploadTime']);
				$out .= '<li><a href="?result/' . phoromatic_ui::h($r['PPRID']) . '"><strong>' . phoromatic_task_html($r['Title']) . '</strong></a> <span class="bx-muted">&middot; ' . phoromatic_ui::h($r['SystemName']) . '</span><span class="bx-list__end">' . phoromatic_ui::age($t === false ? null : max(0, $now - $t)) . '</span></li>';
			}
			$out .= '</ul>';
		}
		$out .= '</section></div></div>';

		echo '<div class="bx-page">' . $out . '</div>';
		echo phoromatic_webui_footer();
	}
}

?>
