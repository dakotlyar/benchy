<?php

/*
	Phoronix Test Suite
	URLs: http://www.phoronix.com, http://www.phoronix-test-suite.com/
	Copyright (C) 2014 - 2016, Phoronix Media
	Copyright (C) 2014 - 2016, Michael Larabel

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

class phoromatic_dashboard implements pts_webui_interface
{
	public static function page_title()
	{
		return 'System Dashboard';
	}
	public static function page_header()
	{
		return null;
	}
	public static function preload($PAGE)
	{
		return true;
	}
	protected static function next_job_text($minutes)
	{
		if($minutes === null)
		{
			return '&mdash;';
		}
		return 'in ' . ($minutes > 240 ? round($minutes / 60) . ' h' : $minutes . ' min');
	}
	public static function render_page_process($PATH)
	{
		echo phoromatic_webui_header_logged_in();
		$now = time();
		$tiles = phoromatic_status::dashboard($_SESSION['AccountID'], $now);
		$out = '<div class="bx-pagehead"><div><h1 class="bx-title">Dashboard</h1><p class="bx-lede">One tile per system. <time datetime="' . date('Y-m-d\TH:i:s', $now) . '">As of ' . date('H:i', $now) . '</time>.</p></div></div>';
		$ips = array();
		$q = phoromatic_server::$db->prepare('SELECT SystemID, LastIP FROM phoromatic_systems WHERE AccountID = :a AND State >= 0 AND DeletedOn IS NULL');
		$q->bindValue(':a', $_SESSION['AccountID']);
		$r = $q->execute();
		while($r && $x = $r->fetchArray(SQLITE3_ASSOC))
		{
			$ips[$x['SystemID']] = (string)$x['LastIP'];
		}
		$out .= '<p class="bx-refresh" id="bx-refresh-opt" hidden="hidden"><label class="bx-check"><input type="checkbox" id="bx-refresh" data-page="dashboard" data-default="on" /> Auto-refresh every 60 s</label></p>';
		if(empty($tiles))
		{
			$out .= '<div class="bx-empty"><h2 class="bx-empty__title">No systems yet</h2><p>Each system that joins this account gets a tile here.</p>' . (PHOROMATIC_USER_IS_VIEWER ? '' : '<p><a class="bx-btn bx-btn--primary" href="?systems">Show the join code</a></p>') . '</div>';
		}
		else
		{
			$out .= '<div class="bx-tiles">';
			foreach($tiles as $t)
			{
				$st = $t['status'];
				$id = phoromatic_ui::h($t['system_id']);
				$ip = isset($ips[$t['system_id']]) ? $ips[$t['system_id']] : '';
				$label = $st['state'] === 'other' ? phoromatic_task_html($st['label']) : phoromatic_ui::h($st['label']);
				$pills = phoromatic_ui::pill($st['tone'], $label);
				foreach($st['flags'] as $f)
				{
					$pills .= ' ' . phoromatic_ui::pill($f['tone'], phoromatic_ui::h($f['label']), true);
				}
				$working = $st['state'] === 'running';
				$out .= '<article class="bx-tile bx-tile--' . $st['tone'] . '"><div class="bx-tile__head"><h2 class="bx-tile__title"><a href="?systems/' . $id . '">' . phoromatic_ui::h($t['title']) . '</a></h2>' . phoromatic_ui::age($t['age_seconds'], $t['late'], $now) . '</div>';
				$out .= '<div class="bx-tile__pills">' . $pills . '</div>';
				// the task and the address are headings on purpose-built markup the escaping tests read: styled as plain tile text
				$out .= '<h2>' . phoromatic_task_html($t['doing']) . '</h2>';
				if($t['schedule'] !== null)
				{
					$out .= '<p class="bx-tile__link"><a href="/?schedules/' . (int)$t['schedule']['id'] . '">' . phoromatic_task_html($t['schedule']['name']) . '</a></p>';
				}
				else if($t['ticket'] !== null)
				{
					$out .= '<p class="bx-tile__link"><a href="/?benchmark/' . (int)$t['ticket']['id'] . '/&amp;view_log=' . $id . '">' . phoromatic_task_html($t['ticket']['name']) . '</a></p>';
				}
				if($working || $t['percent'] > 0 || $t['remaining_minutes'] > 0)
				{
					$out .= '<div class="bx-progress" role="progressbar" aria-label="Task progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int)$t['percent'] . '"><span style="width: ' . (int)$t['percent'] . '%"></span></div>';
					$out .= '<p class="bx-tile__note">' . (int)$t['percent'] . '% done' . ($t['remaining_minutes'] > 0 ? ' &middot; about ' . (int)$t['remaining_minutes'] . ' min left' : '') . '</p>';
				}
				if(in_array($st['state'], array('idle', 'other'), true))
				{
					$out .= '<p class="bx-tile__note">Next job: ' . self::next_job_text($t['next_job_minutes']) . '</p>';
				}
				$out .= '<p class="bx-tile__foot"><span class="bx-mono">' . phoromatic_ui::h($t['engine']) . '</span></p>';
				if($ip !== '')
				{
					$out .= '<h2>' . phoromatic_ui::h($ip) . '</h2>';
				}
				$out .= '</article>';
			}
			$out .= '</div>';
		}
		echo '<div id="pts_phoromatic_main_area">' . $out . '</div>';
		echo phoromatic_webui_footer();
	}
}

?>
