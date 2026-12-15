<?php

/*
	Benchy
	phoromatic_api_v2.php: the server side of the native agent protocol (v2, /api/v2). All v2 logic lives here; the front controller
	(public_html/api/v2/index.php) only loads PTS and calls run().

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

// The contract is static/protocol-v2/ (README.md and the schemas, pinned from the engine repository). Bodies are checked against those
// schemas; what a schema cannot say is checked by hand where it is used. The token says which account and which system a call is for.

class phoromatic_api_v2
{
	const POLL_INTERVAL = 60;
	const MAX_JSON = 1048576;
	const MAX_RESULT = 16777216;
	const MAX_EVENTS_FILE = 4194304;
	const MAX_CATALOGUE = 5000;

	// ----- the request

	public static function run()
	{
		// First, so that nothing PHP or Benchy prints from here on (a warning from the error handlers' own setup, say) can reach the
		// agent ahead of the reply; reply() throws it away, after logging it
		ob_start();
		ini_set('display_errors', '0');
		ini_set('log_errors', '1');
		set_error_handler(function($no, $str, $file, $line) {
			if(!(error_reporting() & $no))
			{
				return true; // written with @: the code checks the result itself
			}
			error_log('api v2: ' . $str . ' in ' . $file . ':' . $line);
			return true;
		});
		set_exception_handler(function($e) {
			error_log('api v2: uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
			if(headers_sent())
			{
				return;
			}
			// An agent retries a 5xx for ever, so a crash that the same request would hit again is not one: a result it could not process
			// is a refused result (422), an end it could not record is a refused end (409). That holds only while the request is being
			// checked against what the agent sent ($checking); a crash before that (the database would not open, the disk is full) says
			// nothing about the agent's data, and a 422 would make it throw the result away. Those, and everything else, are a 500.
			if(self::$checking && (self::$route === 'job_result' || self::$route === 'local_result'))
			{
				self::reply(422, self::envelope(array('error' => array('code' => 'result_invalid', 'message' => 'The server could not process this result.'))));
			}
			if(self::$checking && self::$route === 'job_end')
			{
				self::reply(409, self::envelope(array('error' => array('code' => 'job_ended', 'message' => 'The server could not record this end.'))));
			}
			self::reply(500, self::envelope(array('error' => array('code' => 'server_error', 'message' => 'The server hit an error handling that request.'))));
		});
		// Running out of memory is a fatal error, which the handlers above never see. On /result it is the result that is too big to
		// handle (the same upload would do it again), so say so rather than let the agent read a bare 500 and retry for ever. The
		// reserve is let go first, to leave room for the reply.
		$reserve = str_repeat('x', 65536);
		register_shutdown_function(function() use (&$reserve) {
			$reserve = null;
			$err = error_get_last();
			if((self::$route === 'job_result' || self::$route === 'local_result') && $err !== null && $err['type'] === E_ERROR && strpos($err['message'], 'Allowed memory size') === 0 && !headers_sent())
			{
				// PHP has already put a 500 status line on the reply; a bare status code does not replace that
				header('HTTP/1.1 422 Unprocessable Entity', true, 422);
				self::reply(422, self::envelope(array('error' => array('code' => 'result_invalid', 'message' => 'The result is too large for this server to process.'))));
			}
		});
		$path = rtrim((string)parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH), '/');
		$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

		// The scheme rule comes before anything else, so a token never has to be read from a plain-HTTP request
		$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
		if(!$https && !self::allow_http())
		{
			self::fail(426, 'https_required', 'The agent API needs HTTPS. Use the server\'s https:// address.');
		}
		// Benchy's error handler prints PHP warnings, even silenced ones, into the page. The buffer run() opened first holds them back, so they
		// cannot reach the agent ahead of the reply and turn a 500 into a 200 with junk in front of the JSON; reply() logs them and drops them.
		$route = null;
		$job_id = null;
		$loop_key = null;
		// /enroll is the path; /enrol is the spelling Benchy 0.9.4 shipped, kept so those agents keep working. Both reach the same code.
		// A bad or used code is a 401, never a 404: an engine falls back to /enrol only on a 404.
		if($path === '/api/v2/enroll' || $path === '/api/v2/enrol')
		{
			$route = 'enroll';
		}
		else if($path === '/api/v2/agent/hello' || $path === '/api/v2/agent/poll')
		{
			$route = substr($path, strlen('/api/v2/agent/'));
		}
		else if($path === '/api/v2/results')
		{
			// A result with no job: one run a person ran at the machine (local result upload, LU-S1)
			$route = 'local_result';
		}
		else if(preg_match('#^/api/v2/jobs/([0-9]{1,18})/(events|result|end)\z#', $path, $m))
		{
			$route = 'job_' . $m[2];
			$job_id = (int)$m[1];
		}
		// A Baseline mode loop's phase report (B10): the loop id is the engine's own, and it names a loop of the caller's own system only
		$catalog_arg = null;
		if($route === null && preg_match('#^/api/v2/loops/([0-9A-Za-z][0-9A-Za-z._-]{5,63})\z#', $path, $m) === 1)
		{
			$route = 'loop_report';
			$job_id = null;
			$loop_key = $m[1];
		}
		// "Who are you" (server discovery D1, design 3.3): GET, no token, answered before anything opens the database
		if($route === null && $path === '/api/v2/server')
		{
			$route = 'server';
		}
		// The signed catalog (E4.4 C3, server design 4.2): the only other GET routes. The tier and the hash are checked after the caller is.
		if($route === null && preg_match('#^/api/v2/catalog/([^/]{1,64})/index\.signed\z#', $path, $m) === 1)
		{
			$route = 'catalog_index';
			$catalog_arg = $m[1];
		}
		else if($route === null && preg_match('#^/api/v2/catalog/packs/([^/]{1,200})\z#', $path, $m) === 1)
		{
			$route = 'catalog_pack';
			$catalog_arg = $m[1];
		}
		// The catalogs the caller's tenant may have, as a list (named catalogs, NC3, protocol-v2 catalog_list_response)
		if($route === null && $path === '/api/v2/catalog')
		{
			$route = 'catalog_list';
			$catalog_arg = '';
		}
		// The suites built on the server for the caller's account, for a desk that has no web login (account suites)
		if($route === null && $path === '/api/v2/suites')
		{
			$route = 'suites';
			$catalog_arg = '';
		}
		// The signed engine (engine self-update, U1): the index and the archives by hash, to a paired, approved system and nobody else
		if($route === null && $path === '/api/v2/engine/index.signed')
		{
			$route = 'engine_index';
			$catalog_arg = '';
		}
		else if($route === null && preg_match('#^/api/v2/engine/files/([0-9a-f]{64})\z#', $path, $m) === 1)
		{
			$route = 'engine_file';
			$catalog_arg = $m[1];
		}
		// The signed runtime components (PHP, the Windows tree, the client, Cygwin, VC++; component updates, R1): the same two GET routes
		if($route === null && $path === '/api/v2/components/index.signed')
		{
			$route = 'components_index';
			$catalog_arg = '';
		}
		else if($route === null && preg_match('#^/api/v2/components/files/([0-9a-f]{64})\z#', $path, $m) === 1)
		{
			$route = 'components_file';
			$catalog_arg = $m[1];
		}
		// The Linux set (B1): its own two routes, so the Windows ones above stay as they were for every engine that already reads them
		if($route === null && $path === '/api/v2/components/linux-x64/index.signed')
		{
			$route = 'components_linux_index';
			$catalog_arg = '';
		}
		else if($route === null && preg_match('#^/api/v2/components/linux-x64/files/([0-9a-f]{64})\z#', $path, $m) === 1)
		{
			$route = 'components_linux_file';
			$catalog_arg = $m[1];
		}
		if($route === null)
		{
			self::fail(404, 'not_found', 'No such endpoint.');
		}
		self::$route = $route;
		$is_catalog = $catalog_arg !== null;
		$is_get = $is_catalog || $route === 'server';
		if($is_get ? $method !== 'GET' : $method !== 'POST')
		{
			self::fail(400, 'bad_request', 'These endpoints take ' . ($is_get ? 'GET.' : 'POST.'), array('Allow' => $is_get ? 'GET' : 'POST'));
		}
		if($route === 'server')
		{
			// Only over HTTPS, even where a test rig allows plain HTTP for the agent API; settings only, so no database; and a flood from one
			// address is answered with 429 (more than a minute's worth of 60 requests), without touching anything
			if(!$https)
			{
				self::fail(426, 'https_required', 'This answers over HTTPS only. Use the server\'s https:// address.');
			}
			if(phoromatic_discovery::rate_limited(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : ''))
			{
				self::fail(429, 'rate_limited', 'Too many requests.', array('Retry-After' => '60'));
			}
			self::reply(200, self::envelope(phoromatic_discovery::info()));
		}
		phoromatic_server::prepare_database();

		if($route === 'enroll')
		{
			$body = self::json_body(self::MAX_JSON);
			self::check_body($body, 'enroll_request');
			$r = phoromatic_agent_auth::enroll($body);
			if(isset($r['error']))
			{
				self::fail_from($r['error']);
			}
			self::reply($r['status'], self::envelope($r['body']));
		}

		$auth = phoromatic_agent_auth::authenticate();
		if(isset($auth['error']))
		{
			self::fail_from($auth['error']);
		}
		$ctx = array('account' => $auth['token']['AccountID'], 'system' => $auth['system'], 'token' => $auth['token']);
		phoromatic_tenant_context::set($ctx['account']);
		// An upload-only token (Scope 'upload', the one an unattended machine's person keeps for their own engine) may post a result and report a loop, and nothing else
		if(isset($ctx['token']['Scope']) && $ctx['token']['Scope'] === 'upload' && $route !== 'local_result' && $route !== 'loop_report')
		{
			self::fail(403, 'wrong_token_scope', 'This token can only upload results and report loops.');
		}
		if($route !== 'hello' && (int)$ctx['system']['State'] != 1)
		{
			self::fail(403, 'system_not_approved', 'This system is not approved. An administrator has to approve it on the Systems page.');
		}
		switch($route)
		{
			case 'hello':
				self::hello($ctx);
			case 'poll':
				self::poll($ctx);
			case 'catalog_list':
				self::catalog_list($ctx);
			case 'suites':
				self::suites($ctx);
			case 'catalog_index':
				self::catalog_index($ctx, $catalog_arg);
			case 'catalog_pack':
				self::catalog_pack($ctx, $catalog_arg);
			case 'engine_index':
				self::engine_index($ctx);
			case 'engine_file':
				self::engine_file($ctx, $catalog_arg);
			case 'components_index':
				self::components_index($ctx);
			case 'components_file':
				self::components_file($ctx, $catalog_arg);
			case 'components_linux_index':
				self::components_index($ctx, 'phoromatic_component_store_linux');
			case 'components_linux_file':
				self::components_file($ctx, $catalog_arg, 'phoromatic_component_store_linux');
			case 'local_result':
				self::local_result($ctx);
			case 'loop_report':
				self::loop_report($ctx, $loop_key);
		}
		$job = self::job_for($ctx, $job_id);
		self::$checking = true;
		switch($route)
		{
			case 'job_events':
				self::events($ctx, $job);
			case 'job_result':
				self::result($ctx, $job);
			case 'job_end':
				self::end($ctx, $job);
		}
	}
	// The job's title is the engine's result name, and the engine refuses one over 126 characters (the schedule title is not capped, so a long one failed
	// every job). The schedule title is cut by characters, never in the middle of a multi-byte one, so the trigger at the end stays.
	const RESULT_NAME_MAX = 126;
	public static function job_title($schedule_title, $trigger, $session_tail = '')
	{
		// K4: the title reaches the agent (and its status text) as the result name; no control or invisible formatting characters
		$schedule_title = phoromatic_catalog_sched::strip_unsafe($schedule_title);
		$suffix = ' - ' . $trigger . $session_tail;
		$room = self::RESULT_NAME_MAX - pts_strings::char_length($suffix);
		if($room < 1)
		{
			return pts_strings::char_prefix($schedule_title . $suffix, self::RESULT_NAME_MAX);
		}
		return pts_strings::char_prefix($schedule_title, $room) . $suffix;
	}
	public static function allow_http()
	{
		phoromatic_server::init_settings_store();
		return phoromatic_server::read_setting('v2_allow_http') === 'on';
	}
	protected static function envelope($body)
	{
		return array_merge(array('api' => 2, 'server' => defined('PTS_VERSION') ? PTS_VERSION : ''), $body);
	}
	// Sends the reply and ends the request; $after (optional) runs once the client has it
	protected static function reply($status, $body, $headers = array(), $after = null)
	{
		// What PHP or Benchy printed since run() began is thrown away so the agent reads clean JSON, but it is often the only trace of why a
		// request failed (Benchy's error handler turns a warning or an exception into page text), so it goes to the error log first
		$stray = '';
		while(ob_get_level() > 0)
		{
			$stray = ob_get_clean() . $stray;
		}
		self::log_stray_output($stray, 'output held back from the ' . $status . ' reply');
		http_response_code($status);
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		foreach($headers as $k => $v)
		{
			header($k . ': ' . $v);
		}
		echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
		if($after !== null)
		{
			ignore_user_abort(true);
			while(ob_get_level() > 0)
			{
				ob_end_flush();
			}
			flush();
			if(function_exists('fastcgi_finish_request'))
			{
				fastcgi_finish_request();
			}
			// Under php -S there is no fastcgi_finish_request(): anything $after() prints is appended to the reply the agent is still reading,
			// after the JSON. Caught in a buffer of its own, it is logged instead.
			ob_start();
			try
			{
				$after();
			}
			finally
			{
				self::log_stray_output(ob_get_level() > 0 ? (string)ob_get_clean() : '', 'output of the step after the ' . $status . ' reply');
			}
		}
		exit;
	}
	// Writes text that must not reach the agent to the error log, on one line and cut short
	protected static function log_stray_output($text, $what)
	{
		// Cut first, then tidied: a page of output is not run through the regex whole
		$text = (string)$text;
		$line = trim(preg_replace('/\s+/', ' ', substr($text, 0, 2000)));
		if($line !== '')
		{
			error_log('api v2: ' . $what . ': ' . $line . (strlen($text) > 2000 ? ' ...' : ''));
		}
	}
	protected static function fail($status, $code, $message, $headers = array())
	{
		self::reply($status, self::envelope(array('error' => array('code' => $code, 'message' => $message))), $headers);
	}
	protected static function fail_from($e)
	{
		self::fail($e[0], $e[1], $e[2], isset($e[3]) ? $e[3] : array());
	}
	// The decoded body twice: as an array for the handlers, and as objects (self::$body_object) for the schema checks, where {} and [] must
	// stay different things (json_decode(..., true) turns both into array())
	protected static $body_object = null;
	protected static $route = null;
	// True while a /result or /end is being checked against what the agent sent, after the job was found (see the exception handler)
	protected static $checking = false;
	protected static function json_body($max)
	{
		if(isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > $max)
		{
			self::fail(413, 'too_large', 'The request body is larger than ' . $max . ' bytes.');
		}
		$raw = file_get_contents('php://input', false, null, 0, $max + 1);
		if($raw === false || strlen($raw) > $max)
		{
			self::fail(413, 'too_large', 'The request body is larger than ' . $max . ' bytes.');
		}
		$object = json_decode($raw, false, 64);
		if(!($object instanceof stdClass))
		{
			self::fail(400, 'bad_request', 'The body must be one JSON object.');
		}
		self::$body_object = $object;
		return json_decode($raw, true, 64);
	}
	protected static function check_body($body, $def)
	{
		$errors = phoromatic_json_schema::validate(self::$body_object !== null ? self::$body_object : $body, 'v2.schema.json#/$defs/' . $def);
		if(!empty($errors))
		{
			self::fail(400, 'bad_request', 'The body does not match ' . $def . ': ' . implode('; ', $errors));
		}
	}
	protected static function system_path($ctx, $suffix = '')
	{
		$dir = phoromatic_server::phoromatic_account_system_path($ctx['account'], $ctx['system']['SystemID']) . 'jobs/';
		pts_file_io::mkdir($dir);
		return $dir . $suffix;
	}
	protected static function touch_system($ctx, $task = null, $extra = '')
	{
		$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_systems SET LastCommunication = :now, LastIP = :ip, LastScheme = :scheme, TimeToNextCommunication = :next' . ($task !== null ? ', CurrentTask = :task' : '') . $extra . ' WHERE AccountID = :a AND SystemID = :y');
		$stmt->bindValue(':now', phoromatic_server::current_time());
		$stmt->bindValue(':ip', isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
		$stmt->bindValue(':scheme', !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
		$stmt->bindValue(':next', self::POLL_INTERVAL);
		if($task !== null)
		{
			$stmt->bindValue(':task', $task);
		}
		$stmt->bindValue(':a', $ctx['account']);
		$stmt->bindValue(':y', $ctx['system']['SystemID']);
		@$stmt->execute();
	}
	protected static function text($value, $max)
	{
		$value = is_scalar($value) ? preg_replace('/[^\x20-\x7e]/', '', (string)$value) : '';
		return trim(substr($value, 0, $max));
	}

	// ----- the signed catalog (server design 4.2)

	// Sends bytes (or a file) as the reply and ends the request. Like reply(), what PHP printed since run() began is thrown away first.
	protected static function reply_bytes($length, $cache_control, $bytes, $handle = null)
	{
		$stray = '';
		while(ob_get_level() > 0)
		{
			$stray = ob_get_clean() . $stray;
		}
		self::log_stray_output($stray, 'output held back from the catalog reply');
		http_response_code(200);
		header('Content-Type: application/octet-stream');
		header('Content-Length: ' . $length);
		header('Cache-Control: ' . $cache_control);
		header('X-Content-Type-Options: nosniff');
		if($handle !== null)
		{
			fpassthru($handle);
			fclose($handle);
		}
		else
		{
			echo $bytes;
		}
		exit;
	}
	// The caller's catalogs in order, each with its title when it has one, whatever the agent can receive (only an engine that knows this route calls it). `catalog` is absent when the tenant has none.
	protected static function catalog_list($ctx)
	{
		$reply = array();
		if(($tiers = phoromatic_catalog::hello_tiers($ctx['account'], true)) !== null)
		{
			$reply['catalog'] = $tiers;
		}
		self::reply(200, self::envelope($reply));
	}
	// The account's built suites, from the token row's account only. No body, no parameters; nothing in the request names an account.
	protected static function suites($ctx)
	{
		self::reply(200, self::envelope(array('suites' => phoromatic_native_suites::for_desk($ctx['account']))));
	}
	protected static function catalog_index($ctx, $tier)
	{
		if(!in_array($tier, phoromatic_catalog::tiers_for_account($ctx['account']), true))
		{
			self::fail(404, 'not_found', 'This server has no such catalog.');
		}
		// stored_signed() reads the file and checks its SHA-256 against the row, so a damaged file is never sent; it is also what the catalog
		// notices (the server settings page) are made from, so the admin is told
		$bytes = phoromatic_catalog::stored_signed($tier);
		if($bytes === null)
		{
			error_log('api v2: the stored ' . $tier . ' catalog index is missing or does not match its row; not served');
			self::fail(404, 'not_found', 'This server has no such catalog.');
		}
		self::reply_bytes(strlen($bytes), 'no-store', $bytes);
	}
	protected static function catalog_pack($ctx, $sha)
	{
		$size = phoromatic_catalog::pack_size($sha, phoromatic_catalog::tiers_for_account($ctx['account']));
		if($size === null)
		{
			self::fail(404, 'not_found', 'This server has no such pack.');
		}
		// The size is checked on the open handle and the bytes come from that same handle, so a file replaced between the check and the send
		// can't give a 200 with a short body
		$handle = @fopen(phoromatic_catalog::pack_path($sha), 'rb');
		$stat = $handle ? fstat($handle) : false;
		if(!$stat || (int)$stat['size'] !== $size)
		{
			if($handle)
			{
				fclose($handle);
			}
			error_log('api v2: the stored catalog pack ' . $sha . ' is missing or the wrong size; not served');
			self::fail(404, 'not_found', 'This server has no such pack.');
		}
		self::reply_bytes($size, 'private, max-age=86400', null, $handle);
	}

	// ----- the signed engine (engine self-update, U1). Only what phoromatic_engine_store::current() has just verified is ever sent.

	// A store that isn't served is logged with the folder it looked in; 'none' (nothing imported there) once per process, so the journal is never silent
	protected static $logged_none = array();
	protected static function log_not_served($what, $dir, $why)
	{
		if($why === 'none')
		{
			if(isset(self::$logged_none[$what]))
			{
				return;
			}
			self::$logged_none[$what] = true;
		}
		error_log('api v2: the stored ' . $what . ' index is not served (' . $why . '); looked in ' . $dir);
	}
	protected static function engine_index($ctx)
	{
		$c = phoromatic_engine_store::current($why);
		if($c === null)
		{
			self::log_not_served('engine', phoromatic_engine_store::dir(), $why);
			self::fail(404, 'not_found', 'This server has no engine update to offer.');
		}
		self::reply_bytes(strlen($c['signed']), 'no-store', $c['signed']);
	}
	protected static function engine_file($ctx, $sha)
	{
		$size = phoromatic_engine_store::served_size($sha);
		if($size === null)
		{
			self::fail(404, 'not_found', 'This server has no such engine file.');
		}
		$handle = @fopen(phoromatic_engine_store::file_path($sha), 'rb');
		$stat = $handle ? fstat($handle) : false;
		if(!$stat || (int)$stat['size'] !== $size)
		{
			if($handle)
			{
				fclose($handle);
			}
			error_log('api v2: the stored engine file ' . $sha . ' is missing or the wrong size; not served');
			self::fail(404, 'not_found', 'This server has no such engine file.');
		}
		self::reply_bytes($size, 'private, max-age=86400', null, $handle);
	}

	// ----- the signed runtime components (component updates, R1). Only what phoromatic_component_store::current() has just verified is ever sent.

	protected static function components_index($ctx, $store = 'phoromatic_component_store')
	{
		$c = $store::current($why);
		if($c === null)
		{
			self::log_not_served($store === 'phoromatic_component_store' ? 'component' : 'linux component', $store::dir(), $why);
			self::fail(404, 'not_found', 'This server has no component update to offer.');
		}
		self::reply_bytes(strlen($c['signed']), 'no-store', $c['signed']);
	}
	protected static function components_file($ctx, $sha, $store = 'phoromatic_component_store')
	{
		$size = $store::served_size($sha);
		if($size === null)
		{
			self::fail(404, 'not_found', 'This server has no such component file.');
		}
		$handle = @fopen($store::file_path($sha), 'rb');
		$stat = $handle ? fstat($handle) : false;
		if(!$stat || (int)$stat['size'] !== $size)
		{
			if($handle)
			{
				fclose($handle);
			}
			error_log('api v2: the stored component file ' . $sha . ' is missing or the wrong size; not served');
			self::fail(404, 'not_found', 'This server has no such component file.');
		}
		self::reply_bytes($size, 'private, max-age=86400', null, $handle);
	}

	// ----- the clone check

	// The hold text when the machine id differs from the one this token was enrolled with (a cloned VM sharing the token), else null.
	// A new mismatch shows a system warning and is audited once per token and id.
	protected static function clone_hold($ctx, $machine_id)
	{
		$enrolled = $ctx['token']['MachineID'];
		if($enrolled === null || $enrolled === '' || hash_equals((string)$enrolled, (string)$machine_id))
		{
			return null;
		}
		$token = 'AT' . (int)$ctx['token']['TokenID'];
		$seen = phoromatic_server::$db->prepare('SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE AccountID = :a AND Action = \'agent_machine_mismatch\' AND SubjectID = :y AND Detail LIKE :t AND Detail LIKE :m');
		$seen->bindValue(':a', $ctx['account']);
		$seen->bindValue(':y', $ctx['system']['SystemID']);
		$seen->bindValue(':t', '%"token":"' . $token . '"%');
		$seen->bindValue(':m', '%"machine_id":"' . substr(preg_replace('/[^0-9a-f]/', '', (string)$machine_id), 0, 64) . '"%');
		$result = $seen->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		if(!$row || (int)$row['n'] == 0)
		{
			phoromatic_admin_audit::record($ctx['account'], 'agent', $ctx['system']['SystemID'], 'agent_machine_mismatch', array('subject_type' => 'system', 'subject_id' => $ctx['system']['SystemID'],
				'subject_label' => $ctx['system']['Title'], 'detail' => array('token' => $token, 'machine_id' => substr(preg_replace('/[^0-9a-f]/', '', (string)$machine_id), 0, 64), 'enrolled_machine_id' => $enrolled)));
			$w = phoromatic_server::$db->prepare('INSERT INTO phoromatic_system_warnings (AccountID, SystemID, Warning, WarningTime) VALUES (:a, :y, :w, :now)');
			$w->bindValue(':a', $ctx['account']);
			$w->bindValue(':y', $ctx['system']['SystemID']);
			$w->bindValue(':w', 'This agent token is in use on another machine (a cloned VM?). The new machine gets no work until it is enrolled again.');
			$w->bindValue(':now', phoromatic_server::current_time());
			@$w->execute();
		}
		return 'This token is in use on another machine (a cloned VM?). Re-enroll this machine.';
	}

	// ----- hello

	protected static function hello($ctx)
	{
		$body = self::json_body(self::MAX_JSON);
		self::check_body($body, 'hello_request');
		if(count($body['catalogue']) > self::MAX_CATALOGUE)
		{
			self::fail(400, 'bad_request', 'The catalogue lists more than ' . self::MAX_CATALOGUE . ' tests.');
		}
		$db = phoromatic_server::$db;
		$mismatch = self::clone_hold($ctx, $body['machine_id']) !== null;
		if(!$mismatch)
		{
			// The clone's report must not overwrite the original machine's sysinfo or catalogue
			$info = $body['system_info'];
			// What the agent can do is replaced on every hello (an agent downgraded from 0.7 to 0.6 loses its words at its next start); the
			// column exists from schema step 63, and a database that has not got it yet is left as it was
			$with_caps = phoromatic_catalog::ready();
			$stmt = $db->prepare('UPDATE phoromatic_systems SET Hardware = :hw, Software = :sw, SystemProperties = :pp, ClientVersion = :cv' . ($with_caps ? ', AgentCapabilities = :caps' : '') . ' WHERE AccountID = :a AND SystemID = :y');
			if($with_caps)
			{
				$stmt->bindValue(':caps', json_encode(self::capabilities($body['engine'])));
			}
			$stmt->bindValue(':hw', self::text($info['summary']['hardware'], 2000));
			$stmt->bindValue(':sw', self::text($info['summary']['software'], 2000));
			// benchy_agent says the agent has introduced itself (poll asks for a hello until it has); both are arrays of arrays, which is what the
			// system page's properties block can print
			$stmt->bindValue(':pp', json_encode(array('benchy_system_info' => $info, 'benchy_agent' => array('hello_on' => phoromatic_server::current_time(), 'kept_run_dirs' => (int)$body['kept_run_dirs'], 'may_restart' => isset($body['may_restart']) && $body['may_restart'] === true, 'not_set_up_reason' => isset($body['engine']['not_set_up_reason']) && preg_match('/^[a-z0-9_]{1,40}\z/', (string)$body['engine']['not_set_up_reason']) === 1 ? $body['engine']['not_set_up_reason'] : null))));
			$stmt->bindValue(':cv', 'benchy-native ' . self::text($body['engine']['version'], 40));
			$stmt->bindValue(':a', $ctx['account']);
			$stmt->bindValue(':y', $ctx['system']['SystemID']);
			@$stmt->execute();
			if(@$db->exec('BEGIN IMMEDIATE') !== false)
			{
				$ok = true;
				$del = $db->prepare('DELETE FROM phoromatic_system_catalogue WHERE AccountID = :a AND SystemID = :y');
				$del->bindValue(':a', $ctx['account']);
				$del->bindValue(':y', $ctx['system']['SystemID']);
				$ok = @$del->execute() !== false;
				$refused = array();
				foreach($body['catalogue'] as $test)
				{
					$json = json_encode($test, JSON_INVALID_UTF8_SUBSTITUTE);
					if($json === false || strlen($json) > 65535)
					{
						continue;
					}
					// A choice with nothing to choose from can never be given a valid value, so a schedule could never use the test: it is
					// not stored, and the system page says so
					foreach($test['options'] as $option)
					{
						if($option['kind'] === 'choice' && empty($option['choices']))
						{
							$refused[] = $test['test']['ref'];
							continue 2;
						}
					}
					$ins = $db->prepare('INSERT OR IGNORE INTO phoromatic_system_catalogue (AccountID, SystemID, Ref, Version, TestJSON, ReportedOn) VALUES (:a, :y, :r, :v, :j, :now)');
					$ins->bindValue(':a', $ctx['account']);
					$ins->bindValue(':y', $ctx['system']['SystemID']);
					$ins->bindValue(':r', $test['test']['ref']);
					$ins->bindValue(':v', (string)$test['test']['version']);
					$ins->bindValue(':j', $json);
					$ins->bindValue(':now', phoromatic_server::current_time());
					$ok = $ok && @$ins->execute() !== false;
				}
				@$db->exec($ok ? 'COMMIT' : 'ROLLBACK');
				if($ok && !empty($refused))
				{
					self::warn($ctx['account'], $ctx['system']['SystemID'], 'These tests were left out of the catalogue because an option of theirs is a choice with no choices: ' . self::text(implode(', ', array_slice($refused, 0, 10)), 300));
				}
			}
		}
		if(!$mismatch)
		{
			self::touch_system($ctx);
		}
		$reply = array('system' => array('id' => $ctx['system']['SystemID'], 'title' => (string)$ctx['system']['Title'],
			'policy' => $ctx['system']['EnginePolicy'] === 'native' ? 'native' : 'pts', 'approved' => (int)$ctx['system']['State'] == 1),
			'poll_interval_s' => self::POLL_INTERVAL, 'mirrors' => self::mirrors(), 'auth' => array('bearer'), 'settings' => new stdClass());
		// The signed catalog's tiers go to an approved system only (server design 4.3); with none to offer the key is absent
		if((int)$ctx['system']['State'] == 1 && ($tiers = phoromatic_catalog::hello_tiers($ctx['account'], in_array('catalog_named_v1', self::capabilities($body['engine']), true))) !== null)
		{
			$reply['catalog'] = $tiers;
		}
		// The engine this server holds, to an approved system (U1: what is available; the minimum and the hold are U2)
		if((int)$ctx['system']['State'] == 1 && ($available = phoromatic_engine_store::available()) !== null)
		{
			$reply['engine'] = array('available' => $available);
		}
		self::reply(200, self::envelope($reply));
	}
	// The capability words of a hello (server design 5.1): lowercase words only, no repeats, at most 64
	protected static function capabilities($engine)
	{
		$out = array();
		foreach(isset($engine['capabilities']) && is_array($engine['capabilities']) ? $engine['capabilities'] : array() as $word)
		{
			if(is_string($word) && preg_match('/^[a-z0-9_]{1,40}\z/', $word) === 1 && !in_array($word, $out, true))
			{
				$out[] = $word;
				if(count($out) >= 64)
				{
					break;
				}
			}
		}
		return $out;
	}
	// Download mirrors the server offers: https only, and only on the server's own host (an agent drops anything else, so the server
	// never offers it). The list is the v2_mirrors server setting.
	public static function mirrors()
	{
		$host = isset($_SERVER['HTTP_HOST']) ? strtolower(preg_replace('/:\d+\z/', '', $_SERVER['HTTP_HOST'])) : '';
		$configured = phoromatic_server::read_setting('v2_mirrors');
		$out = array();
		foreach(is_array($configured) ? $configured : array() as $url)
		{
			if(is_string($url) && preg_match('#^https://([^/@\s;:]+)(:\d+)?(/[^\s;]*)?\z#', $url, $m) === 1 && strtolower($m[1]) === $host)
			{
				$out[] = $url;
			}
		}
		return $out;
	}

	// ----- poll and the job

	protected static function sys_env($sys_row)
	{
		// The system's variables, each as BENCHY_VAR_<NAME>; nothing else (the engine accepts nothing else from a server). Values lose
		// CR, LF and DEL (a line break would split the variable list the old client reads), and the lot is capped at 32 KiB.
		$env = array();
		$total = 0;
		foreach(explode(';', (string)$sys_row['SystemVariables']) as $pair)
		{
			if(($eq = strpos($pair, '=')) === false)
			{
				continue;
			}
			$name = strtoupper(ltrim(trim(substr($pair, 0, $eq)), '.'));
			$value = str_replace(array("\r", "\n", "\x7f"), '', substr($pair, $eq + 1));
			if(preg_match('/^[A-Z0-9_]{1,64}\z/', $name) === 1 && strlen($value) <= 4096 && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $value) && $total + strlen($name) + strlen($value) <= 32768)
			{
				$env['BENCHY_VAR_' . $name] = $value;
				$total += strlen($name) + strlen($value);
			}
		}
		return array_slice($env, 0, 62, true);
	}
	protected static function poll($ctx)
	{
		$body = self::json_body(self::MAX_JSON);
		self::check_body($body, 'poll_request');
		$sys = $ctx['system'];
		$busy = $body['state'] === 'busy';
		$hold = self::clone_hold($ctx, $body['machine_id']);
		$is_clone = $hold !== null;
		$job = null;
		if($hold === null && $sys['EnginePolicy'] !== 'native')
		{
			$hold = 'This system is set to the PTS engine.';
		}
		else if($hold === null && $busy)
		{
			$hold = 'Busy with a local run.';
		}
		else if($hold === null && (int)$sys['MaintenanceMode'] == 1)
		{
			$hold = 'This system is in maintenance mode.';
		}
		else if($hold === null && phoromatic_loops::open_on_pc($ctx['account'], $sys['SystemID']) !== null)
		{
			// Baseline mode: a loop is open on this PC, so no job disturbs it; the loop's own deadline ends the hold at the latest
			$hold = 'A Baseline mode loop is open on this PC, so no job is started until it ends.';
		}
		$props = json_decode((string)$sys['SystemProperties'], true);
		$has_info = is_array($props) && isset($props['benchy_agent']) && is_array($props['benchy_agent']) && isset($props['benchy_agent']['hello_on']);
		// The catalog changed after this system's last hello (an import, a repair): it says hello again before any job, so that a schedule
		// pinned to the new version doesn't reach an agent that hasn't refreshed (server design 5.3)
		$catalog_stale = !$is_clone && $has_info && phoromatic_native_admin::has_capability($sys, 'catalog_v1') && phoromatic_catalog::changed_since(phoromatic_catalog::state_row()['ChangedOn'], $props['benchy_agent']['hello_on']);
		if($hold === null && $catalog_stale)
		{
			$hold = 'Refreshing the test catalog before the next job.';
		}
		// The person at the machine clicked "Approve scheduled run" for a schedule (the agent carries it on every poll while its ready file lives)
		phoromatic_catalog_sched::$ready_schedule = isset($body['ready_for_approval']['schedule_id']) ? (int)$body['ready_for_approval']['schedule_id'] : null;
		phoromatic_catalog_sched::$first_hold = null;
		if($hold === null)
		{
			$job = self::issue($ctx, $body, $hold);
		}
		// engine 0.14.2: an unattended agent whose home or binary fails its check polls busy with that reason word and runs nothing
		$refused = array('home_not_protected' => 'its agent folder can be changed by a non-administrator', 'binary_not_protected' => 'its engine file can be changed by a non-administrator');
		if($busy && is_string($body['busy_reason']) && isset($refused[$body['busy_reason']]))
		{
			$task = 'Refusing jobs: ' . $refused[$body['busy_reason']] . '. Use Repair permissions in the client on that machine.';
		}
		else
		{
			$task = $busy ? 'Busy with a local run' . ($body['busy_reason'] ? ': ' . self::text($body['busy_reason'], 100) : '') : ($job === null && $body['current_job'] === null ? 'Idle (native agent)' : null);
		}
		if($hold !== null && $job === null && !$busy && $body['current_job'] === null)
		{
			$task = 'Idle: ' . self::text($hold, 100);
		}
		if(!$is_clone)
		{
			// a clone sharing the token is not the system: its polls must not make the real machine look alive (or change what it is doing)
			self::touch_system($ctx, $task);
		}
		$reply = array('job' => $job, 'hold' => $job === null ? $hold : null, 'poll_interval_s' => self::POLL_INTERVAL, 'rehello' => !$has_info || ($catalog_stale && !$is_clone));
		// what the tray offers when the hold is about an acceptance (6.6 rule B)
		$first = phoromatic_catalog_sched::$first_hold;
		$pending = null;
		if($job === null && !$is_clone && !$busy && $sys['EnginePolicy'] === 'native')
		{
			// 0.16.1: the tray learns what is waiting for an acceptance between runs too, not only while a schedule is due;
			// 0.16.2: and while one is due it is the same list (every schedule's tests), not only the due schedule's
			$row = phoromatic_server::$db->querySingle('SELECT * FROM phoromatic_systems WHERE AccountID = \'' . SQLite3::escapeString($ctx['account']) . '\' AND SystemID = \'' . SQLite3::escapeString($sys['SystemID']) . '\'', true);
			$pending = is_array($row) ? phoromatic_catalog_sched::acceptance_pending($ctx['account'], $row) : null;
			if($pending !== null)
			{
				unset($pending['schedules']);
			}
		}
		if($job === null && $first !== null && $first['detail'] !== null && $hold === $first['text'])
		{
			$reply['hold_detail'] = $first['detail']['kind'] === 'acceptance_needed' && $pending !== null ? $pending : $first['detail'];
		}
		else if($pending !== null)
		{
			$reply['hold_detail'] = $pending;
		}
		self::reply(200, self::envelope($reply));
	}
	// The job to hand out (an array in the shape of job in the schema) or null, with $hold saying why when there is a reason.
	protected static function issue($ctx, $body, &$hold)
	{
		$db = phoromatic_server::$db;
		$account = $ctx['account'];
		$system_id = $ctx['system']['SystemID'];
		$sys = phoromatic_server::$db->querySingle('SELECT * FROM phoromatic_systems WHERE AccountID = \'' . SQLite3::escapeString($account) . '\' AND SystemID = \'' . SQLite3::escapeString($system_id) . '\'', true);
		$issue = null;
		if($sys['BenchID'] !== null)
		{
			// Opens the transaction that stays open until issue_finish(), so a task issue serialises against a swap
			$issue = phoromatic_bench::issue_begin($account, $sys, $sys['SystemProperties'], $sys['Hardware']);
			if(empty($issue['tx']))
			{
				$hold = $issue['hold'];
				return null;
			}
		}
		else if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			$hold = 'The server is busy; trying again later.';
			return null;
		}
		$dummy = array('phoromatic' => array('system_id' => $system_id, 'server_core_version' => defined('PTS_CORE_VERSION') ? PTS_CORE_VERSION : 0));
		$end = function($task_issued) use ($db, $issue, $account, $system_id, &$dummy, &$hold) {
			// Commits (the bench path through its own function, which also records the task snapshot)
			if($issue !== null)
			{
				$i = $issue;
				phoromatic_bench::issue_finish($account, $system_id, $i, $dummy, $task_issued);
				return isset($dummy['phoromatic']['task']) && $dummy['phoromatic']['task'] === 'idle' ? false : true;
			}
			if(@$db->exec('COMMIT') === false)
			{
				@$db->exec('ROLLBACK');
				return false;
			}
			return true;
		};

		// A job this system still holds is re-sent; one it no longer reports is lost
		$current = $body['current_job'];
		$live = $db->prepare('SELECT * FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y AND State IN (\'issued\', \'running\') ORDER BY JobID');
		$live->bindValue(':a', $account);
		$live->bindValue(':y', $system_id);
		$result = $live->execute();
		$rows = array();
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			$rows[] = $row;
		}
		foreach($rows as $row)
		{
			if($current !== null && (int)$current['id'] === (int)$row['JobID'])
			{
				$end(false);
				// decoded as objects, so an empty options or environment object stays one
				$again = json_decode($row['PayloadJSON']);
				if(is_object($again))
				{
					unset($again->_deviation);
				}
				return $again;
			}
			self::end_job($row, 'lost', 'The agent did not report it as its current job.');
			if(self::lost_count($row) >= 2)
			{
				self::warn($account, $system_id, 'A job was lost twice for ' . $row['Title'] . '; its trigger is no longer retried.');
			}
		}
		if($current !== null)
		{
			$hold = 'Waiting for the agent to finish its previous job.';
			$end(false);
			return null;
		}
		if($issue !== null && $issue['hold'] !== null)
		{
			$hold = $issue['hold'];
			$end(false);
			return null;
		}
		$schedule = phoromatic_server::system_check_for_open_schedule_run($account, $system_id, 0, $sys, true, 'native');
		if(!$schedule)
		{
			// Nothing to issue; when a due schedule was skipped by a rule of the catalog (6.4), the first reason is the system's hold text
			if(phoromatic_catalog_sched::$first_hold !== null)
			{
				$hold = phoromatic_catalog_sched::$first_hold['text'];
			}
			$end(false);
			return null;
		}
		$trigger = isset($schedule['Trigger']) ? $schedule['Trigger'] : date('Y-m-d');
		$bench = null;
		$session_id = null;
		if($issue !== null && $issue['session'])
		{
			$s = $issue['session'];
			$session_id = (int)$s['SessionID'];
			$bench = array('session' => $session_id, 'component' => array('label' => $s['PrimaryLabel'], 'class' => $s['Class']), 'bench' => array('id' => (int)$issue['bench']['BenchID'], 'title' => $issue['bench']['Title']));
		}
		$title = self::job_title($schedule['Title'], $trigger, $session_id === null ? '' : ' - S' . $session_id);
		// B10 Phase 4: a restart-loop schedule starts the loop at the PC and names no test, so an agent that doesn't know the job fails it without running anything
		$loop_plan = phoromatic_loop_starts::plan($account, (int)$schedule['ScheduleID']);
		$tests = array();
		// The schedule's native rows with each suite it holds replaced by its members (catalog suites, section 5); a test two rows share is carried once
		foreach($loop_plan !== null ? array() : phoromatic_native_suites::expanded_rows($account, (int)$schedule['ScheduleID']) as $row)
		{
			$options = json_decode($row['OptionsJSON'], true);
			$test = array('ref' => $row['Ref'], 'format' => 'native', 'options' => is_array($options) && !empty($options) ? $options : new stdClass());
			// a pinned version goes to the agent as job_test.version; rule 1 of 6.4 kept the schedule from any agent without catalog_v1
			if($row['Version'] !== null && phoromatic_catalog_sched::valid_version($row['Version']))
			{
				$test['version'] = $row['Version'];
			}
			$tests[] = $test;
		}
		if(empty($tests) && $loop_plan === null)
		{
			$end(false);
			return null;
		}
		$kind = $loop_plan === null ? 'schedule' : 'loop_start';
		$env = $loop_plan === null ? self::sys_env($sys) : array();   // the loop is started by the app at the PC: a job's variables don't reach it
		if($session_id !== null)
		{
			$env['BENCHY_BENCH_SESSION'] = (string)$session_id;
			$env['BENCHY_BENCH_COMPONENT'] = phoromatic_bench::env_value($issue['session']['Label']);
		}
		$job = array('id' => 0, 'kind' => $kind, 'title' => $title, 'identifier' => (string)$trigger, 'description' => trim((string)$schedule['Description']) !== '' ? (string)$schedule['Description'] : 'A Phoromatic run.',
			'schedule' => array('id' => (int)$schedule['ScheduleID'], 'trigger' => (string)$trigger), 'tests' => $tests, 'environment' => empty($env) ? new stdClass() : $env, 'bench' => $bench);
		if($loop_plan !== null)
		{
			$job['loop_start'] = array('suite_id' => $loop_plan['suite_id'], 'revision' => $loop_plan['revision']);
			phoromatic_loop_starts::forget_waiting($account, $system_id, $schedule['ScheduleID'], $trigger);
		}
		// a backing schedule's job carries its ticket, so the result is filed under it
		$ticket_id = phoromatic_tickets::is_backing($schedule) ? (int)$schedule['TicketID'] : null;
		$ins = $db->prepare('INSERT INTO phoromatic_v2_jobs (AccountID, SystemID, Kind, ScheduleID, TicketID, Trigger, Title, PayloadJSON, State, BenchSessionID, IssuedOn) VALUES (:a, :y, :kind, :s, :tid, :t, :title, \'{}\', \'issued\', :b, :now)');
		foreach(array(':a' => $account, ':kind' => $kind, ':y' => $system_id, ':s' => (int)$schedule['ScheduleID'], ':tid' => $ticket_id, ':t' => (string)$trigger, ':title' => $title, ':b' => $session_id, ':now' => phoromatic_server::current_time()) as $k => $v)
		{
			$ins->bindValue($k, $v);
		}
		$ok = @$ins->execute() !== false;
		if($ok)
		{
			$job['id'] = (int)$db->lastInsertRowID();
			$upd = $db->prepare('UPDATE phoromatic_v2_jobs SET PayloadJSON = :p WHERE JobID = :id');
			// The bench's constant-part deviation as it is now is kept with the job (not in what the agent is sent): a result that comes in late is
			// filed with the drift of the job's own time, not of the day it arrives
			$kept = $session_id === null ? $job : $job + array('_deviation' => phoromatic_bench::notice_fields(phoromatic_bench::drift_state($sys['BenchDrift'])));
			$upd->bindValue(':p', json_encode($kept, JSON_UNESCAPED_SLASHES));
			$upd->bindValue(':id', $job['id']);
			$ok = @$upd->execute() !== false;
		}
		if($ok && $issue === null)
		{
			$c = $db->prepare('UPDATE phoromatic_systems SET CurrentTask = :task WHERE AccountID = :a AND SystemID = :y');
			$c->bindValue(':task', 'Issued: ' . self::text($title, 100));
			$c->bindValue(':a', $account);
			$c->bindValue(':y', $system_id);
			@$c->execute();
		}
		if(!$ok)
		{
			@$db->exec('ROLLBACK');
			if($issue !== null)
			{
				$i = $issue;
				phoromatic_bench::issue_finish($account, $system_id, $i, $dummy, false);
			}
			$hold = 'The job could not be recorded on the server; trying again later.';
			return null;
		}
		if(!$end(true))
		{
			$hold = $issue !== null && isset($dummy['phoromatic']['response']) ? $dummy['phoromatic']['response'] : 'The job could not be recorded on the server; trying again later.';
			return null;
		}
		return $job;
	}
	protected static function warn($account, $system_id, $text)
	{
		$w = phoromatic_server::$db->prepare('INSERT INTO phoromatic_system_warnings (AccountID, SystemID, Warning, WarningTime) VALUES (:a, :y, :w, :now)');
		$w->bindValue(':a', $account);
		$w->bindValue(':y', $system_id);
		$w->bindValue(':w', $text);
		$w->bindValue(':now', phoromatic_server::current_time());
		@$w->execute();
	}
	protected static function lost_count($job)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT COUNT(*) AS n FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y AND ScheduleID = :s AND Trigger = :t AND State = \'ended\' AND EndStatus = \'lost\' AND BenchSessionID IS :b');
		$stmt->bindValue(':b', $job['BenchSessionID'] === null ? null : (int)$job['BenchSessionID']);
		$stmt->bindValue(':a', $job['AccountID']);
		$stmt->bindValue(':y', $job['SystemID']);
		$stmt->bindValue(':s', (int)$job['ScheduleID']);
		$stmt->bindValue(':t', $job['Trigger']);
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		return $row ? (int)$row['n'] : 0;
	}
	// Ends a job and lets go of its bench task snapshot (a task that is over blocks no swap)
	protected static function end_job($job, $status, $reason, $run = null, $deferred_kind = null)
	{
		// DeferredKind (schema step 63) is what a deferred job was waiting for; a database without the column keeps the job as before
		$kind_sql = $deferred_kind !== null && phoromatic_catalog::ready() ? ', DeferredKind = :kind' : '';
		$sql = 'UPDATE phoromatic_v2_jobs SET State = \'ended\', EndStatus = :s, EndReason = :r, EndedOn = :now' . $kind_sql . '%s WHERE JobID = :id AND State <> \'ended\'';
		$ok = false;
		// A run id that is already another job's must not stop the job ending (the agent would retry the end for ever): end it without
		foreach($run !== null ? array(true, false) : array(false) as $with_run)
		{
			$stmt = phoromatic_server::$db->prepare(sprintf($sql, $with_run ? ', RunID = COALESCE(RunID, :run)' : ''));
			$stmt->bindValue(':s', $status);
			$stmt->bindValue(':r', $reason === null ? null : self::text($reason, 300));
			$stmt->bindValue(':now', phoromatic_server::current_time());
			if($kind_sql !== '')
			{
				$stmt->bindValue(':kind', $deferred_kind);
			}
			if($with_run)
			{
				$stmt->bindValue(':run', $run);
			}
			$stmt->bindValue(':id', (int)$job['JobID']);
			$ok = @$stmt->execute() !== false;
			if($ok)
			{
				break;
			}
			if(phoromatic_server::$db->lastErrorCode() == 5)
			{
				// SQLITE_BUSY after the whole busy timeout; trying again without the run id would only wait as long again
				return 'busy';
			}
		}
		if($ok)
		{
			self::release_snapshot($job);
		}
		return $ok;
	}
	// The bench task snapshot of a job that is over is let go, unless a newer job of the system is under way: that one's snapshot is
	// recorded under the same session id, and a late end or upload of the old job must not clear it
	protected static function release_snapshot($job)
	{
		if($job['BenchSessionID'] === null)
		{
			return;
		}
		$stmt = phoromatic_server::$db->prepare('SELECT COUNT(*) AS n FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y AND State IN (\'issued\', \'running\') AND JobID <> :id');
		$stmt->bindValue(':a', $job['AccountID']);
		$stmt->bindValue(':y', $job['SystemID']);
		$stmt->bindValue(':id', (int)$job['JobID']);
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		if($row && (int)$row['n'] == 0)
		{
			phoromatic_bench::task_completed($job['AccountID'], $job['SystemID'], (int)$job['BenchSessionID']);
		}
	}
	// Whether a trigger of a schedule has been used up for a system by native jobs (the v1 rules, a stored result or a skip, are the
	// caller's): a run that reached its end, a job the person stopped on the machine (local_cancel), or two jobs that died without one.
	// A job the agent deferred, or that was stopped for the agent's own reasons, never counts.
	public static function trigger_consumed($account_id, $system_id, $schedule_id, $trigger)
	{
		$bench = phoromatic_server::bench_state_for_system($account_id, $system_id);
		$session = $bench && $bench['session'] !== null ? (int)$bench['session'] : null;
		$stmt = phoromatic_server::$db->prepare('SELECT Kind, EndStatus, EndReason, RunEnded, UploadID FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y AND ScheduleID = :s AND Trigger = :t AND State = \'ended\'' . ($session !== null ? ' AND BenchSessionID = :b' : ''));
		if($stmt === false)
		{
			return false;
		}
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':y', $system_id);
		$stmt->bindValue(':s', (int)$schedule_id);
		$stmt->bindValue(':t', (string)$trigger);
		if($session !== null)
		{
			$stmt->bindValue(':b', $session);
		}
		$result = $stmt->execute();
		$died = 0;
		while($result && $row = $result->fetchArray(SQLITE3_ASSOC))
		{
			// a restart loop's start is answered once: started, refused, too late, or failed by an agent that doesn't know it
			if($row['Kind'] === 'loop_start' && in_array($row['EndStatus'], array('loop_started', 'refused', 'not_started', 'failed'), true))
			{
				return true;
			}
			if(in_array($row['EndStatus'], array('ok', 'partial', 'failed'), true))
			{
				if((int)$row['RunEnded'] == 1 || $row['UploadID'] !== null)
				{
					return true;
				}
				$died++;
			}
			else if($row['EndStatus'] === 'cancelled' && $row['EndReason'] === 'local_cancel')
			{
				return true;
			}
			else if($row['EndStatus'] === 'lost')
			{
				$died++;
			}
		}
		return $died >= 2;
	}

	// ----- a job's own calls

	protected static function job_for($ctx, $job_id)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT * FROM phoromatic_v2_jobs WHERE JobID = :id');
		$stmt->bindValue(':id', (int)$job_id);
		$result = $stmt->execute();
		$job = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		// Another account's job is a job that does not exist: ids must reveal nothing across accounts. Nor does a loop start that was never issued (a note for the schedule's page).
		if(!$job || $job['AccountID'] !== $ctx['account'] || $job['State'] === 'waiting' || $job['EndStatus'] === 'not_started')
		{
			self::fail(404, 'not_found', 'No such job.');
		}
		if($job['SystemID'] !== $ctx['system']['SystemID'])
		{
			self::fail(409, 'job_not_yours', 'That job belongs to another system.');
		}
		return $job;
	}
	protected static function events_path($job, $name = '.events.jsonl')
	{
		$dir = phoromatic_server::phoromatic_account_system_path($job['AccountID'], $job['SystemID']) . 'jobs/';
		pts_file_io::mkdir($dir);
		return $dir . (int)$job['JobID'] . $name;
	}
	protected static function events($ctx, $job)
	{
		$body = self::json_body(self::MAX_JSON);
		self::check_body($body, 'events_request');
		if($job['State'] === 'ended')
		{
			self::fail(409, 'job_ended', 'That job has ended.');
		}
		$db = phoromatic_server::$db;
		$file = self::events_path($job);
		$seen = array();
		$size = is_file($file) ? filesize($file) : 0;
		if($size > 0 && !empty($body['events']))
		{
			foreach(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line)
			{
				$e = json_decode($line, true);
				if(is_array($e) && isset($e['seq']))
				{
					$seen[(isset($e['run']) ? $e['run'] : '') . '|' . $e['seq']] = true;
				}
			}
		}
		$append = '';
		$run_id = $job['RunID'];
		$run_ended = false;
		$awaiting = false;
		$last_test = null;
		$estimate = null;
		foreach($body['events'] as $e)
		{
			$key = (isset($e['run']) && is_string($e['run']) ? $e['run'] : '') . '|' . $e['seq'];
			if(isset($seen[$key]))
			{
				continue;
			}
			$seen[$key] = true;
			$line = json_encode($e, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
			if($size + strlen($append) + strlen($line) <= self::MAX_EVENTS_FILE)
			{
				$append .= $line;
			}
			$type = $e['type'];
			$run = isset($e['run']) && is_string($e['run']) ? $e['run'] : null;
			if($type === 'hello' && $run !== null && $run_id === null && preg_match('/^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}\z/', $run) === 1 && (!isset($e['command']) || $e['command'] === 'benchmark'))
			{
				$run_id = $run;
			}
			if($type === 'run_end' && $run !== null && $run === $run_id)
			{
				$run_ended = true;
			}
			if($type === 'test_start' && isset($e['test']['ref'], $e['index'], $e['total']))
			{
				$last_test = $e;
			}
			// The child at the desk is waiting for a person to approve an administrator run (6.6 rule D): the system's task says so
			if($type === 'log' && isset($e['detail']['kind']) && $e['detail']['kind'] === 'awaiting_approval')
			{
				$awaiting = true;
			}
			if($type === 'run_plan' && isset($e['estimated_total_s']) && is_numeric($e['estimated_total_s']))
			{
				$estimate = (int)ceil($e['estimated_total_s'] / 60);
			}
		}
		if($append !== '')
		{
			@file_put_contents($file, $append, FILE_APPEND | LOCK_EX);
		}
		$set = 'LastContactOn = :now, State = \'running\'';
		if($run_id !== null && $job['RunID'] === null)
		{
			$set .= ', RunID = :run';
		}
		if($run_ended)
		{
			$set .= ', RunEnded = 1';
		}
		$stmt = $db->prepare('UPDATE phoromatic_v2_jobs SET ' . $set . ' WHERE JobID = :id AND State <> \'ended\'');
		$stmt->bindValue(':now', phoromatic_server::current_time());
		if($run_id !== null && $job['RunID'] === null)
		{
			$stmt->bindValue(':run', $run_id);
		}
		$stmt->bindValue(':id', (int)$job['JobID']);
		if(@$stmt->execute() === false && $run_id !== null && $job['RunID'] === null)
		{
			// the run id is already another job's: keep this job's own record without it
			$plain = $db->prepare('UPDATE phoromatic_v2_jobs SET LastContactOn = :now, State = \'running\'' . ($run_ended ? ', RunEnded = 1' : '') . ' WHERE JobID = :id AND State <> \'ended\'');
			$plain->bindValue(':now', phoromatic_server::current_time());
			$plain->bindValue(':id', (int)$job['JobID']);
			@$plain->execute();
		}
		// The system page's status follows the run: written when the test (or the percentage) changes, and always when the run ends
		$task = null;
		$extra = '';
		if($run_ended)
		{
			$task = 'Finishing ' . self::text($job['Title'], 80);
		}
		else if($last_test !== null)
		{
			$task = 'Running ' . self::text($last_test['test']['ref'], 80) . ' (' . (int)$last_test['index'] . ' of ' . (int)$last_test['total'] . ')';
			if((int)$last_test['total'] > 0)
			{
				$percent = (int)round(max(0, (int)$last_test['index'] - 1) * 100 / (int)$last_test['total']);
				if($task !== $ctx['system']['CurrentTask'] || (int)$ctx['system']['TaskPercentComplete'] !== $percent)
				{
					$extra = ', TaskPercentComplete = ' . $percent;
				}
			}
			if($task === $ctx['system']['CurrentTask'])
			{
				$task = null;
			}
		}
		if($awaiting && !$run_ended)
		{
			$task = 'Waiting for administrator approval at the machine';
		}
		if($estimate !== null)
		{
			$extra .= ', EstimatedTimeForTask = ' . (int)$estimate;
		}
		self::touch_system($ctx, $task, $extra);
		self::reply(200, self::envelope(array('ok' => true, 'cancel' => false)));
	}
	protected static function end($ctx, $job)
	{
		$body = self::json_body(self::MAX_JSON);
		self::check_body($body, 'end_request');
		self::$checking = false;
		// B10 Phase 4: a restart loop's start ends 'loop_started' (with the loop's key) or 'refused' (with a reason code); no other job does
		$reason = $body['reason'];
		$loop_key = null;
		if($body['status'] === 'loop_started' || $body['status'] === 'refused')
		{
			if($job['Kind'] !== 'loop_start')
			{
				self::fail(400, 'bad_request', 'Only a loop start ends that way.');
			}
			if($body['status'] === 'refused')
			{
				$reason = phoromatic_loops::reason_code($reason);
			}
			else
			{
				$loop_key = isset($body['loop']) ? (string)$body['loop'] : '';
				if(preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{5,63}\z/', $loop_key) !== 1)
				{
					self::fail(400, 'bad_request', 'A started loop is named by its key.');
				}
			}
		}
		if($job['State'] !== 'ended')
		{
			$ended = self::end_job($job, $body['status'], $reason, $body['run'], $body['status'] === 'deferred' && isset($body['deferred_kind']) ? $body['deferred_kind'] : null);
			if($ended === 'busy')
			{
				// the database stayed locked for the whole busy timeout: not the end's fault, the agent should try again
				self::fail(503, 'server_error', 'The server is busy; try again.');
			}
			if(!$ended)
			{
				// the update itself was refused (not a busy database: that would have waited): a retry would be refused too
				self::fail(409, 'job_ended', 'The job could not be ended.');
			}
			if($loop_key !== null)
			{
				$k = phoromatic_server::$db->prepare('UPDATE phoromatic_v2_jobs SET LoopKey = COALESCE(LoopKey, :k) WHERE JobID = :id AND AccountID = :a');
				$k->bindValue(':k', $loop_key);
				$k->bindValue(':a', $job['AccountID']);
				$k->bindValue(':id', (int)$job['JobID']);
				@$k->execute();
			}
		}
		// A repeat of the same end (or an end after the server marked the job lost) is answered the same way: ok
		self::touch_system($ctx, 'Idle (native agent)', ', TaskPercentComplete = 0');
		self::reply(200, self::envelope(array('ok' => true)));
	}
	// The text of each named part of a multipart upload (a plain form field is taken too), null when it is missing, with the answers every upload route
	// gives: 413 for a part over the PHP limits, 500 when the server could not keep it, 413 or 400 when there is no `result` part
	protected static function upload_parts($names)
	{
		$out = array();
		foreach($names as $part)
		{
			$text = null;
			if(isset($_FILES[$part]))
			{
				$f = $_FILES[$part];
				if(is_array($f['error']) || $f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE)
				{
					self::fail(413, 'too_large', 'The ' . $part . ' part is too large.');
				}
				if($f['error'] === UPLOAD_ERR_NO_TMP_DIR || $f['error'] === UPLOAD_ERR_CANT_WRITE || $f['error'] === UPLOAD_ERR_EXTENSION)
				{
					// the server's trouble, not the agent's: a 5xx is retried, a 400 would be given up on
					self::fail(500, 'server_error', 'The server could not keep the uploaded ' . $part . ' part (its temporary directory is missing, full or not writable).');
				}
				if($f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']))
				{
					$text = file_get_contents($f['tmp_name'], false, null, 0, self::MAX_RESULT + 1);
				}
			}
			else if(isset($_POST[$part]) && is_string($_POST[$part]))
			{
				$text = $_POST[$part];
			}
			$out[$part] = $text;
		}
		if($out['result'] === null && isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > self::postmax())
		{
			self::fail(413, 'too_large', 'The upload is larger than this server accepts (' . self::postmax() . ' bytes).');
		}
		if($out['result'] === null)
		{
			self::fail(400, 'bad_request', 'A multipart body with a result part is required.');
		}
		return $out;
	}
	protected static function result($ctx, $job)
	{
		$parts = self::upload_parts(array('result', 'events'));
		$raw = $parts['result'];
		$events_gz = $parts['events'];
		if($events_gz !== null && strlen($events_gz) > self::MAX_EVENTS_FILE)
		{
			self::fail(413, 'too_large', 'The events part is larger than ' . self::MAX_EVENTS_FILE . ' bytes.');
		}
		if(strlen($raw) > self::MAX_RESULT)
		{
			self::fail(413, 'too_large', 'The result is larger than ' . self::MAX_RESULT . ' bytes.');
		}
		$data = json_decode($raw, true, 64);
		if(!is_array($data))
		{
			self::fail(400, 'bad_request', 'The result part is not JSON.');
		}
		$run = isset($data['runs'][0]['run']) && is_string($data['runs'][0]['run']) ? $data['runs'][0]['run'] : null;

		// A second upload for the same run returns the first reply (an agent retries freely)
		if($job['UploadID'] !== null)
		{
			if($run === null || $run !== $job['RunID'])
			{
				self::fail(422, 'result_invalid', 'This job already has a result, for another run.');
			}
			self::reply(200, self::envelope(self::result_reply($job['AccountID'], (int)$job['UploadID'])));
		}
		if($job['State'] === 'ended' && !in_array($job['EndStatus'], array('ok', 'partial', 'failed', 'lost'), true))
		{
			self::fail(409, 'job_ended', 'That job has ended without a run.');
		}
		$problems = self::result_problems($data, $job, $raw);
		if(!empty($problems))
		{
			self::fail(422, 'result_invalid', implode('; ', $problems));
		}
		self::$checking = false;
		if($job['RunID'] === null)
		{
			// a run id that is already another job's of this system cannot be this job's
			$clash = phoromatic_server::$db->prepare('SELECT JobID FROM phoromatic_v2_jobs WHERE AccountID = :a AND SystemID = :y AND RunID = :r AND JobID <> :id');
			$clash->bindValue(':a', $job['AccountID']);
			$clash->bindValue(':y', $job['SystemID']);
			$clash->bindValue(':r', $run);
			$clash->bindValue(':id', (int)$job['JobID']);
			$cr = $clash->execute();
			if($cr && $cr->fetchArray(SQLITE3_ASSOC))
			{
				self::fail(422, 'result_invalid', 'The run ' . $run . ' belongs to another job of this system');
			}
		}
		$payload = json_decode($job['PayloadJSON'], true);
		$catalogue = array();
		$c = phoromatic_server::$db->prepare('SELECT Ref, TestJSON FROM phoromatic_system_catalogue WHERE AccountID = :a AND SystemID = :y');
		$c->bindValue(':a', $job['AccountID']);
		$c->bindValue(':y', $job['SystemID']);
		$cr = $c->execute();
		while($cr && $row = $cr->fetchArray(SQLITE3_ASSOC))
		{
			$t = json_decode($row['TestJSON'], true);
			if(is_array($t) && isset($t['title']) && is_string($t['title']))
			{
				$catalogue[$row['Ref']] = $t['title'];
			}
		}
		self::$checking = true;
		$converted = phoromatic_native_result::convert($data, array('title' => $job['Title'], 'identifier' => isset($payload['identifier']) ? $payload['identifier'] : $job['Trigger'],
			'description' => isset($payload['description']) ? $payload['description'] : '', 'catalogue' => $catalogue));
		self::$checking = false;
		if(!$converted['ok'])
		{
			self::fail(422, 'result_invalid', $converted['error']);
		}
		$started = isset($data['runs'][0]['started']) ? strtotime($data['runs'][0]['started']) : false;
		$ended = isset($data['runs'][0]['ended']) ? strtotime($data['runs'][0]['ended']) : false;
		$elapsed = $started !== false && $ended !== false && $ended >= $started ? $ended - $started : 0;

		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			self::fail(503, 'server_error', 'The server is busy; try again.');
		}
		$fresh = $db->prepare('SELECT UploadID, RunID FROM phoromatic_v2_jobs WHERE JobID = :id');
		$fresh->bindValue(':id', (int)$job['JobID']);
		$fr = $fresh->execute();
		$now_row = $fr ? $fr->fetchArray(SQLITE3_ASSOC) : false;
		if($now_row && $now_row['UploadID'] !== null)
		{
			// another request of the same agent got there first
			@$db->exec('ROLLBACK');
			self::reply(200, self::envelope(self::result_reply($job['AccountID'], (int)$now_row['UploadID'])));
		}
		// A person uploaded this run by hand before the agent's own upload got here: it is that upload, not a second result
		if(phoromatic_local_results::ready() && $run !== null)
		{
			$mine = $db->prepare('SELECT UploadID FROM phoromatic_v2_local_results WHERE AccountID = :a AND SystemID = :y AND RunID = :r');
			$mine->bindValue(':a', $job['AccountID']);
			$mine->bindValue(':y', $job['SystemID']);
			$mine->bindValue(':r', $run);
			$mr = $mine->execute();
			$local = $mr ? $mr->fetchArray(SQLITE3_ASSOC) : false;
			if($local)
			{
				$link = $db->prepare('UPDATE phoromatic_v2_jobs SET UploadID = :u, RunID = COALESCE(RunID, :run), RunEnded = 1 WHERE AccountID = :a AND JobID = :id');
				$link->bindValue(':a', $job['AccountID']);
				$link->bindValue(':u', (int)$local['UploadID']);
				$link->bindValue(':run', $run);
				$link->bindValue(':id', (int)$job['JobID']);
				if(@$link->execute() === false || @$db->exec('COMMIT') === false)
				{
					@$db->exec('ROLLBACK');
					self::fail(500, 'server_error', 'The result could not be saved.');
				}
				self::release_snapshot($job);
				self::reply(200, self::envelope(self::result_reply($job['AccountID'], (int)$local['UploadID'])));
			}
		}
		$stored = phoromatic_result_ingest::store($job['AccountID'], $job['SystemID'], $converted['xml'], $job['ScheduleID'], empty($job['TicketID']) ? null : (int)$job['TicketID'], $job['Trigger'], $elapsed, false, null, $job['BenchSessionID'] === null ? null : (int)$job['BenchSessionID'], is_array($payload) && array_key_exists('_deviation', $payload) && is_array($payload['_deviation']) ? $payload['_deviation'] : false);
		$ok = $stored['ok'];
		if($ok)
		{
			// without the run id when another job got it first (the clash is checked above; this is the race)
			foreach(array(true, false) as $with_run)
			{
				$set = $db->prepare('UPDATE phoromatic_v2_jobs SET UploadID = :u' . ($with_run ? ', RunID = COALESCE(RunID, :run)' : '') . ', RunEnded = 1 WHERE JobID = :id');
				$set->bindValue(':u', (int)$stored['upload_id']);
				if($with_run)
				{
					$set->bindValue(':run', $run);
				}
				$set->bindValue(':id', (int)$job['JobID']);
				$ok = @$set->execute() !== false;
				if($ok)
				{
					break;
				}
			}
		}
		if($ok)
		{
			// a run with a Baseline mode loop object is filed under its loop in this same transaction (a repeat of this job's result answered above and never gets here)
			$ok = phoromatic_loops::record_result($job['AccountID'], $job['SystemID'], $data['runs'][0], (int)$stored['upload_id'], $job['ScheduleID']);
		}
		if(!$ok || @$db->exec('COMMIT') === false)
		{
			if($stored['ok'])
			{
				// store() wrote the composite before the job row's UPDATE or the COMMIT failed; the rows go with the rollback, and the files
				// would stay on disk for ever (the retry stores the result again under a new upload id). Deleted before the ROLLBACK, while
				// BEGIN IMMEDIATE still holds the write lock: no other upload can be given this upload id (or its folder) until then.
				phoromatic_result_ingest::discard_files($job['AccountID'], $stored['upload_id']);
			}
			@$db->exec('ROLLBACK');
			// A server-side failure is not the client's doing: 500 keeps it retryable, 422 would make the engine drop the result for good
			$server_side = $stored['ok'] || !empty($stored['server']);
			self::fail($server_side ? 500 : 422, $server_side ? 'server_error' : 'result_invalid', $server_side ? 'The result could not be saved.' : (string)$stored['error']);
		}
		self::release_snapshot($job);

		// The native original and the event stream sit next to the composite
		$dir = phoromatic_server::phoromatic_account_result_path($job['AccountID'], (int)$stored['upload_id']);
		pts_file_io::mkdir($dir);
		@file_put_contents($dir . 'result.json', $raw);
		$accumulated = self::events_path($job);
		$events_text = null;
		if($events_gz !== null && $events_gz !== '')
		{
			$events_text = @gzdecode($events_gz, self::MAX_RESULT);
		}
		if(is_string($events_text) && $events_text !== '')
		{
			@file_put_contents($dir . 'native-events.jsonl', $events_text);
			@unlink($accumulated);
		}
		else if(is_file($accumulated))
		{
			@rename($accumulated, $dir . 'native-events.jsonl');
		}
		$title = $stored['title'];
		self::reply(200, self::envelope(self::result_reply($job['AccountID'], (int)$stored['upload_id'])), array(), function() use ($job, $stored, $title) {
			phoromatic_result_ingest::notify($job['AccountID'], $job['SystemID'], $stored['upload_id'], $title, false);
		});
	}
	// ----- Baseline mode (B10)

	// POST /api/v2/loops/<id>: the PC's phase report for one of its own loops (the loop id is the engine's; the account and system are the token's). Anything an approved system's token may do: it makes the loop's row and tells its
	// phase, an iteration's outcome and a reason code from the fixed list; the server writes the sentences. The reply is {"cancel": bool}: true once an administrator pressed Cancel loop.
	protected static function loop_report($ctx, $key)
	{
		$body = self::json_body(phoromatic_loops::MAX_REPORT);
		self::check_body($body, 'loop_report_request');
		list($status, $reply) = phoromatic_loops::report($ctx['account'], $ctx['system']['SystemID'], $key, $body);
		if($status !== 200)
		{
			self::fail($status, $reply['error']['code'], $reply['error']['message']);
		}
		self::reply(200, self::envelope($reply));
	}
	// ----- a result with no job (local result upload, LU-S1)

	// POST /api/v2/results: one run that a person ran at the machine, filed under this system. The run id is the key, so a repeat is the first reply again. The
	// checks run in the order of the design (2.2); HTTPS, authentication, the tenant's state and the system's approval came before this.
	protected static function local_result($ctx)
	{
		$account = $ctx['account'];
		$system = $ctx['system']['SystemID'];
		if(!phoromatic_local_results::ready())
		{
			// the schema step is waiting (its backup could not be made, say); the agent keeps the run and tries again
			self::fail(503, 'server_error', 'The server is still upgrading its database; try again.');
		}
		if(!phoromatic_local_results::accepted($account))
		{
			self::fail(403, 'local_results_off', 'This account does not accept results that people run themselves. An administrator can allow them on the Settings page.');
		}
		if(($wait = phoromatic_local_results::rate_wait($account, $system)) !== null)
		{
			self::fail(429, 'rate_limited', 'This system has uploaded ' . phoromatic_local_results::HOURLY_CAP . ' results in the past hour. Try again later.', array('Retry-After' => (string)$wait));
		}
		$parts = self::upload_parts(array('result'));
		$raw = $parts['result'];
		if(strlen($raw) > self::MAX_RESULT)
		{
			self::fail(413, 'too_large', 'The result is larger than ' . self::MAX_RESULT . ' bytes.');
		}
		$data = json_decode($raw, true, 64);
		if(!is_array($data))
		{
			self::fail(400, 'bad_request', 'The result part is not JSON.');
		}
		self::$checking = true;
		$problems = self::result_problems($data, null, $raw);
		if(empty($problems))
		{
			$ok_entries = 0;
			foreach($data['runs'][0]['tests'] as $entry)
			{
				$ok_entries += $entry['status'] === 'ok' ? 1 : 0;
			}
			if($ok_entries == 0)
			{
				$problems[] = 'No test in the run produced a result';
			}
		}
		if(!empty($problems))
		{
			self::fail(422, 'result_invalid', implode('; ', $problems));
		}
		$run = $data['runs'][0];
		// The machine: a run that says which computer made it must say this system's (a result file copied from another machine is not this one's)
		$enrolled = $ctx['token']['MachineID'];
		if(isset($run['machine_id']) && is_string($run['machine_id']) && $enrolled !== null && $enrolled !== '' && !hash_equals((string)$enrolled, $run['machine_id']))
		{
			self::fail(422, 'result_invalid', 'This run was made on another computer.');
		}
		$sha = hash('sha256', $raw);
		// From here the requests are the server's own reads (a failure of one says nothing about what the agent sent, so it is a 500 the agent retries, not a 422)
		self::$checking = false;

		// A repeat is the first reply again; a run a schedule's job already sent is that job's upload
		$before = phoromatic_local_results::existing($account, $system, $run['run']);
		if($before !== null)
		{
			self::local_repeat($account, $before, $sha);
		}
		$catalogue = array();
		$c = phoromatic_server::$db->prepare('SELECT Ref, TestJSON FROM phoromatic_system_catalogue WHERE AccountID = :a AND SystemID = :y');
		$c->bindValue(':a', $account);
		$c->bindValue(':y', $system);
		$cr = $c->execute();
		while($cr && $row = $cr->fetchArray(SQLITE3_ASSOC))
		{
			$t = json_decode($row['TestJSON'], true);
			if(is_array($t) && isset($t['title']) && is_string($t['title']))
			{
				$catalogue[$row['Ref']] = $t['title'];
			}
		}
		self::$checking = true;
		$converted = phoromatic_native_result::convert($data, array('catalogue' => $catalogue));
		self::$checking = false;
		if(!$converted['ok'])
		{
			self::fail(422, 'result_invalid', $converted['error']);
		}
		$started = isset($run['started']) ? strtotime($run['started']) : false;
		$ended = isset($run['ended']) ? strtotime($run['ended']) : false;
		$elapsed = $started !== false && $ended !== false && $ended >= $started ? $ended - $started : 0;
		$provenance = phoromatic_local_results::provenance($account, $run);
		$ran_by = isset($run['ran_by']) ? phoromatic_local_results::ran_by($run['ran_by']) : null;

		$db = phoromatic_server::$db;
		if(@$db->exec('BEGIN IMMEDIATE') === false)
		{
			self::fail(503, 'server_error', 'The server is busy; try again.');
		}
		// another request of the same system may have got there first
		$again = phoromatic_local_results::existing($account, $system, $run['run']);
		if($again !== null)
		{
			@$db->exec('ROLLBACK');
			self::local_repeat($account, $again, $sha);
		}
		// no schedule, no ticket: a bench system's result goes under its open session as an ad-hoc upload, as a v1 ad-hoc upload always has
		$stored = phoromatic_result_ingest::store($account, $system, $converted['xml'], 0, null, '', $elapsed, false, null, false, false);
		$ok = $stored['ok'];
		if($ok)
		{
			$set = $db->prepare('UPDATE phoromatic_results SET RanBy = :by, Provenance = :p WHERE AccountID = :a AND UploadID = :u');
			$set->bindValue(':by', $ran_by);
			$set->bindValue(':p', $provenance);
			$set->bindValue(':a', $account);
			$set->bindValue(':u', (int)$stored['upload_id']);
			$ok = @$set->execute() !== false;
		}
		if($ok)
		{
			$key = $db->prepare('INSERT INTO phoromatic_v2_local_results (AccountID, SystemID, RunID, ContentSHA256, UploadID, UploadedOn) VALUES (:a, :y, :r, :h, :u, :now)');
			$key->bindValue(':a', $account);
			$key->bindValue(':y', $system);
			$key->bindValue(':r', $run['run']);
			$key->bindValue(':h', $sha);
			$key->bindValue(':u', (int)$stored['upload_id']);
			$key->bindValue(':now', time());
			$ok = @$key->execute() !== false;
		}
		if($ok)
		{
			// a run with a Baseline mode loop object is filed under its loop in this same transaction; the run key above makes a repeat change nothing
			$ok = phoromatic_loops::record_result($account, $system, $run, (int)$stored['upload_id']);
		}
		if(!$ok || @$db->exec('COMMIT') === false)
		{
			if($stored['ok'])
			{
				// store() wrote the composite before a later step or the COMMIT failed: the files go before the rollback, while the write lock is still held
				phoromatic_result_ingest::discard_files($account, $stored['upload_id']);
			}
			@$db->exec('ROLLBACK');
			$server_side = $stored['ok'] || !empty($stored['server']);
			self::fail($server_side ? 500 : 422, $server_side ? 'server_error' : 'result_invalid', $server_side ? 'The result could not be saved.' : (string)$stored['error']);
		}
		$dir = phoromatic_server::phoromatic_account_result_path($account, (int)$stored['upload_id']);
		pts_file_io::mkdir($dir);
		@file_put_contents($dir . 'result.json', $raw);
		$title = $stored['title'];
		self::reply(201, self::envelope(array_merge(self::result_reply($account, (int)$stored['upload_id']), array('duplicate' => false, 'origin' => 'local'))), array(), function() use ($account, $system, $stored, $title) {
			phoromatic_result_ingest::notify($account, $system, $stored['upload_id'], $title, false);
		});
	}
	// Answers a run that already has an upload: the first reply with duplicate set, or run_conflict when a local upload of that run had other content
	protected static function local_repeat($account, $before, $sha)
	{
		if($before['origin'] === 'local' && !hash_equals((string)$before['sha256'], $sha))
		{
			self::fail(409, 'run_conflict', 'This run was uploaded before with other content.');
		}
		self::reply(200, self::envelope(array_merge(self::result_reply($account, $before['upload_id']), array('duplicate' => true, 'origin' => $before['origin']))));
	}
	protected static function postmax()
	{
		return phoromatic_tls::post_max_bytes();
	}
	protected static function result_reply($account_id, $upload_id)
	{
		$stmt = phoromatic_server::$db->prepare('SELECT PPRID FROM phoromatic_results WHERE AccountID = :a AND UploadID = :u');
		$stmt->bindValue(':a', $account_id);
		$stmt->bindValue(':u', (int)$upload_id);
		$result = $stmt->execute();
		$row = $result ? $result->fetchArray(SQLITE3_ASSOC) : false;
		return array('upload_id' => (int)$upload_id, 'url' => '/?result/' . ($row ? $row['PPRID'] : ''));
	}
	// What the schema cannot say about an upload: its shape (the schema's own $defs/upload), one run for this job (none to match for a local upload, $job null), and no entry twice
	protected static function result_problems($data, $job, $raw)
	{
		// checked in the object form of the document, so that an empty options object is an object and not an empty list
		$errors = phoromatic_json_schema::validate(json_decode($raw, false, 64), 'result-v1.schema.json#/$defs/upload');
		if(!empty($errors))
		{
			return $errors;
		}
		$run = $data['runs'][0];
		if($job !== null && $job['RunID'] !== null && $run['run'] !== $job['RunID'])
		{
			return array('The run (' . $run['run'] . ') is not the one this job started');
		}
		if(count($run['tests']) > 2000)
		{
			return array('The run lists more than 2000 entries');
		}
		$seen = array();
		foreach($run['tests'] as $i => $entry)
		{
			$options = $entry['options'];
			ksort($options);
			$key = $entry['test']['ref'] . "\n" . $entry['test']['version'] . "\n" . json_encode($options) . "\n" . $entry['metric'];
			if(isset($seen[$key]))
			{
				return array('tests[' . $i . '] repeats ' . $entry['test']['ref'] . ' / ' . $entry['metric'] . ' with the same options');
			}
			$seen[$key] = true;
			if($entry['status'] === 'ok' && ($entry['value'] === null || !is_finite((float)$entry['value'])))
			{
				return array('tests[' . $i . '] is ok but has no finite value');
			}
		}
		return array();
	}
}

?>
