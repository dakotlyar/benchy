#!/usr/bin/env python3
"""Native tickets migration phases (driven by rollback_tickets.sh; the server container is the one TN_SRV/TN_PORT name). State between phases is in TN_STATE.

old-first   the release before schema 71 (schema 70): two accounts with a user each, systems with agent tokens, a PTS schedule and a native schedule, two PTS tickets (one active, one ended) and results
new-first   this checkout: schema 71; the three new columns are NULL on every old row, every old column of every old row is as it was, one migration audit row and a 0600 backup, the step run again changes
            nothing; the old schedules, tickets and results are listed; then a native ticket is ended (and one left active as the control), each with a trigger waiting
old-again   the release before schema 71 on the schema 71 database: starts, leaves the schema number alone, signs in, lists every schedule, PTS ticket and result, and the ended native ticket issues
            nothing to its system (the control ticket, not ended, does: the reason the downgrade note says to end native tickets first)
new-again   this checkout: schema 71, no second migration, the tickets as they were
"""
import hashlib
import json
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import tn  # noqa: E402

fails = 0
A, B = 'MIGTAA', 'MIGTBB'
BOOT = 'define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);define("PHOROMATIC_SERVER",true);$_SERVER["argv"]=array("x");include("/bench/pts-core/pts-core.php");pts_core::init();phoromatic_server::prepare_database();'
MID = {'S1': 'a1' * 32, 'S2': 'b2' * 32}
NEW_COLUMNS = {'phoromatic_benchmark_tickets': ('Engine', 'ScheduleID'), 'phoromatic_schedules': ('TicketID',)}
STAMPED = ('phoromatic_users', 'phoromatic_memberships', 'phoromatic_systems', 'phoromatic_v2_jobs', 'phoromatic_system_tokens')   # (a sign-in or a poll stamps these)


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


def tables(skip_new=False):
    """md5 of every table's rows; with skip_new, only the columns the release before schema 71 had"""
    out = {}
    for r in tn.sql("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"):
        n = r['name']
        drop = NEW_COLUMNS.get(n, ()) if skip_new else ()
        cols = [c['name'] for c in tn.sql('PRAGMA table_info(%s)' % n) if c['name'] not in drop]
        rows = tn.sql('SELECT %s FROM %s ORDER BY rowid' % (', '.join('"%s"' % c for c in cols), n))
        out[n] = hashlib.md5(json.dumps(rows, sort_keys=True).encode()).hexdigest()
    return out


def poll(system):
    st, body = tn.post_json('/api/v2/agent/poll', {'state': 'idle', 'busy_reason': None, 'current_job': None, 'machine_id': MID[system]}, state_tokens()[system])
    return st, body


def state_tokens():
    return tn.state()['tokens']


def listed(user, path, *titles):
    """the page of a signed-in user shows every title"""
    st, _, body = tn.Browser().login(user).get(path)
    missing = [t for t in titles if t not in body]
    return st == 200 and not missing, missing


OLD_TITLES = {'sched': ['mig pts nightly', 'mig native daily'], 'tickets': ['mig pts ticket active', 'mig pts ticket ended'], 'results': ['mig result one', 'mig result two']}


def old_first():
    make_user('tktadmin', 'tktadmin@example.com', A)
    make_user('tktother', 'tktother@example.com', B)
    tokens = {}
    for sid in ('S1', 'S2'):
        tn.sql_exec("INSERT INTO phoromatic_systems (AccountID, SystemID, Title, State, MachineSelfID, EnginePolicy, CreatedOn, LastCommunication) VALUES ('%s', '%s', 'mig %s', 1, 'msi-%s', 'native', '2026-12-01 10:00:00', '2026-12-01 10:00:00')" % (A, sid, sid, sid))
        tokens[sid] = tn.add_token_agent(A, sid)
    tn.sql_exec("INSERT INTO phoromatic_systems (AccountID, SystemID, Title, State, MachineSelfID, CreatedOn, LastCommunication) VALUES ('%s', 'SB', 'mig SB', 1, 'msi-SB', '2026-12-01 10:00:00', '2026-12-01 10:00:00')" % B)
    sched = "INSERT INTO phoromatic_schedules (AccountID, ScheduleID, Title, Description, State, ActiveOn, RunAt, RunTargetSystems, RunTargetGroups, RunPriority, LastModifiedBy) VALUES ('%s', %d, '%s', 'mig', 1, '1', '03.00', '%s', '', 100, 'qc')"
    tn.sql_exec(sched % (A, 1, 'mig pts nightly', 'S1'))
    tn.sql_exec(sched % (A, 2, 'mig native daily', 'S1'))
    tn.sql_exec(sched % (B, 1, 'mig other account schedule', 'SB'))
    tn.sql_exec("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, Description, AddedOn, AddedBy, Version, Kind) VALUES ('%s', 2, 0, 'benchy/stream', '{}', 'd', 'now', 'qc', '1.0.0', 'test')" % A)
    now = int(time.time())
    tkt = "INSERT INTO phoromatic_benchmark_tickets (AccountID, TicketID, TicketIssueTime, Title, ResultIdentifier, SuiteToRun, Description, State, LastModifiedBy, RunTargetSystems, RunTargetGroups) VALUES ('%s', %d, %d, '%s', '', 'mig suite', 'mig', %d, 'qc', 'S1', '')"
    tn.sql_exec(tkt % (A, 1, now - 3600, 'mig pts ticket active', 1))
    tn.sql_exec(tkt % (A, 2, now - 7200, 'mig pts ticket ended', 0))
    res = "INSERT INTO phoromatic_results (AccountID, UploadID, ScheduleID, SystemID, UploadTime, Title, PPRID, BenchmarkTicketID) VALUES ('%s', %d, %d, '%s', '2026-12-10 10:00:00', '%s', '%s', %s)"
    tn.sql_exec(res % (A, 1, 1, 'S1', 'mig result one', 'MIGRES1', 1))
    tn.sql_exec(res % (A, 2, 0, 'S1', 'mig result two', 'MIGRES2', 'NULL'))
    tn.sql_exec(res % (B, 3, 1, 'SB', 'mig other result', 'MIGRES3', 'NULL'))
    tn.cli('phoromatic-v2-allow-http', 'on', '--tenant', A)   # the agent API answers plain HTTP on a test rig
    check('the release before native tickets is at schema 70', version() == 70, version())
    check('it has none of the new columns', not any(c['name'] in cols for t, cols in NEW_COLUMNS.items() for c in tn.sql('PRAGMA table_info(%s)' % t)))
    for u in ('tktadmin', 'tktother'):
        check('%s signs in with a password' % u, tn.Browser().login(u) is not None)
    tn.save_state({'tokens': tokens, 'tables': tables()})


def new_first():
    st = tn.state()
    check('the first request on this checkout runs the step: the current schema', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA, version())
    check('the current schema is 71 (this check is for that step)', tn.FINAL_SCHEMA == 71, tn.FINAL_SCHEMA)
    for t, cols in NEW_COLUMNS.items():
        have = [c['name'] for c in tn.sql('PRAGMA table_info(%s)' % t)]
        check('%s has %s' % (t, ', '.join(cols)), all(c in have for c in cols), have)
    check('every new column reads NULL on every old row',
          not tn.sql('SELECT 1 FROM phoromatic_schedules WHERE TicketID IS NOT NULL') and not tn.sql('SELECT 1 FROM phoromatic_benchmark_tickets WHERE Engine IS NOT NULL OR ScheduleID IS NOT NULL'))
    now = tables(skip_new=True)
    changed = [n for n in st['tables'] if now.get(n) != st['tables'][n] and n != 'phoromatic_server_audit']
    check('every old table has the same rows in its old columns (the audit gets the step\'s row)', not changed and set(now) == set(st['tables']), (changed, set(now) ^ set(st['tables'])))
    a = tn.sql("SELECT * FROM phoromatic_server_audit WHERE Action = 'migration' AND Detail LIKE '%\"to\":71%'")
    d = json.loads(a[0]['Detail']) if a else {}
    check('one migration audit row names the step and the backup', len(a) == 1 and d.get('from') == 70 and d.get('to') == 71 and str(d.get('backup')).startswith('phoromatic-pre-71-'), a)
    b = tn.srv_sh("cd %s/backups && stat -c '%%a %%n' phoromatic-pre-71-*.db" % tn.STORAGE).split('\n')
    check('  the backup is there, mode 0600', len([x for x in b if x.strip()]) == 1 and b[0].startswith('600 '), b)
    for what, path in (('schedules', '/?schedules'), ('tickets', '/?benchmark'), ('results', '/?results')):
        ok, missing = listed('tktadmin', path, *OLD_TITLES[{'schedules': 'sched'}.get(what, what)])
        check('the new server lists the old %s' % what, ok, missing)
    check('the other account\'s rows are not on this account\'s pages', not listed('tktadmin', '/?schedules', 'mig other account schedule')[0] and not listed('tktadmin', '/?results', 'mig other result')[0])
    # a native ticket is a ticket row with Engine 'native' and a hidden schedule (TicketID set): one ended (S1), one left active (S2) as the control; each has a trigger waiting
    now_t = int(time.time())
    for tid, sched, sid, state in ((10, 910, 'S1', 0), (11, 911, 'S2', 1)):
        tn.sql_exec("INSERT INTO phoromatic_schedules (AccountID, ScheduleID, Title, Description, State, ActiveOn, RunAt, RunTargetSystems, RunTargetGroups, RunPriority, LastModifiedBy, PublicKey, TicketID) VALUES ('%s', %d, 'mig native ticket %d', '', %d, '', '', '%s', '', 100, 'qc', NULL, %d)" % (A, sched, tid, state, sid, tid))
        tn.sql_exec("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, Description, AddedOn, AddedBy, Version, Kind) VALUES ('%s', %d, 0, 'benchy/stream', '{}', 'd', 'now', 'qc', NULL, 'test')" % (A, sched))
        tn.sql_exec("INSERT INTO phoromatic_benchmark_tickets (AccountID, TicketID, TicketIssueTime, Title, ResultIdentifier, SuiteToRun, Description, State, LastModifiedBy, RunTargetSystems, RunTargetGroups, Engine, ScheduleID) VALUES ('%s', %d, %d, 'mig native ticket %d', '', '', '', %d, 'qc', '%s', '', 'native', %d)" % (A, tid, now_t, tid, state, sid, sched))
        tn.sql_exec("INSERT INTO phoromatic_schedules_triggers (AccountID, ScheduleID, Trigger, TriggeredOn) VALUES ('%s', %d, 'qc - Benchmark ticket', '%s')" % (A, sched, time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime(now_t))))
    ok, _ = listed('tktadmin', '/?benchmark', 'mig native ticket 10', 'mig native ticket 11')
    check('the new server lists the native tickets', ok)
    check('their hidden schedules are not on the Schedules page', not listed('tktadmin', '/?schedules', 'mig native ticket 10')[0] and not listed('tktadmin', '/?schedules', 'mig native ticket 11')[0])
    before = tables()
    tn.sql_exec('PRAGMA user_version = 70')
    time.sleep(1.1)
    check('the step run again after a version put back: the current schema and every table as it was except the audit', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA
          and [n for n, h in tables().items() if before.get(n) != h and n != 'phoromatic_server_audit'] == [], version())
    tn.save_state({**st, 'snap': tables(), 'audit71': len(tn.sql("SELECT 1 FROM phoromatic_server_audit WHERE Action = 'migration' AND Detail LIKE '%\"to\":71%'"))})


def old_again():
    st = tn.state()
    check('the release before native tickets starts on the upgraded database and leaves the schema number alone', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA, version())
    check('it signs both users in with a password', all(tn.Browser().login(u) is not None for u in ('tktadmin', 'tktother')))
    for what, path in (('schedules', '/?schedules'), ('PTS tickets', '/?benchmark'), ('results', '/?results')):
        key = {'schedules': 'sched', 'PTS tickets': 'tickets'}.get(what, what)
        ok, missing = listed('tktadmin', path, *OLD_TITLES[key])
        check('it lists every old %s' % what, ok, missing)
    # the ended native ticket's system gets nothing; S1 also owns the old PTS and native schedules, which are not due (they run on day 1 at 03:00), so a job here would be the ticket's
    jobs_before = len(tn.sql("SELECT 1 FROM phoromatic_v2_jobs WHERE SystemID = 'S1'"))
    s1 = poll('S1')
    check('a poll of the ended ticket\'s system answers 200 and hands out no job', s1[0] == 200 and s1[1].get('job') is None, s1)
    check('  and no job row was made for it', len(tn.sql("SELECT 1 FROM phoromatic_v2_jobs WHERE SystemID = 'S1'")) == jobs_before == 0)
    s2 = poll('S2')
    check('control: the system of the ticket that was not ended is handed a job (so the poll above could have issued one)', s2[0] == 200 and s2[1].get('job') is not None, s2)
    stamped = STAMPED + ('phoromatic_schedules_triggers',)
    now = tables()
    drift = [n for n in st['snap'] if now.get(n) != st['snap'][n] and n not in stamped]
    check('every other table is as it was, apart from what a sign-in or a poll stamps', not drift, drift)
    tn.save_state({**st, 'snap2': tables()})


def new_again():
    st = tn.state()
    check('this checkout again: the current schema, no new migration', tn.Browser().get('/')[0] == 200 and version() == tn.FINAL_SCHEMA)
    check('  no migration row beyond the two the step made (the first, and the one after the version was put back)', len(tn.sql("SELECT 1 FROM phoromatic_server_audit WHERE Action = 'migration' AND Detail LIKE '%\"to\":71%'")) == st['audit71'] == 2, tn.sql("SELECT Action, Detail FROM phoromatic_server_audit WHERE Action = 'migration'"))
    t = {r['TicketID']: r for r in tn.sql("SELECT TicketID, State, Engine, ScheduleID FROM phoromatic_benchmark_tickets WHERE AccountID = '%s' ORDER BY TicketID" % A)}
    check('the native tickets and the PTS tickets are as they were (ended stays ended)', t[10]['State'] == 0 and t[10]['Engine'] == 'native' and t[11]['State'] == 1 and t[1]['Engine'] is None and t[2]['State'] == 0, t)
    s = tn.sql("SELECT ScheduleID, State, TicketID FROM phoromatic_schedules WHERE AccountID = '%s' AND ScheduleID IN (910, 911) ORDER BY ScheduleID" % A)
    check('the hidden schedules still back their tickets, the ended one off', [(r['ScheduleID'], r['State'], r['TicketID']) for r in s] == [(910, 0, 10), (911, 1, 11)], s)
    ok, missing = listed('tktadmin', '/?benchmark', 'mig pts ticket active', 'mig pts ticket ended', 'mig native ticket 10', 'mig native ticket 11')
    check('this checkout lists every ticket again', ok, missing)


if __name__ == '__main__':
    {'old-first': old_first, 'new-first': new_first, 'old-again': old_again, 'new-again': new_again}[sys.argv[1]]()
    print('FAILURES %d' % fails)
