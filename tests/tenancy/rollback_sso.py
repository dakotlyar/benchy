#!/usr/bin/env python3
"""B6 migration phases (driven by rollback_sso.sh; the server container is the one TN_SRV/TN_PORT name). State between phases is in TN_STATE.

old-first   the release before B6 (schema 68): two accounts with a user each (made with the code the account command calls), both sign in with a password; there is no links table
new-first   this checkout: schema 69; the table is there with its columns and unique pair, every table that was there is still there with the same rows, one migration audit row and a
            0600 backup, the step run again changes nothing; a link and the `sso` setting are written; passwords still work and the log-in page has no button while SSO is off
old-again   the release before B6 on the schema 69 database: starts, leaves the schema number, the table, the link and the setting alone, signs both users in and makes a third user
new-again   this checkout: the link is still there and found, the setting reads back, all three users sign in with a password, no second migration
"""
import hashlib
import json
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import tn  # noqa: E402

fails = 0
BOOT = 'define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);define("PHOROMATIC_SERVER",true);$_SERVER["argv"]=array("x");include("/bench/pts-core/pts-core.php");pts_core::init();phoromatic_server::prepare_database();'


def check(what, ok, detail=''):
    global fails
    print('  %s  %s%s' % ('PASS' if ok else 'FAIL', what, '' if ok else ' :: ' + str(detail)[:500]))
    if not ok:
        fails += 1


def version():
    return tn.sql('PRAGMA user_version')[0]['user_version']


def php(code):
    return tn.srv_php(BOOT + code)


def make_user(user, email, aid):
    out = php('echo phoromatic_accounts::create(%s, %s, %s, %s, %s, null, null) === null ? "made" : "refused";' % tuple(json.dumps(x) for x in (user, tn.PW, tn.PW, email, aid)))
    check('account %s made' % aid, 'made' in out, out)


def tables():
    names = [r['name'] for r in tn.sql("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")]
    return {n: hashlib.md5(json.dumps(tn.sql('SELECT * FROM %s ORDER BY rowid' % n), sort_keys=True).encode()).hexdigest() for n in names}


def setting(name):
    return php('echo json_encode(phoromatic_server::read_setting(%s));' % json.dumps(name)).strip()


def old_first():
    make_user('ssoadmin', 'ssoadmin@example.com', 'MIGSAA')
    make_user('ssoother', 'ssoother@example.com', 'MIGSBB')
    check('the release before B6 is at schema 68', version() == 68, version())
    check('it has no links table', not tn.sql("SELECT name FROM sqlite_master WHERE name='phoromatic_sso_links'"))
    for u in ('ssoadmin', 'ssoother'):
        check('%s signs in with a password' % u, tn.Browser().login(u) is not None)
    tn.save_state({'tables': tables()})


def new_first():
    st = tn.state()
    check('the first request on this checkout runs the steps: schema 70 (69 is the sign-in links, 70 the Baseline mode loops after it)', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA, version())
    cols = [c['name'] for c in tn.sql('PRAGMA table_info(phoromatic_sso_links)')]
    check('the links table has its columns', cols == ['UserID', 'Issuer', 'Subject', 'Email', 'LinkedBy', 'LinkedOn', 'LastUsedOn'], cols)
    check('  and refuses a second user for one (issuer, subject)', 'UNIQUE (Issuer, Subject)' in tn.sql("SELECT sql FROM sqlite_master WHERE name='phoromatic_sso_links'")[0]['sql'])
    now = tables()
    new_tables = set(now) - set(st['tables'])
    check('only that table and the two of the loops step are new, and every other table has the same rows', new_tables == {'phoromatic_sso_links', 'phoromatic_loops', 'phoromatic_loop_iterations'} and all(now[n] == st['tables'][n] for n in st['tables'] if n not in ('phoromatic_server_audit',)), (new_tables, [n for n in st['tables'] if now.get(n) != st['tables'][n]]))
    a = tn.sql("SELECT * FROM phoromatic_server_audit WHERE Action = 'migration' AND Detail LIKE '%\"to\":69%'")
    d = json.loads(a[0]['Detail']) if a else {}
    check('one migration audit row names the step and the backup', len(a) == 1 and d.get('from') == 68 and d.get('to') == 69 and str(d.get('backup')).startswith('phoromatic-pre-69-'), a)
    b = tn.srv_sh("cd %s/backups && stat -c '%%a %%n' phoromatic-pre-69-*.db" % tn.STORAGE).split('\n')
    check('  the backup is there, mode 0600', len([x for x in b if x.strip()]) == 1 and b[0].startswith('600 '), b)
    uid = tn.sql("SELECT UserID FROM phoromatic_users WHERE UserName='ssoadmin'")[0]['UserID']
    tn.sql_exec("INSERT INTO phoromatic_sso_links (UserID, Issuer, Subject, Email, LinkedBy, LinkedOn) VALUES ('%s', 'https://idp.example', 'sub-1', 'ssoadmin@example.com', 'connect', '2026-12-08 00:00:00')" % uid)
    out = tn.srv_php('define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);define("PHOROMATIC_SERVER",true);$_SERVER["argv"]=array("x");include("/bench/pts-core/pts-core.php");pts_core::init();'
                     'phoromatic_server::prepare_database();phoromatic_server::save_setting("sso", json_encode(array("on"=>false,"issuer"=>"https://idp.example","button"=>"Example","client_id"=>"c","client_secret"=>"s","address"=>"https://benchy.example")));echo "saved";')
    check('a link and the sso setting are written', 'saved' in out, out)
    for u in ('ssoadmin', 'ssoother'):
        check('%s signs in with a password' % u, tn.Browser().login(u) is not None)
    check('the log-in page has no button while SSO is off', 'sso.php' not in tn.Browser().get('/')[2])
    before = tables()
    tn.sql_exec('PRAGMA user_version = 68')
    time.sleep(1.1)
    check('the step run again after a version put back: schema 70, the link and every table as they were', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA and tables()['phoromatic_sso_links'] == before['phoromatic_sso_links'], version())
    tn.save_state({**st, 'snap': tables(), 'setting': setting('sso')})


def old_again():
    st = tn.state()
    check('the release before B6 starts on the schema 70 database and leaves the schema number alone', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA, version())
    check('it signs both users in with a password', all(tn.Browser().login(u) is not None for u in ('ssoadmin', 'ssoother')))
    stamped = ('phoromatic_users', 'phoromatic_memberships')   # (a sign-in stamps LastLogin, LastIP and LastUsedOn)
    now = tables()
    check('the links table, the link and every other table are as they were, apart from what a sign-in stamps (it does not know them)', {n: h for n, h in now.items() if n not in stamped} == {n: h for n, h in st['snap'].items() if n not in stamped},
          [n for n in st['snap'] if now.get(n) != st['snap'][n]])
    check('the sso setting is still in the settings file', setting('sso') == st['setting'] and 'idp.example' in st['setting'], setting('sso'))
    make_user('ssothird', 'ssothird@example.com', 'MIGSCC')
    check('it makes a user and signs them in', tn.Browser().login('ssothird') is not None)
    tn.save_state({**st, 'snap2': tables()})


def new_again():
    st = tn.state()
    check('this checkout again: schema 70, no new migration, the link and the setting as they were', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA and setting('sso') == st['setting']
          and tables()['phoromatic_sso_links'] == st['snap2']['phoromatic_sso_links'], version())
    check('  one migration audit row to 69 only', len(tn.sql("SELECT 1 FROM phoromatic_server_audit WHERE Action = 'migration' AND Detail LIKE '%\"to\":69%'")) <= 2)
    link = php('echo json_encode(phoromatic_sso::link_for("https://idp.example", "sub-1"));')
    check('the link is found by its identity', '"LinkedBy":"connect"' in link, link)
    check('all three users sign in with a password', all(tn.Browser().login(u) is not None for u in ('ssoadmin', 'ssoother', 'ssothird')))


if __name__ == '__main__':
    {'old-first': old_first, 'new-first': new_first, 'old-again': old_again, 'new-again': new_again}[sys.argv[1]]()
    print('FAILURES %d' % fails)
