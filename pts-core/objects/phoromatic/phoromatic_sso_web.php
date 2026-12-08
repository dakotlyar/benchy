<?php

/*
	Benchy
	phoromatic_sso_web.php: what people see of single sign-on on the log-in page (the button and the fixed refusal texts)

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

// The log-in page calls login_block() inside try/catch(Throwable): whatever goes wrong here, the password form below it is drawn. Nothing from the provider
// or from the address is ever printed: a refusal is one of phoromatic_sso::CODES and its text is fixed here. (The settings section, Check, Try and the
// Connect section of the Password page come with S3 and live here too.)

class phoromatic_sso_web
{
	public static function text($code, $name)
	{
		$texts = array(
			'expired' => 'That sign-in expired or was started in another window.',
			'cancelled' => 'Sign-in at ' . $name . ' was cancelled or refused.',
			'unreachable' => $name . ' can\'t be reached right now. Use your Benchy password, or try again later.',
			'busy' => 'Too many sign-ins at once. Try again in a moment.',
			'blocked' => 'Too many failed sign-ins from this address. Try again in a few minutes, or use your Benchy password.',
			'setup' => 'Sign-in with ' . $name . ' isn\'t working. Ask your Benchy administrator; the server audit has the reason.',
			'no_match' => 'Your ' . $name . ' account isn\'t linked to a Benchy user. If you have a Benchy password, sign in with it and choose Connect on the Password page. Otherwise ask your Benchy administrator.',
			'user_off' => 'This Benchy user can\'t sign in. Ask your Benchy administrator.',
			'off' => 'Company sign-in is off. Use your Benchy password.');
		return isset($texts[$code]) ? $texts[$code] : null;
	}
	public static function login_block($path, $logged_out = false)
	{
		// HTML for the top of the log-in form: a refusal if the address says so, the button, and the sign-out reminder after a logout. '' when single sign-on is off.
		$s = phoromatic_sso::active_settings();
		if($s === null || !phoromatic_sso::https())
		{
			return '';
		}
		$name = phoromatic_ui::h(phoromatic_sso::button_name($s));
		$html = '';
		$again = false;
		if(is_array($path) && count($path) >= 2 && $path[0] === 'sso' && is_string($path[1]) && in_array($path[1], phoromatic_sso::CODES, true) && ($text = self::text($path[1], $name)) !== null)
		{
			$html .= '<p role="alert"><strong>' . $text . '</strong></p>';
			$again = !in_array($path[1], array('off', 'blocked', 'busy'), true);
		}
		if($logged_out)
		{
			$html .= '<p>You may still be signed in at ' . $name . '. On a shared computer, sign out there too.</p>';
		}
		// (an absolute address: browsed by another name, the sign-in still starts on the saved address, where the callback will arrive)
		$html .= '<p><a class="bx-btn bx-btn--primary" href="' . phoromatic_ui::h($s['address'] . '/sso.php?start' . ($again ? '&again' : '')) . '">' . ($again ? 'Try again with ' : 'Sign in with ') . $name . '</a></p><p>or use your Benchy password</p>';
		return $html;
	}
}

?>
