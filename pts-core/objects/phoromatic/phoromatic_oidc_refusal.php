<?php

/*
	Benchy
	phoromatic_oidc_refusal.php: why an OpenID Connect request or token was refused (a fixed word, never provider text)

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

// The reason is a stable word the SSO code maps to fixed page text and audit detail. The message is ours: it never holds provider text, a code,
// a token or a secret, so it is safe to write to a log.

class phoromatic_oidc_refusal extends Exception
{
	const BUSY = 'busy';                  // both provider slots are taken: not waited for, answered at once
	const UNREACHABLE = 'unreachable';    // no connection, a timeout, or a status that is not 200
	const TLS = 'tls';                    // the certificate is not trusted, or does not match the name
	const BAD_RESPONSE = 'bad_response';  // not JSON, too big, a redirect, or not the shape expected
	const NOT_OIDC = 'not_oidc';          // the discovery document is missing what the sign-in needs
	const ISSUER_MISMATCH = 'issuer_mismatch';
	const NO_RS256 = 'no_rs256';          // the provider says it signs ID tokens with something else
	const NO_PKCE = 'no_pkce';
	const NO_KEYS = 'no_keys';            // no usable RS256 signing key of 2048 bits or more
	const BAD_KEYS = 'bad_keys';          // two keys with one kid
	const CLIENT_REFUSED = 'client_refused'; // invalid_client at the token endpoint: the client ID or secret is wrong or expired
	const CODE_REFUSED = 'code_refused';  // invalid_grant: the code was used, expired, or the redirect address differs
	const TOKEN_ERROR = 'token_error';    // any other answer from the token endpoint
	const BAD_TOKEN = 'bad_token';        // the ID token failed a check
	const CLOCK = 'clock';                // exp, iat or nbf outside the 120 seconds allowed; $seconds says by how much
	const SETTINGS = 'settings';          // the settings handed in are not usable
	const STORAGE = 'storage';            // the work folder can't be used
	const CA_BAD = 'ca_bad';              // the pasted CA certificate is refused

	public $reason;
	public $seconds = null;

	public function __construct($reason, $message, $seconds = null)
	{
		parent::__construct($message);
		$this->reason = $reason;
		$this->seconds = $seconds;
	}
}

?>
