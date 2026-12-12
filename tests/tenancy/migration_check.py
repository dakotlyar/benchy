"""Schema 59 and 60 migration checks, one phase per call, driven by migration.sh against the server container it points TN_SRV / TN_PORT at.

  fixture-one, fixture-two   (on the 0.9.10 code, schema 58) build the databases
  one       a one-account database: the step runs on the first request; roles, names, backup (0600, schema 58 inside), audit; unchanged flows; twice; a version put back
  two       a two-account database: no role, names, the server forms stay out of reach of both level-1 users
  half-prepare, half   a step that stopped halfway (some columns and the role table exist, user_version is still 58)
  stash-stale   review scenarios A and B: a failed step 60, an administrator's change, a retry; an old stash is ignored
  stash-failed-update  an account update fails: the before-values file is written anyway and the retry records the true values
  request-backup   a later pass in the same process takes a fresh backup
  race      eight simultaneous first requests: one backup, one set of audit rows
  nobackup  the backup cannot be made: the step does not run, the log says why once, the pages and commands work or say the upgrade is waiting; fixed, the next request after the retry time runs it
  backup    leftovers in the backups folder are never taken for a backup
  perm-backups, perm-readonly   as the package's non-root user: a backups folder it cannot write, a storage folder that is read-only
  fixture-sixty   (on the code of the checkpoint before T5, schema 60) three accounts made in the console, users at every level, a user turned off and one with a level that is not a number,
                  a server administrator of an account that was purged (the role a purge left behind)
  sixty     schema 60 to 61: a membership for every user of an account that was not purged and none for the purged one, at the level they had; the stranded role removed with its audit row;
            the backup; run twice; a version put back; every user's log-in and the legacy levels unchanged
  sixty-race   eight simultaneous first requests at schema 60: one backup, one set of audit rows
"""
import json
import os
import re
import socket
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request

import tn

failures = []
STORAGE = tn.STORAGE
COLUMNS = ('State', 'StateChangedOn', 'StateChangedBy', 'StateReason', 'DeletedOn', 'PurgedOn', 'CreatedBy')
FORM = 'name="client_phone_home"'
# The last schema step of the release: phoromatic_server_update::DB_SCHEMA, the number the server says it migrates a database to (tests/server-update checks it against the highest
# migrate_step, so it cannot lag behind the steps the way a single feature's constant did). Tenancy T1 is step 59, T2 step 60, T5 (memberships) 61, T6 (password hashes) 62, and so on up; a 58 database takes all
FINAL = int(re.search(r'^\s*const DB_SCHEMA = (\d+);', open(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'pts-core', 'objects', 'phoromatic', 'phoromatic_server_update.php')).read(), re.M).group(1))
# The named catalogs step (NC3) on its own, for the checks of that one step's audit row: it is no longer the last step
GRANTS_STEP = int(re.search(r'const GRANTS_STEP = (\d+);', open(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'pts-core', 'objects', 'phoromatic', 'phoromatic_catalog.php')).read()).group(1))


def check(ok, what):
    print('  %s  %s' % ('PASS' if ok else 'FAIL', what))
    if not ok:
        failures.append(what)


def version():
    return tn.sql('PRAGMA user_version')[0]['user_version']


def first_request():
    # a server just started with several workers can drop the first connection (reset by peer) before it is ready; the shell side retries the same way (migration.sh first_request).
    # Only a lost connection is retried: a status that is not 200 still comes back to the check as it is
    for attempt in range(10):
        try:
            return tn.Browser().get('/')[0]
        except (ConnectionError, urllib.error.URLError, socket.timeout):
            if attempt == 9:
                raise
            time.sleep(0.5)


def backups(to=59):
    out = tn.srv_sh("cd %s/backups 2>/dev/null && stat -c '%%a %%n' phoromatic-pre-%d-*.db 2>/dev/null" % (STORAGE, to)).split('\n')
    return [l for l in out if l.strip()]


def audit(action=None):
    # (without an action: everything but the upgrade-notice marker, which the first start on this release adds and the checks below count on their own)
    return tn.sql("SELECT * FROM phoromatic_server_audit %s ORDER BY AuditID" % ("WHERE Action='%s'" % action if action else "WHERE Action <> 'notice_marker'"))


def roles():
    return {r['UserName']: r['GrantedBy'] for r in tn.sql('SELECT u.UserName, r.GrantedBy FROM phoromatic_server_roles r JOIN phoromatic_users u ON u.UserID = r.UserID')}


def log_errors():
    out = subprocess.run(['docker', 'logs', tn.SRV], capture_output=True, text=True)
    # one warning the code already had is left out: mkdir() racing itself when several workers make the same folder at start-up
    return [l for l in (out.stdout + out.stderr).splitlines() if any(k in l for k in ('PHP Fatal', 'PHP Warning', 'PHP Notice', 'Uncaught', 'PHP Deprecated'))
            and 'mkdir(): File exists' not in l]


def accounts():
    return {r['AccountID']: r for r in tn.sql('SELECT AccountID, GroupName, State FROM phoromatic_accounts')}


def backup_facts(name):
    # the backup opens as a database at schema 58, with the accounts and users as they were and none of the new tables
    php = ('$d=new SQLite3("%s/backups/%s", SQLITE3_OPEN_READONLY); echo json_encode(array($d->querySingle("PRAGMA user_version"), (int)$d->querySingle("SELECT COUNT(*) FROM phoromatic_users"), '
           '(int)$d->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name=\'phoromatic_server_roles\'"), $d->querySingle("SELECT COUNT(*) FROM pragma_table_info(\'phoromatic_accounts\') WHERE name=\'State\'")));' % (STORAGE, name))
    return json.loads(tn.srv_php(php))


def users():
    return {r['UserName']: r['AdminLevel'] for r in tn.sql('SELECT UserName, AdminLevel FROM phoromatic_users')}


def phase_fixture_one():
    aid = 'MGAAAA'
    tn.register('mg1admin', aid, web=True)
    admin = tn.Browser().login('mg1admin')
    tn.make_user(admin, 'mg1lvl2', 2)
    tn.make_user(admin, 'mg1lvl10', 10)
    tn.make_user(admin, 'mg1second', 3)
    tn.sql_exec("UPDATE phoromatic_users SET AdminLevel=1 WHERE UserName='mg1second'")
    msi = tn.approved_machine(aid)
    # what step 60 closes: the account's sharing, public and auto-approve flags, and the server settings that open results, accounts or the profile store
    tn.sql_exec("UPDATE phoromatic_account_settings SET LetOtherGroupsViewResults=1, LetPublicViewResults=1, AutoApproveNewSystems=1")
    tn.php_boot("phoromatic_server::init_settings_store(); phoromatic_server::save_setting('force_result_sharing', 1); phoromatic_server::save_setting('add_new_users_to_account', '%s'); "
                "phoromatic_server::save_setting('allow_test_profile_creation', 1); phoromatic_server::save_setting('account_creation_alt', '');" % aid)
    tn.save_state({'aid': aid, 'msi': msi})
    check(version() == 58 and users()['mg1second'] == 1, 'the one-account fixture is at schema 58 with two level-1 users %s' % users())
    check(not tn.sql("SELECT name FROM sqlite_master WHERE name='phoromatic_server_roles'"), 'and has no role table')


def phase_fixture_two():
    tn.register('mg2a', 'MGBBBB', web=True)
    tn.register('mg2b', 'MGCCCC', web=True)
    tn.make_user(tn.Browser().login('mg2a'), 'mg2alvl2', 2)
    check(version() == 58 and len(tn.sql('SELECT AccountID FROM phoromatic_accounts')) == 2, 'the two-account fixture is at schema 58 with two accounts')
    # registration setting never written at all (a server nobody ran server-registration on): the version before T2 treats that as OPEN
    tn.php_boot("phoromatic_server::init_settings_store(); pts_storage_object::remove_in_file(phoromatic_server::phoromatic_path() . 'phoromatic-settings.pt2so', 'account_creation_alt');")
    check(server_settings()[3] is False, 'and the registration text is not set at all (open, as far as the old release is concerned)')
    tn.save_state(dict(tn.state(), a='MGBBBB', b='MGCCCC'))


def flows_unchanged(aid, msi, level1, others):
    for u in [level1] + others:
        try:
            tn.Browser().login(u)
            ok = True
        except AssertionError:
            ok = False
        check(ok, 'user %s can still log in' % u)
    check('error' not in tn.v1('ping', aid, msi), 'the approved v1 client of the account still checks in')


def restart_server():
    # a restarted container gets a new port; the web helpers follow it
    subprocess.run(['docker', 'restart', tn.SRV], capture_output=True)
    port = subprocess.run(['docker', 'port', tn.SRV, '8080/tcp'], capture_output=True, text=True).stdout.splitlines()[0].split(':')[-1]
    tn.BASE = 'http://127.0.0.1:%s' % port
    for _ in range(30):
        try:
            socket.create_connection(('127.0.0.1', int(port)), timeout=2).close()
        except OSError:
            time.sleep(1)
            continue
        # the first request to a restarted server can be reset while its workers start (seen once in a full run): send it until one is answered
        for _ in range(20):
            try:
                urllib.request.urlopen(tn.BASE + '/', timeout=30).read()
                return
            except OSError:
                time.sleep(0.5)
        return


def server_settings():
    out = tn.php_boot("phoromatic_server::init_settings_store(); echo json_encode(array_map(function($k) { return phoromatic_server::read_setting($k); }, array('force_result_sharing', 'add_new_users_to_account', "
                      "'allow_test_profile_creation', 'account_creation_alt', 'tenant_auto_approve')));")
    return json.loads(out)


def step60_checks(aid):
    """Schema 60: sharing, public results and auto-approve are 0 in every account, the server settings that opened things are closed, the audit row has the
    before-values, a backup of the 59 database was made, and the step has run once."""
    left = tn.sql("SELECT COUNT(*) AS n FROM phoromatic_account_settings WHERE COALESCE(LetOtherGroupsViewResults, 0) <> 0 OR COALESCE(LetPublicViewResults, 0) <> 0 OR COALESCE(AutoApproveNewSystems, 0) <> 0")[0]['n']
    check(left == 0, 'sharing, public results and auto-approve are off in every account')
    force, add, create, alt, policy = server_settings()
    check(force in (False, None, 0, '') and add in (False, None, '') and create in (0, False, None, '0') and alt == 'Account creation is closed on this server. Ask its administrator for an account.' and policy == 'forbidden',
          'force_result_sharing and add_new_users_to_account are gone, profile creation is 0, registration says closed, the auto-approve policy is forbidden %s' % ([force, add, create, alt, policy],))
    rows = [r for r in audit('migration') if json.loads(r['Detail']).get('to') == 60]
    d = json.loads(rows[0]['Detail']) if rows else {}
    check(len(rows) == 1 and d.get('from') == 59 and d.get('backup', '').startswith('phoromatic-pre-'), 'one migration row for step 60, naming its backup %s' % d)
    check(d.get('accounts_with_sharing_with_other_accounts', '').startswith('1: ' + aid) and d.get('accounts_with_public_results', '').startswith('1: ' + aid) and d.get('accounts_with_auto_approve', '').startswith('1: ' + aid),
          'which lists the accounts that had each flag on %s' % {k: v for k, v in d.items() if k.startswith('accounts_')})
    sb = d.get('settings_before', {})
    check(sb.get('force_result_sharing') == 1 and sb.get('add_new_users_to_account') == aid and sb.get('allow_test_profile_creation') == 1 and sb.get('account_creation_alt') == '' and sb.get('tenant_auto_approve') == '(not set)',
          'and the server settings as they were %s' % sb)
    check(sorted(d.get('settings_closed', [])) == ['account_creation_alt', 'add_new_users_to_account', 'allow_test_profile_creation', 'force_result_sharing', 'tenant_auto_approve'], 'and which of them it closed %s' % d.get('settings_closed'))
    b = backups()
    check(len(b) == 1 and b[0].startswith('600 ') and d.get('backup') == b[0].split()[1], 'one backup for the whole upgrade, at 0600, and the row names it %s' % b)
    if b:
        php = ('$d=new SQLite3("%s/backups/%s", SQLITE3_OPEN_READONLY); echo json_encode(array($d->querySingle("PRAGMA user_version"), (int)$d->querySingle("SELECT COUNT(*) FROM phoromatic_account_settings WHERE LetOtherGroupsViewResults = 1")));' % (STORAGE, b[0].split()[1]))
        facts = json.loads(tn.srv_php(php))
        check(facts == [58, 1], 'and it is the database as it was before either step: schema 58, the sharing flag still on %s' % facts)
    check(len(tn.srv_sh("ls %s/backups/*.db" % STORAGE).split()) == 1, 'and no second copy was made for step 60')
    secret = tn.php_boot("phoromatic_server::init_settings_store(); echo phoromatic_server::read_setting('feed_secret');")
    check(len(secret) == 64, 'the feed secret was made by the step')
    check(tn.srv_sh('ls %s/migrate-60.before 2>/dev/null' % STORAGE).strip() == '', 'and the before-values file is gone once the step committed')


def phase_one():
    st = tn.state()
    aid, msi = st['aid'], st['msi']
    check(version() == 58 and not backups(), 'before the first request: schema 58 and no backup')
    check(first_request() == 200, 'the first request is served')
    check(version() == FINAL, 'the first request runs all the steps: user_version is %d (%s)' % (FINAL, version()))
    check(roles() == {'mg1admin': 'migration', 'mg1second': 'migration'}, 'the account\'s level-1 users, and only they, have the role, granted by migration %s' % roles())
    check(all(r['State'] == 'active' for r in accounts().values()) and accounts()[aid]['GroupName'] == 'Default', 'the account is active and its empty name is Default %s' % accounts())
    a = audit()
    check([r['Action'] for r in a].count('migration') == FINAL - 58 and [r['Action'] for r in a].count('server_role_granted') == 2 and len(a) == FINAL - 56, 'a migration row for each step and one grant row per role in the server audit %s' % [r['Action'] for r in a])
    check(all(r['ActorType'] == 'migration' and r['Actor'] == 'migration' for r in a), 'written by the migration')
    check(len(audit('notice_marker')) == 1, 'and the first start on this release wrote the upgrade notice marker once')
    mig = json.loads(audit('migration')[0]['Detail'])
    check(mig['from'] == 58 and mig['to'] == 59 and mig['backup'] and sorted(mig['server_admins_granted']) == ['mg1admin', 'mg1second'] and list(mig['accounts_named'].values()) == ['Default'], 'the migration row says what was done %s' % mig)
    b = backups()
    check(len(b) == 1 and b[0].startswith('600 '), 'one backup, at 0600 %s' % b)
    check(tn.srv_sh("stat -c %%a %s/backups %s/migrate.lock" % (STORAGE, STORAGE)).split() == ['700', '600'], 'the folder is 0700 and the lock file 0600')
    if b:
        facts = backup_facts(b[0].split()[1])
        check(facts[0] == 58 and facts[1] == len(users()) and facts[2] == 0 and int(facts[3]) == 0, 'the backup is the database as it was: schema 58, the same users, none of the new tables or columns %s' % facts)
        check(mig['backup'] == b[0].split()[1], 'the audit row names the backup')
    step60_checks(aid)
    flows_unchanged(aid, msi, 'mg1admin', ['mg1lvl2', 'mg1lvl10', 'mg1second'])
    page = lambda u: tn.Browser().login(u).get('/?server_settings')[2]
    check(FORM in page('mg1admin') and FORM in page('mg1second'), 'both level-1 users still have the server settings (the role)')
    check(FORM not in page('mg1lvl2') and FORM not in page('mg1lvl10'), 'level 2 and 10 do not')
    # run twice: a restart and another request change nothing
    snapshot = (audit(), roles(), backups(), accounts())
    restart_server()
    for i in range(3):
        urllib.request.urlopen(tn.BASE + '/', timeout=30).read()
    check((audit(), roles(), backups(), accounts()) == snapshot and version() == FINAL, 'running it again (restart, three more requests) changes nothing')
    # the step repeated by hand: version put back to 58
    tn.sql_exec('PRAGMA user_version = 58')
    urllib.request.urlopen(tn.BASE + '/', timeout=30).read()
    check(version() == FINAL and roles() == snapshot[1] and accounts() == snapshot[3], 'the steps repeated after a version put back add no role and no second set of columns')
    now = backups()
    check(len(now) == 2 and set(snapshot[2]) < set(now), 'but it takes a fresh backup, and keeps the first %s' % now)
    newest = [b for b in now if b not in snapshot[2]][0].split()[1]
    check(backup_facts(newest)[0] == 58, 'the fresh one is the database as it was just before')
    check(len(audit('server_role_granted')) == 2, 'and grants nothing twice')
    check(not log_errors(), 'the server log has no PHP warning, notice or fatal error %s' % log_errors()[:3])


def phase_fresh():
    # a database created by this release was not migrated from anything: no audit row, no backup, but the same closed settings
    check(first_request() == 200 and version() == FINAL, 'a fresh install is at schema %d' % FINAL)
    force, add, create, alt, policy = server_settings()
    check(isinstance(alt, str) and alt != '' and policy == 'forbidden', 'registration text is the closed message and the server-wide auto-approve is forbidden %s' % ([alt, policy],))
    check(tn.php_boot("phoromatic_server::init_settings_store(); echo phoromatic_server::read_setting('tenant_auto_approve');") == 'forbidden', 'the setting itself says forbidden (it is not merely the default)')
    check(len(tn.php_boot("phoromatic_server::init_settings_store(); echo phoromatic_server::read_setting('feed_secret');")) == 64, 'and the feed secret exists already')
    check(not audit('migration') and not backups() and tn.srv_sh('ls %s/backups 2>/dev/null' % STORAGE).strip() == '', 'with no migration row and no backup')
    check(tn.srv_sh('ls %s/migrate-60.before 2>/dev/null' % STORAGE).strip() == '', 'and no before-values file left')
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def phase_stash_prepare():
    # what a crash between the settings write and the COMMIT leaves: the settings file already holds the closed values, the database is still
    # unmigrated, and the first run's before-values are in migrate-60.before
    st = tn.state()
    aid = st['aid']
    stash = ('{"schema":60,"time":%d,"before":{"force_result_sharing":1,"add_new_users_to_account":"%s","allow_test_profile_creation":1,"account_creation_alt":"","tenant_auto_approve":false}}'
             % (int(time.time()), aid))
    tn.php_boot("phoromatic_server::init_settings_store(); pts_storage_object::remove_in_file(phoromatic_server::phoromatic_path() . 'phoromatic-settings.pt2so', 'force_result_sharing'); "
                "pts_storage_object::remove_in_file(phoromatic_server::phoromatic_path() . 'phoromatic-settings.pt2so', 'add_new_users_to_account'); phoromatic_server::save_setting('allow_test_profile_creation', 0); "
                "phoromatic_server::save_setting('account_creation_alt', 'closed');")
    tn.srv_sh("printf '%%s' '%s' > %s/migrate-60.before" % (stash, STORAGE))
    check(version() == 58 and server_settings()[0] is False and server_settings()[3] == 'closed', 'the settings file holds closed values and the database is at 58 with a before-values file')


def phase_stash():
    first_request()
    check(version() == FINAL, 'the steps ran')
    rows = [r for r in audit('migration') if json.loads(r['Detail']).get('to') == 60]
    sb = json.loads(rows[0]['Detail']).get('settings_before', {}) if rows else {}
    check(sb.get('force_result_sharing') == 1 and sb.get('account_creation_alt') == '' and sb.get('allow_test_profile_creation') == 1,
          'the audit row has the values from before the interrupted run, not the closed ones it found in the file %s' % sb)
    force, add, create, alt, policy = server_settings()
    check(not force and not add and not create and isinstance(alt, str) and alt != '' and policy == 'forbidden', 'and the settings end closed %s' % ([force, add, create, alt, policy],))
    check(tn.srv_sh('ls %s/migrate-60.before 2>/dev/null' % STORAGE).strip() == '', 'and the before-values file is removed')
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def phase_two():
    st = tn.state()
    a, b = st['a'], st['b']
    check(first_request() == 200 and version() == FINAL, 'the steps run on a database with two accounts')
    check(roles() == {}, 'no role is granted on a shared server %s' % roles())
    acc = accounts()
    check(acc[a]['GroupName'] == 'Default' and acc[b]['GroupName'] == 'Account ' + b and all(x['State'] == 'active' for x in acc.values()), 'the older account is Default, the other Account <AID>, both active %s' % acc)
    check([r['Action'] for r in audit()] == ['migration'] * (FINAL - 58), 'a migration row per step and no grant row %s' % [r['Action'] for r in audit()])
    check(json.loads(audit()[0]['Detail'])['server_admins_granted'] == [], 'which says nobody was granted the role')
    force, add, create, alt, policy = server_settings()
    check(isinstance(alt, str) and alt != '' and policy == 'forbidden', 'registration text that was never set is now the closed message, and the auto-approve policy is forbidden %s' % ([alt, policy],))
    d60 = json.loads(audit()[1]['Detail'])
    check(d60['settings_before']['account_creation_alt'] == '(not set)' and 'account_creation_alt' in d60['settings_closed'], 'and the migration row says it was not set %s' % d60.get('settings_closed'))
    bk = backups()
    check(len(bk) == 1 and bk[0].startswith('600 '), 'one backup, at 0600')
    for u in ('mg2a', 'mg2b'):
        browser = tn.Browser().login(u)
        page = browser.get('/?settings')[2] + browser.get('/?server_settings')[2]
        check(FORM not in page and '<h2>HTTPS</h2>' not in page and 'name="v2_settings"' not in page, 'level 1 of a shared server (%s) has no server form' % u)
        check('name="dc_upload"' not in browser.get('/?caches')[2], '%s has no download cache upload' % u)
        tok = browser.token('/?settings')
        before = (tn.phone_home_policy(), tn.cli('server-https-status'))
        for path in ('/?settings', '/?server_settings'):
            browser.post(path, {'client_phone_home': 'client_choice', 'https_action': 'bootstrap', 'token_submit': tok})
        check((tn.phone_home_policy(), tn.cli('server-https-status')) == before, '%s cannot change a server setting by posting it' % u)
    check(not log_errors(), 'the server log has no PHP warning, notice or fatal error %s' % log_errors()[:3])


def phase_half_prepare():
    tn.sql_exec("ALTER TABLE phoromatic_accounts ADD COLUMN State TEXT DEFAULT 'active'; ALTER TABLE phoromatic_accounts ADD COLUMN StateReason TEXT; "
                "CREATE TABLE IF NOT EXISTS phoromatic_server_roles (UserID TEXT PRIMARY KEY, Role TEXT NOT NULL, Source TEXT NOT NULL DEFAULT 'local', SourceRef TEXT, GrantedOn TEXT NOT NULL, GrantedBy TEXT NOT NULL); "
                "INSERT INTO phoromatic_server_roles (UserID, Role, GrantedOn, GrantedBy) SELECT UserID, 'admin', '2026-11-01 10:00:00', 'by-hand' FROM phoromatic_users WHERE UserName='mg1admin'; "
                "UPDATE phoromatic_accounts SET GroupName='Mine'")
    check(version() == 58, 'the stopped step left schema 58 with some of its columns and its role table')


def phase_half():
    check(first_request() == 200 and version() == FINAL, 'the step finishes what was left')
    cols = [r['name'] for r in tn.sql('PRAGMA table_info(phoromatic_accounts)')]
    check(all(cols.count(c) == 1 for c in COLUMNS), 'each of the seven columns exists once %s' % cols)
    check(roles() == {'mg1admin': 'by-hand', 'mg1second': 'migration'}, 'the role that was there is kept and the other level-1 user gets one %s' % roles())
    check([r['SubjectLabel'] for r in audit('server_role_granted')] == ['mg1second'] and len(audit('migration')) == FINAL - 58, 'only the new grant is audited, and each migration step once')
    check(list(a['GroupName'] for a in accounts().values()) == ['Mine'] and all(a['State'] == 'active' for a in accounts().values()), 'a name that was set stays, the state is active')
    check(len(backups()) == 1, 'one backup')
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def phase_race():
    check(version() == 58 and not backups(), 'before the requests: schema 58, no backup')
    barrier = threading.Barrier(8)
    results = []

    def go():
        barrier.wait()
        try:
            results.append(urllib.request.urlopen(tn.BASE + '/', timeout=120).status)
        except Exception as e:
            results.append(str(e))
    threads = [threading.Thread(target=go) for _ in range(8)]
    [t.start() for t in threads]
    [t.join() for t in threads]
    check(results == [200] * 8, 'all eight requests are served %s' % results)
    check(version() == FINAL, 'schema %d' % FINAL)
    check(len(backups()) == 1, 'one backup, not eight %s' % backups())
    check(len(audit('migration')) == FINAL - 58 and len(audit('server_role_granted')) == 2 and len(audit()) == FINAL - 56, 'one set of audit rows %s' % [r['Action'] for r in audit()])
    check(len(roles()) == 2, 'one role per level-1 user')
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def set_server_settings(**values):
    """Write server settings from a test; a value of None removes the setting."""
    code = 'phoromatic_server::init_settings_store();'
    for k, v in values.items():
        code += ("pts_storage_object::remove_in_file(phoromatic_server::phoromatic_path() . 'phoromatic-settings.pt2so', '%s');" % k) if v is None else \
                ("phoromatic_server::save_setting('%s', %s);" % (k, json.dumps(v)))
    tn.php_boot(code)


def put_back_to_59(stash_before, age=0):
    """A database whose step 60 did not commit: user_version back to 59 and a before-values file from that attempt (the earlier audit row stays: the latest one is read)."""
    tn.sql_exec('PRAGMA user_version = 59')
    tn.srv_sh('rm -f %s/migrate.retry' % STORAGE)
    if stash_before is not None:
        base = {'force_result_sharing': None, 'add_new_users_to_account': None, 'allow_test_profile_creation': None, 'account_creation_alt': None, 'tenant_auto_approve': None}
        base.update(stash_before)
        base = {k: (False if v is None else v) for k, v in base.items()}
        doc = json.dumps({'schema': 60, 'time': int(time.time()) - age, 'before': base})
        tn.srv_sh("printf '%%s' '%s' > %s/migrate-60.before" % (doc, STORAGE))


def last_migration_detail():
    rows = [r for r in audit('migration') if json.loads(r['Detail']).get('to') == 60]
    return json.loads(rows[-1]['Detail']) if rows else {}


def phase_stash_stale():
    """review scenarios A and B: a failed step 60, a rollback to 59 or a deferral, an administrator changes a setting, then a retry. What gets closed comes from
    the settings as they are now (or the stash, whichever is more open); the stash only supplies the audit's before-values; nothing is ever reopened."""
    first_request()
    check(version() == FINAL, 'the database is at %d to start with' % FINAL)
    # A: the stash says profile creation was closed (0) and the account text was set; since then the administrator opened both
    set_server_settings(force_result_sharing=None, add_new_users_to_account=None, allow_test_profile_creation=1, account_creation_alt='', tenant_auto_approve='client_choice')
    put_back_to_59({'allow_test_profile_creation': 0, 'account_creation_alt': 'Closed for now', 'tenant_auto_approve': 'forbidden'})
    first_request()
    force, add, create, alt, policy = server_settings()
    check(version() == FINAL, 'A: the retry committed')
    check(not create and alt not in ('', None) and policy == 'forbidden', 'A: what the administrator opened after the failed attempt is closed again (the stale stash did not hide it) %s' % ([create, alt, policy],))
    sb = last_migration_detail().get('settings_before', {})
    check(sb.get('allow_test_profile_creation') == 0 and sb.get('account_creation_alt') == 'Closed for now', 'A: and the audit row has the before-values of the first attempt %s' % sb)
    # B: the stash says things were open; since then the administrator closed them. They must not come back open, and a message they wrote stays
    set_server_settings(force_result_sharing=None, add_new_users_to_account=None, allow_test_profile_creation=0, account_creation_alt='My own closed text', tenant_auto_approve='forbidden')
    put_back_to_59({'force_result_sharing': 1, 'allow_test_profile_creation': 1, 'account_creation_alt': '', 'tenant_auto_approve': 'client_choice'})
    first_request()
    force, add, create, alt, policy = server_settings()
    check(version() == FINAL and not force and not create and policy == 'forbidden', 'B: settings the administrator closed stay closed after the retry %s' % ([force, create, policy],))
    check(alt == 'My own closed text', 'B: and a closed text they wrote is kept, not replaced by the default %s' % alt)
    # a stash from an earlier attempt has no age limit: days later it still supplies the before-values, and what is open is closed
    set_server_settings(force_result_sharing=None, add_new_users_to_account=None, allow_test_profile_creation=1, account_creation_alt='Some text', tenant_auto_approve='forbidden')
    put_back_to_59({'allow_test_profile_creation': 0, 'account_creation_alt': 'OLD STASH TEXT'}, age=3 * 86400)
    first_request()
    d = last_migration_detail()
    check(version() == FINAL and d.get('settings_before', {}).get('account_creation_alt') == 'OLD STASH TEXT' and not server_settings()[2],
          'a stash days old is still used for the before-values, and the open setting is closed %s' % d.get('settings_before'))
    check(tn.srv_sh('ls %s/migrate-60.before 2>/dev/null' % STORAGE).strip() == '', 'the before-values file is removed after each commit')
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def phase_stash_failed_update():
    """An account UPDATE fails inside step 60: the stash is still written, so the retry records the true before-values (not the closed ones the first attempt left)."""
    first_request()
    aid = tn.state()['aid']
    set_server_settings(force_result_sharing=1, add_new_users_to_account=None, allow_test_profile_creation=1, account_creation_alt='', tenant_auto_approve='client_choice')
    tn.sql_exec("UPDATE phoromatic_account_settings SET LetPublicViewResults = 1 WHERE AccountID = '%s'" % aid)
    put_back_to_59(None)
    tn.srv_sh('rm -f %s/migrate-60.before' % STORAGE)
    tn.sql_exec("CREATE TRIGGER mg_boom BEFORE UPDATE ON phoromatic_account_settings BEGIN SELECT RAISE(ABORT, 'boom'); END")
    first_request()
    check(version() == 59, 'the step failed on the account update and rolled back (still 59)')
    check(tn.srv_sh('cat %s/migrate-60.before 2>/dev/null' % STORAGE).strip() != '', 'the before-values file was written all the same')
    force, add, create, alt, policy = server_settings()
    check(not force and not create and policy == 'forbidden', 'the settings were closed by the failed attempt %s' % ([force, create, policy],))
    tn.sql_exec('DROP TRIGGER mg_boom')
    tn.srv_sh('rm -f %s/migrate.retry /tmp/benchy-migrate-retry-*' % STORAGE)
    first_request()
    check(version() == FINAL, 'the retry committed')
    sb = last_migration_detail().get('settings_before', {})
    check(sb.get('force_result_sharing') == 1 and sb.get('allow_test_profile_creation') == 1 and sb.get('tenant_auto_approve') == 'client_choice',
          'and the audit row has the true before-values, not the closed ones %s' % sb)
    check(not tn.sql("SELECT 1 FROM phoromatic_account_settings WHERE LetPublicViewResults <> 0"), 'and the account flag is off')
    errs = [l for l in log_errors() if 'boom' not in l]   # (the deliberate failure of the account update is logged by PHP once)
    check(not errs, 'no other PHP warning, notice or fatal error in the server log %s' % errs[:3])


def phase_request_backup():
    """The event server calls prepare_database() again and again in one process: a step that was put off and runs on a later pass takes a fresh backup."""
    first_request()
    check(version() == FINAL, 'the database is at %d to start with' % FINAL)
    tn.sql_exec('PRAGMA user_version = 59')   # (so the FIRST pass of the process has a step to run and makes a backup of its own)
    boot = "define('PTS_MODE','CLIENT');define('PTS_AUTO_LOAD_OBJECTS',true);define('PHOROMATIC_SERVER',true);$_SERVER['argv']=array('x');include('/bench/pts-core/pts-core.php');pts_core::init();"
    code = (boot + '$rp = new ReflectionProperty("phoromatic_server", "request_backup"); $rp->setAccessible(true);'
            'phoromatic_server::prepare_database(); $a = $rp->getValue(); $v1 = phoromatic_server::read_database_version();'
            # put the database back to 59 and run the pass again in the same process, a second later (backup names carry the second)
            'phoromatic_server::$db->exec("PRAGMA user_version = 59"); phoromatic_server::close_database(); sleep(2);'
            'phoromatic_server::prepare_database(); $b = $rp->getValue();'
            'echo json_encode(array($a, $b, phoromatic_server::read_database_version(), $v1));')
    out = tn.srv_php(code).strip()
    try:
        a, b, v, v1 = json.loads(out.splitlines()[-1])
    except (ValueError, IndexError):
        a = b = v = v1 = None
    check(v1 == FINAL and v == FINAL, 'both passes in the same process ran the step %s' % out[-300:])
    check(isinstance(a, str) and isinstance(b, str) and a != b, 'and the second took its own backup, not the name remembered from the first pass (%s then %s)' % (a, b))
    # a deferral clears the name too
    out = tn.srv_php(boot + '$rp = new ReflectionProperty("phoromatic_server", "request_backup"); $rp->setAccessible(true); $rp->setValue(null, "stale.db");'
                     '$m = new ReflectionMethod("phoromatic_server", "migrate_deferred"); $m->setAccessible(true); $m->invoke(null, "test"); echo json_encode($rp->getValue());').strip()
    check(out.splitlines()[-1] == 'null' if out else False, 'a deferral forgets the backup name made earlier in the process %s' % out[-100:])
    tn.srv_sh('rm -f %s/migrate.retry /tmp/benchy-migrate-retry-*' % STORAGE)
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def log_text():
    logs = subprocess.run(['docker', 'logs', tn.SRV], capture_output=True, text=True)
    return logs.stdout + logs.stderr


def retry_marker():
    # the marker is in the storage folder (the temporary folder only when the storage cannot be written)
    return tn.srv_sh('ls %s/migrate.retry /tmp/benchy-migrate-retry-* 2>/dev/null' % STORAGE).split('\n')[0].strip()


def deferred_server_checks(aid, msi, lock_usable=True):
    """What a server whose schema 59 step has not run must still do, and refuse to do, without a PHP error."""
    n_accounts = len(tn.sql('SELECT AccountID FROM phoromatic_accounts'))
    out = subprocess.run(['docker', 'exec', '-i', tn.SRV, 'sh', '/bench/benchy', 'server-account-create', '--user', 'mgnew1', '--email', 'n@example.com', '--account-id', 'MGNEW1'], input=tn.PW + '\n', capture_output=True, text=True).stdout
    check('waiting to finish a database upgrade' in out and 'Account created' not in out, 'account creation says the upgrade is waiting and makes nothing')
    check(len(tn.sql('SELECT AccountID FROM phoromatic_accounts')) == n_accounts and not tn.sql("SELECT 1 FROM phoromatic_users WHERE UserName='mgnew1'"), 'no account, no user')
    check('waiting to finish' in tn.cli('server-admin-grant', 'mg1admin'), 'server-admin-grant says the upgrade is waiting')
    check('waiting to finish' in tn.cli('server-admin-list') and 'waiting to finish' in tn.cli('server-admin-revoke', 'mg1admin'), 'and so do server-admin-list and -revoke')
    reply = tn.parse_v1(tn.raw_post('/phoromatic.php', {'r': 'ping', 'msi': msi, 'pts_core': tn.CORE}))
    check(reply.get('account_id') == aid, 'v1 discovery by machine id works at the old schema %s' % reply)
    tn.sql_exec("INSERT INTO phoromatic_system_association_claims (AccountID, IPAddress, NetworkMAC, CreationTime) VALUES ('%s', 'mg-ip', 'aa:bb:cc:00:11:33', '2026-11-01 10:00:00')" % aid)
    reply = tn.parse_v1(tn.raw_post('/phoromatic.php', {'r': 'ping', 'msi': 'mg-unknown-msi', 'nm': 'aa:bb:cc:00:11:33', 'pts_core': tn.CORE}))
    check(reply.get('account_id') == aid, 'and by IP/MAC claim %s' % reply)
    check('error' not in tn.v1('ping', aid, msi), 'the approved v1 client checks in')
    feed = tn.Browser().get(tn.feed_path('mg1admin'))
    # (the feed key is made under the settings file's own lock, not the schema steps' migrate.lock, so a lock the server cannot open does not stop the feed or make a page wait)
    check(feed[0] == 200 and '<rss' in feed[2], 'the results feed is served')
    b = tn.Browser().login('mg1admin')
    check('Logout' in b.get('/?main')[2] and b.get('/?settings')[0] == 200 and FORM not in b.get('/?server_settings')[2], 'log-in and pages work; nobody is a server administrator yet')
    tn.cli('phoromatic-client-phone-home', 'client_choice')
    check('Client phone-home policy: client_choice' in tn.cli('phoromatic-client-phone-home'), 'a server-wide setting can still be changed from the command line (no server audit row to write yet)')
    tn.cli('phoromatic-client-phone-home', 'forbidden')
    out = tn.php_boot("phoromatic_server::prepare_database(); echo phoromatic_tenant::active_clause(), ' ', json_encode(phoromatic_tenant::state('%s'));" % aid)
    check(out.strip() == '1 = 1 "active"', 'the tenant helpers treat every account as active %s' % out.strip())
    check(first_request() == 200 and not tn.sql("SELECT name FROM sqlite_master WHERE name='phoromatic_server_audit'") and version() == 58, 'schema 60 waits behind 59: nothing of either step is applied')


def phase_nobackup():
    st = tn.state()
    tn.srv_sh('touch %s/backups' % STORAGE)     # a file where the folder should be: the copy cannot be made
    check(first_request() == 200, 'the page is served')
    check(version() == 58, 'the step did not run: still schema 58 (%s)' % version())
    text = log_text()
    check('database migration' in text.lower() and 'backup' in text, 'the server log says the backup could not be made')
    check(not tn.sql("SELECT name FROM sqlite_master WHERE name='phoromatic_server_audit'"), 'and nothing of the step was applied')
    check(bool(retry_marker()), 'a retry time is recorded')
    for i in range(5):
        first_request()
    check(log_text().lower().count('schema 59 was not applied') == 1, 'five more requests do not try again or log again')
    deferred_server_checks(st['aid'], st['msi'])
    check(log_text().lower().count('schema 59 was not applied') == 1, 'still one line in the log after all of that')
    check(retry_marker() == STORAGE + '/migrate.retry', 'the marker is in the storage folder %s' % retry_marker())
    tries = lambda: log_text().lower().count('schema 59 was not applied')
    tn.srv_sh('touch -d "2099-01-01" %s/migrate.retry' % STORAGE)
    first_request()
    check(tries() == 2, 'a marker dated in the future is ignored: the step is tried again')
    tn.srv_sh('rm -f %s/migrate.retry && ln -s /tmp/qc-link-target %s/migrate.retry' % (STORAGE, STORAGE))
    first_request()
    check(tries() == 3 and not tn.srv_sh('ls /tmp/qc-link-target 2>/dev/null').strip(), 'a marker that is a link is ignored, and the link is not followed')
    check(tn.srv_sh('test -L %s/migrate.retry && echo link' % STORAGE).strip() == '', 'it was replaced by a plain file')
    tn.srv_sh('rm -f %s/backups' % STORAGE)
    first_request()
    check(version() == 58, 'with the fault gone but the retry time not reached, nothing is tried yet')
    tn.srv_sh('touch -d "10 minutes ago" ' + retry_marker())
    first_request()
    check(version() == FINAL and len(backups()) == 1 and backups()[0].startswith('600 '), 'once the retry time has passed the next request runs the steps and makes the backup (0600)')
    check(not retry_marker(), 'and the retry time is cleared')
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def phase_backup():
    # a leftover that looks like a backup must never be taken for one: a copy cut short, and an old complete-looking file from an earlier run
    tn.srv_sh('mkdir -p %s/backups && cd %s/backups && printf "truncated" > phoromatic-pre-59-20200101-000000.db.part && printf "SQLite format 3" > phoromatic-pre-59-20200101-000000.db && printf "SQLite format 3" > phoromatic-pre-59-20200102-000000.db' % (STORAGE, STORAGE))
    check(first_request() == 200 and version() == FINAL, 'the step runs with leftovers in the backups folder')
    names = tn.srv_sh('ls %s/backups' % STORAGE).split()
    check('phoromatic-pre-59-20200101-000000.db.part' not in names, 'the cut-short copy is removed')
    fresh = [n for n in names if n.startswith('phoromatic-pre-59-') and not n.startswith('phoromatic-pre-59-2020')]
    check(len(fresh) == 1 and fresh[0].endswith('.db'), 'a fresh backup was made beside the old file %s' % names)
    if fresh:
        check(backup_facts(fresh[0])[0] == 58 and backup_facts(fresh[0])[1] == len(users()), 'and it is the database as it was')
        check(json.loads(audit('migration')[0]['Detail'])['backup'] == fresh[0], 'the audit row names the fresh one, not the old file')
        check(tn.srv_sh("stat -c %%a %s/backups/%s" % (STORAGE, fresh[0])).strip() == '600', 'at 0600')
        check('phoromatic-pre-59-20200101-000000.db' not in names and 'phoromatic-pre-59-20200102-000000.db' in names, 'only the newest earlier copy is kept beside it (disk use stays bounded) %s' % names)
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def phase_perm_backups():
    st = tn.state()
    global STORAGE
    STORAGE = tn.STORAGE = '/data/phoromatic'
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'mkdir -p %s/backups && chown 0:0 %s/backups && chmod 755 %s/backups' % (STORAGE, STORAGE, STORAGE)])
    check(tn.srv_sh('id -u').strip() != '0', 'the server runs as a user that is not root')
    # a marker of another user (root) is not honoured: the step is tried although a fresh-looking marker is there
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'touch %s/migrate.retry' % STORAGE])
    check(first_request() == 200 and version() == 58, 'the backups folder cannot be written: the step does not run')
    check('schema 59 was not applied' in log_text().lower(), 'a retry marker owned by another user did not hold it back')
    check(tn.srv_sh('stat -c %%u %s/migrate.retry' % STORAGE).strip() == tn.srv_sh('id -u').strip(), 'and was replaced by the server\'s own')
    check('backup' in log_text() and 'schema 59 was not applied' in log_text().lower(), 'the log says so')
    deferred_server_checks(st['aid'], st['msi'])
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'chown 33:33 %s/backups; rm -f %s/migrate.retry /tmp/benchy-migrate-retry-*' % (STORAGE, STORAGE)])
    first_request()
    check(version() == FINAL and len(tn.srv_sh("ls %s/backups/*.db" % STORAGE).split()) == 1, 'with the folder fixed the steps run and make one backup')
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


def phase_perm_readonly():
    """A lock file the server's user cannot open (the step is deferred and the pages work), and a storage folder it cannot write (the retry marker goes to the
    temporary folder). A whole read-only storage folder is not served at all by any release (the database cannot even be read), so that part is a unit check."""
    st = tn.state()
    global STORAGE
    STORAGE = tn.STORAGE = '/data/phoromatic'
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'touch %s/migrate.lock; chown 0:0 %s/migrate.lock; chmod 600 %s/migrate.lock' % (STORAGE, STORAGE, STORAGE)])
    status = first_request()
    check(status == 200, 'a lock file the server cannot open: the page is still served (%s)' % status)
    check(version() == 58, 'the step did not run')
    check(log_text().lower().count('schema 59 was not applied') == 1 and 'lock file' in log_text(), 'one log line, naming the lock file')
    for i in range(4):
        first_request()
    check(log_text().lower().count('schema 59 was not applied') == 1, 'four more requests add none')
    deferred_server_checks(st['aid'], st['msi'], lock_usable=False)
    bad = [l for l in log_errors() if 'Fatal' in l or 'Uncaught' in l]
    check(not bad, 'and there is no PHP fatal error %s' % bad[:2])
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'rm -f %s/migrate.lock %s/migrate.retry' % (STORAGE, STORAGE)])
    first_request()
    check(version() == FINAL, 'with the lock file usable again the next request runs the steps')
    # the marker when the storage folder cannot be written
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'rm -f %s/migrate.retry /tmp/benchy-migrate-retry-*; chmod 555 %s' % (STORAGE, STORAGE)])
    out = tn.srv_php('define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);include("/bench/pts-core/pts-core.php");pts_core::init();'
                     '$m = new ReflectionMethod("phoromatic_server", "migrate_deferred"); $m->setAccessible(true); $m->invoke(null, "test");')
    marker = retry_marker()
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'chmod 755 %s' % STORAGE])
    check(marker.startswith('/tmp/benchy-migrate-retry-'), 'storage not writable: the marker goes to the temporary folder %s' % marker)
    # a marker there that is not the server\'s own, or is a link, or is dated ahead is not honoured
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'rm -f %s /tmp/benchy-migrate-retry-*; touch %s' % (marker, marker)])
    code = ('define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);include("/bench/pts-core/pts-core.php");pts_core::init();'
            '$m = new ReflectionMethod("phoromatic_server", "migrate_retry_active"); $m->setAccessible(true); echo $m->invoke(null) ? "honoured" : "ignored";')
    check(tn.srv_php(code).strip() == 'ignored', 'a marker in /tmp owned by another user is not honoured')
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'rm -f %s; touch -d 2099-01-01 %s; chown 33:33 %s' % (marker, marker, marker)])
    check(tn.srv_php(code).strip() == 'ignored', 'a marker dated in the future is not honoured')
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'rm -f %s; ln -s /etc/passwd %s' % (marker, marker)])
    check(tn.srv_php(code).strip() == 'ignored', 'a marker that is a link is not honoured')
    subprocess.run(['docker', 'exec', '-u', '0', tn.SRV, 'sh', '-c', 'rm -f %s; touch %s; chown 33:33 %s' % (marker, marker, marker)])
    check(tn.srv_php(code).strip() == 'honoured', 'a fresh marker of the server\'s own user is honoured')


SIXTY_USERS = (('mgalpha2', 2), ('mgalpha10', 10), ('mgalpha3off', 3), ('mgjunk', 3))


def console_act(b, action, **fields):
    tok = b.token('/?server_tenants/new')
    s, h, body = b.post('/?r_server_action', dict(fields, action=action, token_submit=tok))
    return h.get('Location') or ''


def console_make(b, name, user):
    import re
    loc = console_act(b, 'tenant_create', tenant_name=name, register_username=user, register_password=tn.PW, register_password_confirm=tn.PW, register_email=user + '@example.com', seed_accountid='')
    m = re.search(r'server_tenants/(\w{6})$', loc)
    check(bool(m), 'the console makes account %s (%s)' % (user, loc))
    return m.group(1) if m else ''


def memberships():
    return {(r['UserName'], r['AccountID']): r for r in tn.sql('SELECT u.UserName, m.* FROM phoromatic_memberships m JOIN phoromatic_users u ON u.UserID = m.UserID')}


def legacy_passwords():
    return {r['UserName']: r['Password'] for r in tn.sql('SELECT UserName, Password FROM phoromatic_users')}


def phase_fixture_sixty():
    subprocess.run(['docker', 'exec', '-i', tn.SRV, 'sh', '/bench/benchy', 'phoromatic.set-root-admin-password'], input=tn.ROOT_PW + '\n', capture_output=True, text=True)
    root = tn.Browser().login_root()
    a, b, c = console_make(root, 'Mg Alpha', 'mgalpha'), console_make(root, 'Mg Beta', 'mgbeta'), console_make(root, 'Mg Gamma', 'mggamma')
    admin = tn.Browser().login('mgalpha')
    for name, lvl in SIXTY_USERS:
        tn.make_user(admin, name, lvl)
    uid = lambda n: tn.sql("SELECT UserID FROM phoromatic_users WHERE UserName='%s'" % n)[0]['UserID']
    admin.post('/?users', {'update_user_levels': uid('mgalpha3off'), 'admin_level_' + uid('mgalpha3off'): '-1', 'token_submit': admin.token('/?users')})
    tn.sql_exec("UPDATE phoromatic_users SET AdminLevel='1x' WHERE UserName='mgjunk'")
    for u in ('mgbeta', 'mggamma'):
        tn.cli('server-admin-grant', u)
    for step, extra in (('tenant_suspend', {}), ('tenant_delete', {'confirm_name': 'Mg Gamma'}), ('tenant_purge', {'confirm_name': 'Mg Gamma', 'confirm_id': c})):
        console_act(root, step, account_id=c, **extra)
    check(version() == 60 and not tn.sql("SELECT name FROM sqlite_master WHERE name='phoromatic_memberships'"), 'the fixture is at schema 60 with no membership table')
    check(sorted(roles()) == ['mgalpha', 'mgbeta', 'mggamma'], 'three server administrators, one of them of the purged account %s' % roles())
    check(tn.sql("SELECT PurgedOn FROM phoromatic_accounts WHERE AccountID='%s'" % c)[0]['PurgedOn'] is not None, 'the third account is purged')
    tn.save_state({'a': a, 'b': b, 'c': c, 'users': users(), 'passwords': legacy_passwords()})


def phase_sixty():
    st = tn.state()
    a, b, c = st['a'], st['b'], st['c']
    check(version() == 60 and not backups(61), 'before the first request: schema 60 and no backup for the step')
    check(first_request() == 200 and version() == FINAL, 'the first request runs the steps (61, and 62 after it): user_version %s' % version())
    m = memberships()
    want = {('mgalpha', a): 1, ('mgalpha2', a): 2, ('mgalpha10', a): 10, ('mgalpha3off', a): -1, ('mgjunk', a): 0, ('mgbeta', b): 1}
    check({k: v['AdminLevel'] for k, v in m.items()} == want, 'a membership for every user of an account that is not purged, at the level they had; none for the purged one; a level that is not a number is 0 %s' % {k: v['AdminLevel'] for k, v in m.items()})
    check(all(v['CreatedBy'] == 'migration' and v['Source'] == 'local' for v in m.values()), 'made by the migration, local')
    check(m[('mgalpha', a)]['LastUsedOn'] is not None, 'a user who had signed in has the time as LastUsedOn')
    cols = [r['name'] for r in tn.sql('PRAGMA table_info(phoromatic_users)')]
    check(cols.count('DisabledOn') == 1 and cols.count('LastAccountID') == 1, 'DisabledOn and LastAccountID exist once')
    check(users() == st['users'], 'the legacy levels are untouched')
    check(cols.count('PasswordHash') == 1 and cols.count('PasswordLegacyFp') == 1, 'PasswordHash and PasswordLegacyFp exist once (schema 62)')
    catalog_tables = sorted(r['name'] for r in tn.sql("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'phoromatic_catalog_%'"))
    check(catalog_tables == ['phoromatic_catalog_entries', 'phoromatic_catalog_grants', 'phoromatic_catalog_ledger', 'phoromatic_catalog_revoked', 'phoromatic_catalog_state', 'phoromatic_catalog_tiers'], 'the five catalog tables exist (schema 63), and the grants table of named catalogs (schema 68) %s' % catalog_tables)
    check([r['name'] for r in tn.sql('PRAGMA table_info(phoromatic_systems)')].count('AgentCapabilities') == 1 and [r['name'] for r in tn.sql('PRAGMA table_info(phoromatic_schedules_native_tests)')].count('Version') == 1
          and [r['name'] for r in tn.sql('PRAGMA table_info(phoromatic_v2_jobs)')].count('DeferredKind') == 1, 'AgentCapabilities, Version and DeferredKind exist once')
    check(tn.sql('SELECT COUNT(*) AS n FROM phoromatic_catalog_tiers')[0]['n'] == 0 and tn.sql('SELECT COUNT(*) AS n FROM phoromatic_catalog_state')[0]['n'] == 0, 'and the step imported nothing: no tier, no state row')
    check(all(v == '!' for v in legacy_passwords().values()), 'the drop (last step) took every legacy password hash: Password is "!" for everyone')
    wrapped_at_start = {r['UserName']: r['PasswordHash'] for r in tn.sql('SELECT UserName, PasswordHash FROM phoromatic_users')}
    check(all(r['PasswordHash'] and r['PasswordLegacyFp'] is None and r['PasswordScheme'] == 'legacy-wrapped' for r in tn.sql('SELECT PasswordHash, PasswordLegacyFp, PasswordScheme FROM phoromatic_users')),
          'nobody had a modern hash yet (a 60 database): every user is wrapped, the fingerprint is gone')
    check(roles().keys() == {'mgalpha', 'mgbeta'}, 'the role of the purged account\'s user is removed, the others stay %s' % roles())
    rev = audit('server_role_revoked')
    check(len(rev) == 1 and rev[0]['SubjectLabel'] == 'mggamma' and rev[0]['ActorType'] == 'migration' and 'purged' in json.loads(rev[0]['Detail'])['why'], 'with one audit row from the migration saying why %s' % [(r['SubjectLabel'], r['Detail']) for r in rev])
    mig = [json.loads(r['Detail']) for r in audit('migration') if json.loads(r['Detail']).get('to') == 61]
    mig62 = [json.loads(r['Detail']) for r in audit('migration') if json.loads(r['Detail']).get('to') == 62]
    mig63 = [json.loads(r['Detail']) for r in audit('migration') if json.loads(r['Detail']).get('to') == 63]
    check(len(mig63) == 1 and mig63[0]['from'] == 62 and mig63[0]['backup'].startswith('phoromatic-pre-61-') and mig63[0]['note'] == 'catalog tables created', 'one migration row for the catalog step, with the request\'s one backup %s' % mig63)
    mig66 = [json.loads(r['Detail']) for r in audit('migration') if json.loads(r['Detail']).get('to') == 67]
    check(len(mig66) == 1 and mig66[0]['from'] == 66 and mig66[0]['backup'].startswith('phoromatic-pre-61-') and mig66[0]['kept_modern'] == 0 and mig66[0]['wrapped'] == len(st['passwords']) and 'Password' not in json.dumps(mig66),
          'one migration row for the drop, counts only (nobody had a modern hash: every user wrapped), the request\'s one backup %s' % mig66)
    mig68 = [json.loads(r['Detail']) for r in audit('migration') if json.loads(r['Detail']).get('to') == GRANTS_STEP]
    check(len(mig68) == 1 and mig68[0]['from'] == GRANTS_STEP - 1 and mig68[0]['backup'].startswith('phoromatic-pre-61-') and mig68[0]['catalogs_kept'] == 0 and mig68[0]['private_granted'] == 2, 'one migration row for the named catalog step: no catalog to keep, private granted to the two accounts that are not purged %s' % mig68)
    check(len(mig62) == 1 and mig62[0]['from'] == 61 and mig62[0]['backup'].startswith('phoromatic-pre-61-'), 'one migration row for the password step, with the request\'s one backup %s' % mig62)
    check(len(mig) == 1 and mig[0]['from'] == 60 and mig[0]['memberships_made'] == 6 and mig[0]['server_roles_removed'] == ['mggamma'] and mig[0]['backup'].startswith('phoromatic-pre-61-'), 'one migration row for the step %s' % mig)
    bk = backups(61)
    check(len(bk) == 1 and bk[0].startswith('600 '), 'one backup, at 0600 %s' % bk)
    if bk:
        facts = tn.srv_php('$d=new SQLite3("%s/backups/%s", SQLITE3_OPEN_READONLY); echo json_encode(array($d->querySingle("PRAGMA user_version"), (int)$d->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name=\'phoromatic_memberships\'"), (int)$d->querySingle("SELECT COUNT(*) FROM phoromatic_server_roles")));' % (STORAGE, bk[0].split()[1]))
        check(json.loads(facts) == [60, 0, 3], 'the backup is the database as it was: schema 60, no membership table, three roles %s' % facts)
    for u in ('mgalpha', 'mgalpha2', 'mgalpha10', 'mgbeta'):
        try:
            ok = bool(tn.Browser().login(u))
        except AssertionError:
            ok = False
        check(ok, '%s signs in' % u)
    after = {r['UserName']: r for r in tn.sql('SELECT UserName, Password, PasswordHash, PasswordLegacyFp, PasswordScheme FROM phoromatic_users')}
    check(all(after[u]['PasswordHash'] != wrapped_at_start[u] and after[u]['PasswordScheme'] is None and after[u]['Password'] == '!' for u in ('mgalpha', 'mgalpha2', 'mgalpha10', 'mgbeta')),
          'each sign-in swapped the wrap for a plain modern hash')
    check(all(after[u]['PasswordHash'] == wrapped_at_start[u] and after[u]['PasswordScheme'] == 'legacy-wrapped' for u in ('mgalpha3off', 'mgjunk')), 'a refused sign-in changed nothing')
    for u, why in (('mgalpha3off', 'turned off in the account'), ('mgjunk', 'a level that was never a number'), ('mggamma', 'the account was purged')):
        b_ = tn.Browser()
        b_.get('/')
        check('Log-In Successful' not in b_.post('/?login', {'username': u, 'password': tn.PW})[2], '%s is still refused (%s)' % (u, why))
    lst = tn.cli('server-admin-list')
    check('mgalpha' in lst and 'mgbeta' in lst and 'mggamma' not in lst, 'server-admin-list lists the two who remain')
    snapshot = (memberships(), audit(), roles(), backups(61))
    restart_server()
    for i in range(3):
        urllib.request.urlopen(tn.BASE + '/', timeout=30).read()
    check((memberships(), audit(), roles(), backups(61)) == snapshot and version() == FINAL, 'running it again (restart, three more requests) changes nothing')
    tn.sql_exec('PRAGMA user_version = 60')
    urllib.request.urlopen(tn.BASE + '/', timeout=30).read()
    check(version() == FINAL and {k: v['AdminLevel'] for k, v in memberships().items()} == want and roles().keys() == {'mgalpha', 'mgbeta'}, 'the step repeated after a version put back adds no membership and no second removal')
    check(len(backups(61)) == 2 and len(audit('server_role_revoked')) == 1, 'but takes a fresh backup, and revokes nothing twice')
    hashes = {r['UserName']: (r['PasswordHash'], r['PasswordLegacyFp']) for r in tn.sql('SELECT UserName, PasswordHash, PasswordLegacyFp FROM phoromatic_users')}
    tn.sql_exec('INSERT INTO phoromatic_catalog_state (Singleton, StateVersion, RetiredBelow) VALUES (1, 1, 7)')   # (a catalog row that a rerun of the step must leave alone)
    tn.sql_exec('PRAGMA user_version = 61')
    urllib.request.urlopen(tn.BASE + '/', timeout=30).read()
    cols = [r['name'] for r in tn.sql('PRAGMA table_info(phoromatic_users)')]
    check(version() == FINAL and cols.count('PasswordHash') == 1 and cols.count('PasswordLegacyFp') == 1 and {r['UserName']: (r['PasswordHash'], r['PasswordLegacyFp']) for r in tn.sql('SELECT UserName, PasswordHash, PasswordLegacyFp FROM phoromatic_users')} == hashes,
          'the password step repeated after a version put back adds no column and changes no hash')
    check([r['name'] for r in tn.sql('PRAGMA table_info(phoromatic_systems)')].count('AgentCapabilities') == 1 and tn.sql('SELECT RetiredBelow FROM phoromatic_catalog_state')[0]['RetiredBelow'] == 7
          and len([r for r in audit('migration') if json.loads(r['Detail']).get('to') == 63]) == 3, 'the catalog step repeated after a version put back (here the second time: the first was from 60) adds no column, keeps the catalog rows, and says so in the audit each time it runs')
    check(not log_errors(), 'the server log has no PHP warning, notice or fatal error %s' % log_errors()[:3])


def phase_sixty_race():
    check(version() == 60 and not backups(61), 'before the requests: schema 60, no backup')
    barrier = threading.Barrier(8)
    results = []

    def go():
        barrier.wait()
        try:
            results.append(urllib.request.urlopen(tn.BASE + '/', timeout=120).status)
        except Exception as e:
            results.append(str(e))
    threads = [threading.Thread(target=go) for _ in range(8)]
    [t.start() for t in threads]
    [t.join() for t in threads]
    check(results == [200] * 8 and version() == FINAL, 'all eight requests are served, schema %d %s' % (FINAL, results))
    check(len(backups(61)) == 1, 'one backup, not eight %s' % backups(61))
    check(len([r for r in audit('migration') if json.loads(r['Detail']).get('to') == 61]) == 1 and len(audit('server_role_revoked')) == 1, 'one set of audit rows')
    check(len(memberships()) == 6, 'six memberships, once each')
    check(not log_errors(), 'no PHP warning, notice or fatal error in the server log %s' % log_errors()[:3])


if __name__ == '__main__':
    globals()['phase_' + sys.argv[1].replace('-', '_')]()
    print('FAILURES %d' % len(failures))
    sys.exit(1 if failures else 0)
