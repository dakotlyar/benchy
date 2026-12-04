<?php

/*
	Benchy
	phoromatic_ui.php: the markup helpers every web page shares (escaping, icons, the message component)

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

class phoromatic_ui
{
	public static function h($text)
	{
		return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
	public static function icon($name)
	{
		// Small inline icons that take the text colour; decorative only (the control or message carries the words)
		$paths = array(
			'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
			'close' => '<path d="M6 6l12 12M18 6L6 18"/>',
			'moon' => '<path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>',
			'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.4 1.4M17.6 17.6L19 19M5 19l1.4-1.4M17.6 6.4L19 5"/>',
			'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
			'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/>',
			'warn' => '<path d="M12 3.5l9.5 16.5h-19z"/><path d="M12 10v4.5M12 17.2v.3"/>',
			'error' => '<circle cx="12" cy="12" r="9"/><path d="M9 9l6 6M15 9l-6 6"/>',
			'chevron' => '<path d="M6 9l6 6 6-6"/>');
		if(!isset($paths[$name]))
		{
			return '';
		}
		return '<svg class="bx-ico bx-ico--' . $name . '" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[$name] . '</svg>';
	}
	public static function message($tone, $html, $title = '', $action = null, $live = true)
	{
		// The one message component (flash, notice, banner). $html must already be escaped; $title is plain text, escaped here. $action is
		// array(href, label), both escaped here. A role is set only for the result of this request ($live): ok/info are polite, warn/error assertive.
		$tone = in_array($tone, array('ok', 'info', 'warn', 'error'), true) ? $tone : 'info';
		$role = $live ? ' role="' . ($tone === 'ok' || $tone === 'info' ? 'status' : 'alert') . '"' : '';
		$icon = array('ok' => 'check', 'info' => 'info', 'warn' => 'warn', 'error' => 'error');
		$h = '<div class="bx-msg bx-msg--' . $tone . '"' . $role . '>' . str_replace('class="bx-ico ', 'class="bx-msg__icon bx-ico ', self::icon($icon[$tone])) . '<div class="bx-msg__body">';
		if((string)$title !== '')
		{
			$h .= '<strong class="bx-msg__title">' . self::h($title) . '</strong> ';
		}
		$h .= $html . '</div>';
		if(is_array($action) && count($action) === 2)
		{
			$h .= '<a class="bx-msg__action" href="' . self::h($action[0]) . '">' . self::h($action[1]) . '</a>';
		}
		return $h . '</div>';
	}
}

?>
