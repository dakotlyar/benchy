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
	// A schedule, ticket or system title (text a person or an agent chose): h() after phoromatic_catalog_sched::strip_unsafe() (K4)
	public static function title($text)
	{
		return self::h(phoromatic_catalog_sched::strip_unsafe($text));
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
	public static function pill($tone, $html, $small = false, $wrap = false)
	{
		// The status pill: the text always names the state. $html must already be escaped; $tone is one of good, warn, bad, info, na, neutral; $wrap lets long task text break (state 'other' only)
		$tone = in_array($tone, array('good', 'warn', 'bad', 'info', 'na', 'neutral'), true) ? $tone : 'neutral';
		return '<span class="bx-pill bx-pill--' . $tone . ($small ? ' bx-pill--sm' : '') . ($wrap ? ' bx-pill--wrap' : '') . '"><span class="bx-pill__dot" aria-hidden="true"></span>' . $html . '</span>';
	}
	// A state pill with the reason after it as plain wrapped text under the pill (the pill holds only the state, so a long reason never sits in an oval).
	// $state and $reason are plain text; both are escaped here.
	public static function pill_reason($tone, $state, $reason, $small = false)
	{
		return '<span class="bx-ended">' . self::pill($tone, self::h($state), $small) . ($reason === '' ? '' : '<span class="bx-ended__why">' . self::h($reason) . '</span>') . '</span>';
	}
	public static function age($age_seconds, $late = false, $now = null)
	{
		// An age from "seconds since" (null = never): the one helper for every age on a page. A late system also says so in words.
		if($age_seconds === null)
		{
			return '<span class="bx-age bx-muted">never</span>';
		}
		$now = $now === null ? time() : (int)$now;
		$age_seconds = max(0, (int)$age_seconds);
		$when = date('Y-m-d H:i:s', $now - $age_seconds);
		$text = $age_seconds < 60 ? 'just now' : phoromatic_status::age_text($age_seconds) . ' ago';
		return '<time class="bx-age' . ($late ? ' bx-age--late' : '') . '" datetime="' . date('Y-m-d\TH:i:s', $now - $age_seconds) . '" title="' . $when . '">' . $text . ($late ? ' <span class="bx-age__late">&middot; late</span>' : '') . '</time>';
	}
	public static function stat($tone, $label, $value, $note = null, $href = '#', $text = null)
	{
		// One summary card, always a link. $label and $note are plain text, escaped here; $value is a number, or $text (plain text, escaped here, e.g. a time) shown in its place
		return '<a class="bx-stat bx-stat--' . $tone . '" href="' . self::h($href) . '"><span class="bx-stat__label">' . self::h($label) . '</span><span class="bx-stat__value">' . ($text === null ? (int)$value : self::h($text)) . '</span><span class="bx-stat__note">' . ($note === null ? '' : self::h($note)) . '</span></a>';
	}
	private static function js_str($s)
	{
		// the inside of a single-quoted JS string; the caller still HTML-escapes it for the attribute
		return str_replace(array('\\', "'", "\n", "\r"), array('\\\\', "\\'", '\\n', '\\r'), (string)$s);
	}
	public static function cookie_toggle($cookie_name, $label)
	{
		// A filter kept in a cookie that the page reads on the next load (the Test profiles list): a checkbox that sets it and reloads. $cookie_name is one of the page's fixed names; $label is plain text.
		$on = isset($_COOKIE[$cookie_name]) && $_COOKIE[$cookie_name];
		return '<label class="bx-check"><input type="checkbox"' . ($on ? ' checked="checked"' : '') . ' onchange="javascript:document.cookie=\'' . self::h(self::js_str($cookie_name)) . '=' . ($on ? '0' : '1') . '\'; location.reload();" /> ' . self::h($label) . '</label>';
	}
	public static function cookie_search($cookie_name, $id, $label, $placeholder)
	{
		$value = isset($_COOKIE[$cookie_name]) && is_string($_COOKIE[$cookie_name]) ? $_COOKIE[$cookie_name] : '';
		return '<div class="bx-field"><label class="bx-label" for="' . self::h($id) . '">' . self::h($label) . '</label><input type="text" id="' . self::h($id) . '" onchange="javascript:document.cookie=\'' . self::h(self::js_str($cookie_name)) . '=\' + this.value + \'\'; location.reload();" value="' . self::h($value) . '" placeholder="' . self::h($placeholder) . '" /></div>';
	}
	// A message that survives one redirect (post/redirect/get): flash() in the handler that redirects, and the page frame prints it once on the next page view
	public static function flash($tone, $text)
	{
		$_SESSION['UiFlash'] = array('tone' => $tone === 'error' ? 'error' : 'ok', 'text' => (string)$text);
	}
	public static function take_flash()
	{
		$flash = isset($_SESSION['UiFlash']) && is_array($_SESSION['UiFlash']) ? $_SESSION['UiFlash'] : null;
		unset($_SESSION['UiFlash']);
		if($flash === null || !isset($flash['text']))
		{
			return '';
		}
		return self::message($flash['tone'], '<strong>' . self::h($flash['text']) . '</strong>', '', null, true);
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
