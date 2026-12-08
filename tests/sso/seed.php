<?php

// Test only (run.sh sso): the accounts, users, root password and server-administrator changes of web_test.py, made in one PHP process with the code the commands call
// (the commands themselves wait a minute each for an internet check). php seed.php accounts '<json list of [user, email, account id]>' | root <password> | off <user> | on <user> | grant <user> | revoke <user>
define('PTS_MODE', 'CLIENT');
define('PTS_AUTO_LOAD_OBJECTS', true);
define('PHOROMATIC_SERVER', true);
$args = $argv;
$_SERVER['argv'] = array('x');
include('/bench/pts-core/pts-core.php');
pts_core::init();
phoromatic_server::prepare_database();
switch($args[1])
{
	case 'accounts':
		foreach(json_decode($args[2], true) as $a)
		{
			if(($why = phoromatic_accounts::create($a[0], 'ssopass12345', 'ssopass12345', $a[1], $a[2], null, null)) !== null)
			{
				echo 'ERROR ' . $a[2] . ': ' . $why . PHP_EOL;
				exit(1);
			}
		}
		echo 'done' . PHP_EOL;
		break;
	case 'root':
		phoromatic_passwords::store_root($args[2]);
		echo 'done' . PHP_EOL;
		break;
	case 'off':
	case 'on':
		// turned off or on as the console does it: the column, then the legacy level the next request would otherwise put back from
		$u = phoromatic_memberships::find_user($args[2]);
		$stmt = phoromatic_server::$db->prepare('UPDATE phoromatic_users SET DisabledOn = :on WHERE UserID = :user_id');
		$stmt->bindValue(':on', $args[1] === 'off' ? '2026-01-01 00:00:00' : null);
		$stmt->bindValue(':user_id', $u['UserID']);
		echo $stmt->execute() !== false && phoromatic_memberships::sync_legacy($u['UserID']) ? 'done' . PHP_EOL : 'ERROR' . PHP_EOL;
		break;
	case 'grant':
	case 'revoke':
		$e = $args[1] === 'grant' ? phoromatic_server_roles::grant($args[2], 'cli', 'qc') : phoromatic_server_roles::revoke($args[2], 'cli', 'qc');
		echo $e === null ? 'done' . PHP_EOL : 'ERROR ' . $e . PHP_EOL;
		break;
}
