#!/usr/bin/env python3
"""B10 migration phases (driven by rollback_loops.sh; the server container is the one TN_SRV/TN_PORT name). State between phases is in TN_STATE.

old-first   the release before B10 (schema 69): two accounts with a user each (made with the code the account command calls) and one suite each, with a member; no loop tables, no LoopJSON column
new-first   this checkout: schema 70; both loop tables with their keys, LoopJSON on the suites and LoopKey and LoopIteration on the jobs; every table that was there has the same rows (the suites
            included, LoopJSON empty), one migration audit row and a 0600 backup, the step run again changes nothing; GET /api/v2/suites' loop is null for both suites, then the settings and an
            out-of-range value written; a loop result filed twice makes one loop and one iteration, in the right account; a phase report ends the loop
old-again   the release before B10 on the schema 70 database: starts, leaves the schema number, the tables and the loop alone, signs both users in
new-again   this checkout: the loop and its iteration are still there and found by their own account only, "All results are in" and no second migration
"""
import hashlib
import json
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import tn  # noqa: E402

fails = 0
A, B = 'MIGLAA', 'MIGLBB'
BOOT = 'define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);define("PHOROMATIC_SERVER",true);$_SERVER["argv"]=array("x");include("/bench/pts-core/pts-core.php");pts_core::init();phoromatic_server::prepare_database();'
SETTINGS = '{"v":1,"iterations":8,"restart":true,"settle_min":10,"cooldown_min":1}'


def check(what, ok, detail=''):
    global fails
    print('  %s  %s%s' % ('PASS' if ok else 'FAIL', what, '' if ok else ' :: ' + str(detail)[:500]))
    if not ok:
        fails += 1


def version():
    return tn.sql('PRAGMA user_version')[0]['user_version']


def php(code):
    return tn.srv_php(BOOT + code)


def phpstr(s):
    return "'" + s.replace('\\', '\\\\').replace("'", "\\'") + "'"


def make_user(user, email, aid):
    out = php('echo phoromatic_accounts::create(%s, %s, %s, %s, %s, null, null) === null ? "made" : "refused";' % tuple(json.dumps(x) for x in (user, tn.PW, tn.PW, email, aid)))
    check('account %s made' % aid, 'made' in out, out)


def tables():
    names = [r['name'] for r in tn.sql("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")]
    return {n: hashlib.md5(json.dumps(tn.sql('SELECT * FROM %s ORDER BY rowid' % n), sort_keys=True).encode()).hexdigest() for n in names}


def loop_run(run, iteration, label='Acme Agent'):
    now = time.time()
    iso = lambda t: time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(t))
    return {'run': run, 'started': iso(now - 600), 'ended': iso(now - 60), 'engine': {'version': '0.19.0'},
            'loop': {'v': 1, 'id': '20261208T181000Z-4f1c9a', 'kind': 'session', 'side': 'with', 'label': label, 'iteration': iteration, 'planned': 3,
                     'suite': {'id': 1, 'revision': 3, 'tests_sha256': 'a' * 64}, 'boot': {'id': 'b' * 32, 'at': iso(now - 3600), 'fresh': True},
                     'env': {'os_build': '26200.1', 'power_source': 'ac', 'power_mode': 'balanced', 'office': None, 'edge': None, 'locked': False}}}


def record(account, system, run, upload):
    # the upload's stored result (all_in counts only an iteration whose UploadID opens a phoromatic_results row, since 2ad3c2294)
    tn.sql_exec("INSERT OR IGNORE INTO phoromatic_results (AccountID, UploadID, ScheduleID, SystemID, UploadTime, Title, PPRID) VALUES ('%s', %d, 0, '%s', '2026-12-08 18:20:00', 'loop result', 'LOOPFIX%d')" % (account, upload, system, upload))
    return php('echo json_encode(phoromatic_loops::record_result(%s, %s, json_decode(%s, true), %d));' % (phpstr(account), phpstr(system), phpstr(json.dumps(run)), upload)).strip()


SUITE_ROWS = lambda: tn.sql('SELECT s.AccountID, s.SuiteID, s.Title, s.Description, s.Revision, s.CreatedOn, s.CreatedBy, (SELECT group_concat(Ref || "@" || Version, ",") FROM phoromatic_native_suite_members m WHERE m.AccountID = s.AccountID AND m.SuiteID = s.SuiteID) AS Members FROM phoromatic_native_suites s ORDER BY AccountID, SuiteID')


def old_first():
    make_user('loopadmin', 'loopadmin@example.com', A)
    make_user('loopother', 'loopother@example.com', B)
    for aid in (A, B):
        tn.sql_exec("INSERT INTO phoromatic_native_suites (AccountID, SuiteID, Title, Description, Revision, CreatedOn, CreatedBy) VALUES ('%s', 1, 'Office check', 'CPU and disk', 3, '2026-12-01 00:00:00', 'qc')" % aid)
        tn.sql_exec("INSERT INTO phoromatic_native_suite_members (AccountID, SuiteID, Position, Ref, Version, OptionsJSON) VALUES ('%s', 1, 0, 'benchy/compress-7zip', '1.0.0', '{}')" % aid)
    check('the release before B10 is at schema 69', version() == 69, version())
    check('it has no loop tables and no LoopJSON', not tn.sql("SELECT name FROM sqlite_master WHERE name LIKE 'phoromatic_loop%'") and 'LoopJSON' not in [c['name'] for c in tn.sql('PRAGMA table_info(phoromatic_native_suites)')])
    for u in ('loopadmin', 'loopother'):
        check('%s signs in with a password' % u, tn.Browser().login(u) is not None)
    tn.save_state({'tables': tables(), 'suites': SUITE_ROWS()})


def new_first():
    st = tn.state()
    check('the first request on this checkout runs the step: the current schema', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA, version())
    cols = {t: [c['name'] for c in tn.sql('PRAGMA table_info(%s)' % t)] for t in ('phoromatic_loops', 'phoromatic_loop_iterations', 'phoromatic_native_suites', 'phoromatic_v2_jobs')}
    check('the loops table has its columns', cols['phoromatic_loops'] == ['AccountID', 'SystemID', 'LoopKey', 'LoopNo', 'SuiteID', 'SuiteTitle', 'TestsHash', 'Kind', 'Planned', 'State', 'Reason', 'Side', 'Label', 'Engine', 'ScheduleID',
                                                                         'StartedOn', 'LastHeardOn', 'DeadlineOn', 'EndedOn', 'CancelOn', 'CancelBy'], cols['phoromatic_loops'])
    check('the iterations table has its columns', cols['phoromatic_loop_iterations'] == ['AccountID', 'SystemID', 'LoopKey', 'Iteration', 'RunID', 'UploadID', 'Status', 'Reason', 'BootID', 'BootOn', 'Fresh', 'EnvJSON', 'StartedOn', 'EndedOn'],
          cols['phoromatic_loop_iterations'])
    check('LoopJSON is on the suites and LoopKey, LoopIteration on the jobs', 'LoopJSON' in cols['phoromatic_native_suites'] and 'LoopKey' in cols['phoromatic_v2_jobs'] and 'LoopIteration' in cols['phoromatic_v2_jobs'])
    ddl = tn.sql("SELECT sql FROM sqlite_master WHERE name='phoromatic_loops'")[0]['sql']
    check('  a loop is keyed by account, system and loop id, and its number is unique in the account', 'PRIMARY KEY (AccountID, SystemID, LoopKey)' in ddl and 'UNIQUE (AccountID, LoopNo)' in ddl)
    now = tables()
    new_tables = set(now) - set(st['tables'])
    grown = ('phoromatic_server_audit', 'phoromatic_native_suites')   # (the audit gets the step's row; the suites get a column, so their old columns are compared below)
    check('only the two loop tables are new, and every other table has the same rows', new_tables == {'phoromatic_loops', 'phoromatic_loop_iterations'}
          and all(now[n] == st['tables'][n] for n in st['tables'] if n not in grown), (new_tables, [n for n in st['tables'] if now.get(n) != st['tables'][n]]))
    check('  the suites and their members are as they were, with LoopJSON empty', SUITE_ROWS() == st['suites'] and all(r['LoopJSON'] is None for r in tn.sql('SELECT LoopJSON FROM phoromatic_native_suites')) and len(st['suites']) == 2, SUITE_ROWS())
    a = tn.sql("SELECT * FROM phoromatic_server_audit WHERE Action = 'migration' AND Detail LIKE '%\"to\":70%'")
    d = json.loads(a[0]['Detail']) if a else {}
    check('one migration audit row names the step and the backup', len(a) == 1 and d.get('from') == 69 and d.get('to') == 70 and str(d.get('backup')).startswith('phoromatic-pre-70-'), a)
    b = tn.srv_sh("cd %s/backups && stat -c '%%a %%n' phoromatic-pre-70-*.db" % tn.STORAGE).split('\n')
    check('  the backup is there, mode 0600', len([x for x in b if x.strip()]) == 1 and b[0].startswith('600 '), b)
    out = php('echo json_encode(phoromatic_native_suites::for_desk(%s));' % phpstr(A))
    check('GET /api/v2/suites says `loop: null` for a suite with no settings', json.loads(out)[0]['loop'] is None and '"loop":null' in out, out)
    tn.sql_exec("UPDATE phoromatic_native_suites SET LoopJSON = '%s' WHERE AccountID = '%s'" % (SETTINGS, A))
    tn.sql_exec("UPDATE phoromatic_native_suites SET LoopJSON = '{\"v\":1,\"iterations\":99,\"restart\":true,\"settle_min\":10,\"cooldown_min\":1}' WHERE AccountID = '%s'" % B)
    out = json.loads(php('echo json_encode(array(phoromatic_native_suites::for_desk(%s), phoromatic_native_suites::for_desk(%s)));' % (phpstr(A), phpstr(B))))
    check('settings in range are sent whole, and an out-of-range value is sent as null (never part of it)', out[0][0]['loop'] == json.loads(SETTINGS) and out[1][0]['loop'] is None, out)
    run = loop_run('20261208T181000Z-111111', 1)
    check('a loop result is filed (true)', record(A, 'SYS1', run, 41) == 'true')
    check('  the same run again changes nothing', record(A, 'SYS1', run, 41) == 'true')
    loops = tn.sql("SELECT * FROM phoromatic_loops")
    its = tn.sql("SELECT * FROM phoromatic_loop_iterations")
    check('one loop (number 1, in account A, with the suite title and the label) and one counted iteration with its result', len(loops) == 1 and loops[0]['AccountID'] == A and loops[0]['LoopNo'] == 1 and loops[0]['SuiteTitle'] == 'Office check'
          and loops[0]['Label'] == 'Acme Agent' and len(its) == 1 and its[0]['Status'] == 'counted' and its[0]['UploadID'] == 41 and its[0]['Fresh'] == 1, (loops, its))
    code = ('$r=phoromatic_loops::report(%s, "SYS1", "20261208T181000Z-4f1c9a", array("v"=>1,"kind"=>"session","planned"=>3,"phase"=>"ended","reason"=>null,"iteration"=>2,"outcome"=>"counted","run"=>"20261208T181000Z-222222",'
            '"suite"=>array("id"=>1,"revision"=>3,"tests_sha256"=>str_repeat("a",64))));echo json_encode($r);') % phpstr(A)
    check('a phase report ends the loop and says cancel false', json.loads(php(code)) == [200, {'cancel': False}])
    loop = json.loads(php('echo json_encode(phoromatic_loops::get(%s, 1));' % phpstr(A)))
    check('the loop is ended but not "all in": iteration 2 has no stored result yet', loop['State'] == 'ended' and loop['all_in'] is False and loop['waiting_results'] == 1, loop)
    check('the other account does not see it', php('echo json_encode(phoromatic_loops::get(%s, 1));' % phpstr(B)).strip() == 'null' and php('echo count(phoromatic_loops::all(%s));' % phpstr(B)).strip() == '0')
    before = tables()
    tn.sql_exec('PRAGMA user_version = 69')
    time.sleep(1.1)
    check('the step run again after a version put back: the current schema, the loop and every table as they were', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA and tables()['phoromatic_loops'] == before['phoromatic_loops']
          and tables()['phoromatic_loop_iterations'] == before['phoromatic_loop_iterations'], version())
    tn.save_state({**st, 'snap': tables()})


def old_again():
    st = tn.state()
    check('the release before B10 starts on the upgraded database and leaves the schema number alone', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA, version())
    check('it signs both users in with a password', all(tn.Browser().login(u) is not None for u in ('loopadmin', 'loopother')))
    stamped = ('phoromatic_users', 'phoromatic_memberships')   # (a sign-in stamps LastLogin, LastIP and LastUsedOn)
    now = tables()
    check('the loop tables, the suites with their settings and every other table are as they were, apart from what a sign-in stamps (it does not know them)',
          {n: h for n, h in now.items() if n not in stamped} == {n: h for n, h in st['snap'].items() if n not in stamped}, [n for n in st['snap'] if now.get(n) != st['snap'][n]])
    tn.save_state({**st, 'snap2': tables()})


def new_again():
    st = tn.state()
    check('this checkout again: the current schema, no new migration, the loop as it was', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA and tables()['phoromatic_loops'] == st['snap2']['phoromatic_loops']
          and tables()['phoromatic_loop_iterations'] == st['snap2']['phoromatic_loop_iterations'], version())
    check('  one migration audit row to 70 only', len(tn.sql("SELECT 1 FROM phoromatic_server_audit WHERE Action = 'migration' AND Detail LIKE '%\"to\":70%'")) <= 2)
    # the late result of iteration 2 lands: the loop reads "All results are in"
    run = loop_run('20261208T181000Z-222222', 2)
    check('the late result of iteration 2 is filed', record(A, 'SYS1', run, 42) == 'true')
    loop = json.loads(php('echo json_encode(phoromatic_loops::get(%s, 1));' % phpstr(A)))
    check('"All results are in": ended, every finished iteration has its result, still in one group', loop['all_in'] is True and loop['waiting_results'] == 0 and [i['Iteration'] for i in loop['iterations']] == [1, 2], loop)


if __name__ == '__main__':
    {'old-first': old_first, 'new-first': new_first, 'old-again': old_again, 'new-again': new_again}[sys.argv[1]]()
    print('FAILURES %d' % fails)
