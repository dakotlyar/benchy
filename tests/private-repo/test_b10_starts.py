"""B10 Phase 4, checkpoint 4.2 (server): schedules that start a Baseline mode restart loop.

  * S-A the start job: `loop_start` with `tests: []`, only for a PC whose last hello says it can take it; otherwise held with one sentence each
  * S-B the one-hour window: 59 minutes after the trigger it is issued, 61 minutes after it never is, and its row says why
  * S-C how a start ends: loop_started (the loop's key), refused (a reason code), an old agent's failure; each uses the trigger up
  * S-D the loop's schedule comes from the start job's row, never from the report
  * S-E Cancel loop: POST, same origin, CSRF token, an administrator read from the database, audited, one way
  * S-F a schedule with a restart suite is an administrator schedule: level 1, audited
  * S-G the waiting and ran-out-of-time words; S-H three runs by default

Run through tests/private-repo/run.sh b10 (also part of http/all).
"""
import json
import re
import time
import unittest
import uuid

from test_b10_loops import Base, get_loop, loop_id, loops_in, php, report, sql
from bench_helpers import bench_of, open_session, promote
from test_private_repo_http import AID
from test_private_repo_tokens import sql_exec
from test_private_repo_web import PASS, USER, Browser, make_user
from v2_helpers import allow_http, call, check, drop_native_schedule, get_job, hello_body, native_schedule, server_log_problems

CAN = ('baseline_loop_v1', 'server_loop_start_v1', 'elevation_desktop')
DESKTOP = 'needs the Benchy app\'s agent (desktop mode)'
NEWER = 'needs a newer Benchy app and engine'
SWITCH = 'switch on \'Benchy may restart this PC\' at the PC'


def setUpModule():
    allow_http(True)


def tearDownModule():
    allow_http(False)
    problems = server_log_problems()
    assert not problems, 'PHP complained while serving: %s' % problems


def hexed(seed):
    """A test's short name for a PC, as the hex a machine id is made from"""
    return seed.encode().hex()


def stamp(ago):
    """The server's own clock, `ago` seconds back, as it stores times"""
    return php('echo json_encode(date("Y-m-d H:i:s", time() - %d));' % ago)


def jobs_of(sid):
    return sql("SELECT * FROM phoromatic_v2_jobs WHERE SystemID='%s' ORDER BY JobID" % sid)


def page_rows(sched):
    return php('$s = phoromatic_native_admin::rows_of("SELECT * FROM phoromatic_schedules WHERE AccountID = :a AND ScheduleID = :s", array(":a" => %s, ":s" => %d)); echo json_encode(phoromatic_loop_starts::page_rows(%s, $s[0]));' % (json.dumps(AID), sched, json.dumps(AID)))


class Starts(Base):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.admin = Browser().login(USER, PASS)
        cls.users = {}
        for level in (2, 3):
            name = 'b10st%d%s' % (level, uuid.uuid4().hex[:6])
            make_user(cls.admin, name, level)
            cls.users[level] = Browser().login(name, 'qcpass123')

    def suite(self, restart=True, ref='benchy/stream'):
        """A suite of one built-in test, with Baseline mode on"""
        sid = 5000 + int(uuid.uuid4().int % 100000)
        loop = json.dumps({'v': 1, 'iterations': 3, 'restart': restart, 'settle_min': 10, 'cooldown_min': 1})
        self.assertEqual(sql_exec("INSERT INTO phoromatic_native_suites (AccountID, SuiteID, Title, Description, Revision, CreatedOn, CreatedBy, LoopJSON) VALUES ('%s', %d, 'Loop suite %d', '', 2, 'now', 'qc', '%s')" % (AID, sid, sid, loop)), 'ok')
        self.assertEqual(sql_exec("INSERT INTO phoromatic_native_suite_members (AccountID, SuiteID, Position, Ref, Version, OptionsJSON) VALUES ('%s', %d, 0, '%s', NULL, '{}')" % (AID, sid, ref)), 'ok')
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_native_suites WHERE SuiteID=%d" % sid)
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_native_suite_members WHERE SuiteID=%d" % sid)
        return sid

    def add_row(self, sched, suite, position=0):
        self.assertEqual(sql_exec("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, AddedOn, AddedBy, Kind) VALUES ('%s', %d, %d, 'native:%d', '{}', 'now', 'qc', 'suite')" % (AID, sched, position, suite)), 'ok')

    def schedule(self, system, suite=None, loose=()):
        """A schedule aimed at the system, with no daily time (ActiveOn empty): it runs when triggered"""
        sched = native_schedule(system, tests=loose)
        self.addCleanup(drop_native_schedule, sched)
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_schedules_triggers WHERE ScheduleID=%d" % sched)
        sql_exec("UPDATE phoromatic_schedules SET ActiveOn='', LastModifiedOn=NULL WHERE ScheduleID=%d" % sched)
        if suite is not None:
            self.add_row(sched, suite, len(loose))
        return sched

    def trigger(self, sched, ago=0, name=None):
        name = name or 'qc press %s' % uuid.uuid4().hex[:8]
        self.assertEqual(sql_exec("INSERT INTO phoromatic_schedules_triggers (AccountID, ScheduleID, Trigger, TriggeredOn) VALUES ('%s', %d, '%s', '%s')" % (AID, sched, name, stamp(ago))), 'ok')
        return name

    def hello(self, token, seed, caps=CAN, may=True, os_name=None):
        body = hello_body(hexed(seed))
        body['engine']['capabilities'] = list(caps)
        if os_name:
            body['system_info']['os']['name'] = os_name
        if may is not None:
            body['may_restart'] = may
        status, reply, _ = call('/api/v2/agent/hello', body, token=token)
        self.assertEqual(status, 200, reply)

    def pc(self, seed, **kw):
        """A fresh PC of the account (token, system id) that has said hello"""
        from test_lu1_local_results import enroll_in
        token, sid = enroll_in(AID, hexed(seed), 'b10-start-' + seed)
        for t in ('phoromatic_v2_jobs', 'phoromatic_loops', 'phoromatic_loop_iterations'):
            self.addCleanup(sql_exec, "DELETE FROM %s WHERE SystemID='%s'" % (t, sid))
        self.hello(token, seed, **kw)
        return token, sid

    def poll(self, token, seed):
        job, body = get_job(token, seed=hexed(seed))
        return job, body['hold']

    def started(self, seed):
        """A PC that has just been given a start: (token, system id, schedule, job)"""
        token, sid = self.pc(seed)
        sched = self.schedule(sid, self.suite())
        self.trigger(sched)
        job, hold = self.poll(token, seed)
        self.assertIsNotNone(job, hold)
        return token, sid, sched, job

    def end(self, token, job, status, reason=None, **extra):
        return call('/api/v2/jobs/%d/end' % job['id'], dict({'status': status, 'reason': reason, 'run': None}, **extra), token=token)


class TestStartJob(Starts):
    def test_the_job_has_the_shape_and_names_no_test(self):
        token, sid = self.pc('f1')
        suite = self.suite()
        sched = self.schedule(sid, suite)
        trig = self.trigger(sched)
        job, hold = self.poll(token, 'f1')
        self.assertIsNotNone(job, hold)
        self.assertEqual((job['kind'], job['tests'], job['loop_start'], job['schedule'], job['environment']), ('loop_start', [], {'suite_id': suite, 'revision': 2}, {'id': sched, 'trigger': trig}, {}))
        self.assertEqual(check('job', job), [])
        self.assertEqual([(j['Kind'], j['State'], j['ScheduleID']) for j in jobs_of(sid)], [('loop_start', 'issued', sched)])
        again, _ = get_job(token, current={'id': job['id'], 'run': None}, seed=hexed('f1'))
        self.assertEqual((again['id'], again['kind'], again['loop_start']), (job['id'], 'loop_start', job['loop_start']), 'a job the agent holds is sent again as it was')

    def test_a_pc_that_cannot_take_it_is_held_with_one_sentence(self):
        cases = (('f2', ('baseline_loop_v1', 'elevation_unattended'), True, DESKTOP), ('f3', ('baseline_loop_v1',), True, DESKTOP), ('f4', ('elevation_desktop',), True, NEWER),
                 ('f5', ('baseline_loop_v1', 'elevation_desktop'), True, NEWER), ('f6', CAN, False, SWITCH), ('f7', CAN, None, SWITCH))
        for seed, caps, may, why in cases:
            token, sid = self.pc(seed, caps=caps, may=may)
            sched = self.schedule(sid, self.suite())
            self.trigger(sched)
            title = sql("SELECT Title FROM phoromatic_schedules WHERE ScheduleID=%d" % sched)[0]['Title']
            job, hold = self.poll(token, seed)
            self.assertEqual((job, hold), (None, 'Schedule "%s": %s.' % (title, why)), seed)
            self.assertEqual([(j['State'], j['EndReason']) for j in jobs_of(sid)], [('waiting', why)], seed)
        # the same PC once it can: the start goes out and the waiting row is gone
        self.hello(token, 'f7')
        job, hold = self.poll(token, 'f7')
        self.assertIsNotNone(job, hold)
        self.assertEqual([j['State'] for j in jobs_of(sid)], ['issued'])

    def test_the_hello_reports_the_switch_and_nothing_else_sets_it(self):
        token, sid = self.pc('f8', may=True)
        props = lambda: json.loads(sql("SELECT SystemProperties FROM phoromatic_systems WHERE SystemID='%s'" % sid)[0]['SystemProperties'])['benchy_agent']['may_restart']
        self.assertIs(props(), True)
        self.hello(token, 'f8', may=None)
        self.assertIs(props(), False)

    def test_a_suite_without_restarts_still_runs_its_tests_once(self):
        token, sid = self.pc('f9', caps=(), may=None)
        self.trigger(self.schedule(sid, self.suite(restart=False)))
        job, hold = self.poll(token, 'f9')
        self.assertIsNotNone(job, hold)
        self.assertEqual((job['kind'], [t['ref'] for t in job['tests']], 'loop_start' in job), ('schedule', ['benchy/stream'], False))

    def test_a_restart_suite_beside_other_tests_is_held_not_dropped(self):
        token, sid = self.pc('g1')
        self.trigger(self.schedule(sid, self.suite(), loose=(('benchy/lz4', {}),)))
        job, hold = self.poll(token, 'g1')
        self.assertIsNone(job)
        self.assertIn('give the suite that restarts the PC a schedule of its own', hold)


class TestBench(Starts):
    def test_a_system_with_an_open_bench_session_is_held(self):
        token, sid = self.pc('g2')
        promote(self.admin, sid, source='new', cls='other')
        bench = bench_of(sid)
        self.addCleanup(sql_exec, "UPDATE phoromatic_systems SET BenchID=NULL WHERE SystemID='%s'" % sid)
        self.assertIsNotNone(open_session(bench))
        sched = self.schedule(sid, self.suite())
        self.trigger(sched)
        job, hold = self.poll(token, 'g2')
        self.assertIsNone(job)
        self.assertIn(': not on a test bench.', hold)
        self.assertEqual([(j['State'], j['EndReason']) for j in jobs_of(sid)], [('waiting', 'not on a test bench')])


class TestAttach(Starts):
    def rows(self, sched):
        return [r['Ref'] for r in sql("SELECT Ref FROM phoromatic_schedules_native_tests WHERE ScheduleID=%d ORDER BY Position" % sched)]

    def post(self, sched, **fields):
        return self.admin.post('/?schedules/%d' % sched, dict(fields, token_submit=self.admin.token('/?schedules/%d' % sched)))[2]

    def test_a_restart_suite_and_anything_else_are_not_put_on_one_schedule(self):
        token, sid = self.pc('g3')
        restart, plain = self.suite(), self.suite(restart=False)
        refusal = 'needs a schedule of its own'
        loose = self.schedule(sid, loose=(('benchy/lz4', {}),))
        self.assertIn(refusal, self.post(loose, native_suite_add=str(restart)))
        self.assertEqual(self.rows(loose), ['benchy/lz4'])
        alone = self.schedule(sid, restart)
        self.assertIn(refusal, self.post(alone, native_suite_add=str(plain)))
        self.assertIn(refusal, self.post(alone, native_test_add='benchy/c-ray'))
        self.assertEqual(self.rows(alone), ['native:%d' % restart])


class TestTheHour(Starts):
    def test_issued_at_59_minutes_and_never_at_61(self):
        token, sid = self.pc('h1')
        sched = self.schedule(sid, self.suite())
        self.trigger(sched, ago=59 * 60)
        job, hold = self.poll(token, 'h1')
        self.assertIsNotNone(job, hold)
        token, sid = self.pc('h2')
        sched = self.schedule(sid, self.suite())
        self.trigger(sched, ago=61 * 60)
        job, hold = self.poll(token, 'h2')
        self.assertEqual((job, [(j['State'], j['EndStatus']) for j in jobs_of(sid)]), (None, [('ended', 'not_started')]))
        self.poll(token, 'h2')
        self.assertEqual(len(jobs_of(sid)), 1, 'one row, however often the PC asks')
        self.assertRegex(page_rows(sched)[0]['text'], r'^Not started: nobody was signed in at the PC within an hour of ')
        status, _, _ = self.end(token, {'id': jobs_of(sid)[0]['JobID']}, 'loop_started', loop=loop_id())
        self.assertEqual(status, 404, 'a start that was never issued is no job of the agent\'s')

    def test_a_held_start_keeps_why_after_the_hour(self):
        token, sid = self.pc('h3', may=False)
        sched = self.schedule(sid, self.suite())
        trig = self.trigger(sched, ago=60)
        self.assertIsNone(self.poll(token, 'h3')[0])
        self.assertEqual(page_rows(sched)[0]['text'], 'Waiting: ' + SWITCH)
        sql_exec("UPDATE phoromatic_schedules_triggers SET TriggeredOn='%s' WHERE Trigger='%s'" % (stamp(61 * 60), trig))
        self.hello(token, 'h3')   # switched on too late
        self.assertIsNone(self.poll(token, 'h3')[0])
        self.assertEqual([(j['State'], j['EndStatus']) for j in jobs_of(sid)], [('ended', 'not_started')])
        self.assertEqual(page_rows(sched)[0]['text'], 'Not started: ' + SWITCH)

    def test_a_pc_that_never_asked_is_shown_without_writing_a_row(self):
        token, sid = self.pc('h4')
        sched = self.schedule(sid, self.suite())
        self.trigger(sched, ago=62 * 60)
        rows = page_rows(sched)
        self.assertEqual([(r['system_id'], r['text'][:25]) for r in rows], [(sid, 'Not started: nobody was s')])
        self.assertEqual(jobs_of(sid), [])
        page = self.admin.get('/?schedules/%d' % sched)[2]
        self.assertIn('Loop starts', page)
        self.assertIn('nobody was signed in at the PC within an hour of', page)

    def test_the_daily_time_has_the_same_hour_and_run_now_still_starts_it(self):
        if int(stamp(0)[11:13]) < 2:
            self.skipTest('the server\'s day is too young for a daily time two hours back')
        token, sid = self.pc('h5')
        sched = self.schedule(sid, self.suite())
        sql_exec("UPDATE phoromatic_schedules SET ActiveOn='0,1,2,3,4,5,6', RunAt='00.00' WHERE ScheduleID=%d" % sched)
        self.assertIsNone(self.poll(token, 'h5')[0])
        self.assertEqual([(j['EndStatus'], j['Trigger']) for j in jobs_of(sid)], [('not_started', stamp(0)[:10])])
        self.trigger(sched)
        job, hold = self.poll(token, 'h5')
        self.assertIsNotNone(job, hold)

    def test_a_schedule_changed_after_the_hour_missed_nothing(self):
        if int(stamp(0)[11:13]) < 2:
            self.skipTest('the server\'s day is too young for a daily time two hours back')
        token, sid = self.pc('h6')
        sched = self.schedule(sid, self.suite())
        sql_exec("UPDATE phoromatic_schedules SET ActiveOn='0,1,2,3,4,5,6', RunAt='00.00', LastModifiedOn='%s' WHERE ScheduleID=%d" % (stamp(0), sched))
        self.assertIsNone(self.poll(token, 'h6')[0])
        self.assertEqual((jobs_of(sid), page_rows(sched)), ([], []))


class TestHowAStartEnds(Starts):
    def test_loop_started_names_the_loop_and_uses_the_trigger_up(self):
        token, sid, sched, job = self.started('i1')
        key = loop_id()
        for body in (dict(loop='short'), {}):
            self.assertEqual(self.end(token, job, 'loop_started', **body)[0], 400, body)
        self.assertEqual(self.end(token, job, 'loop_started', loop=key)[0], 200)
        row = jobs_of(sid)[0]
        self.assertEqual((row['EndStatus'], row['LoopKey']), ('loop_started', key))
        self.assertIsNone(self.poll(token, 'i1')[0])
        self.assertEqual(page_rows(sched)[0]['text'], 'Loop started')
        self.assertEqual(report(token, key, kind='restart', start_job=job['id'])[0], 200)
        no = loops_in(AID, sid)[0]['LoopNo']
        self.assertEqual([(r['text'], r['loop']) for r in page_rows(sched)], [('Loop started', no)])
        self.assertIn('href="?loops/%d"' % no, self.admin.get('/?schedules/%d' % sched)[2])

    def test_refused_carries_a_code_and_the_server_writes_the_sentence(self):
        for seed, code, text in (('i2', 'too_soon', 'A loop started from the server already ran on this PC in the last 20 hours.'),
                                 ('i3', 'check_blocked', 'Benchy\'s check of the PC found a problem. Open Benchy at the PC to see it.'),
                                 ('i4', 'made up words', 'Something else happened; the PC gave no reason this server knows.')):
            token, sid, sched, job = self.started(seed)
            self.assertEqual(self.end(token, job, 'refused', code)[0], 200)
            self.assertEqual(page_rows(sched)[0]['text'], 'Not started: ' + text)
            self.assertIsNone(self.poll(token, seed)[0], 'refused once is answered')

    def test_an_agent_that_does_not_know_the_job_fails_it_once(self):
        token, sid, sched, job = self.started('i5')
        # the words shipped agents (0.19.1, 0.19.2) send: their own prefix, then what their job check said
        self.assertEqual(self.end(token, job, 'failed', 'could not start the benchmark: the job names no test')[0], 200)
        self.assertEqual(page_rows(sched)[0]['text'], 'Not started: this PC needs a newer Benchy')
        self.assertIsNone(self.poll(token, 'i5')[0], 'it is not offered the same start again')

    def test_only_a_loop_start_ends_that_way(self):
        token, sid = self.pc('i6')
        self.trigger(self.schedule(sid, loose=(('benchy/stream', {}),)))
        job, hold = self.poll(token, 'i6')
        self.assertIsNotNone(job, hold)
        self.assertEqual(self.end(token, job, 'refused', 'busy')[0], 400)
        self.assertEqual(self.end(token, job, 'loop_started', loop=loop_id())[0], 400)
        self.assertEqual(jobs_of(sid)[0]['State'], 'issued')


class TestTheLink(Starts):
    def test_the_schedule_comes_from_the_start_job_of_this_system_only(self):
        token, sid, sched, job = self.started('j1')
        other_token, other_sid, other_sched, other_job = self.started('j2')
        of = lambda s, k: [l['ScheduleID'] for l in loops_in(AID, s) if l['LoopKey'] == k][0]
        k = loop_id()
        self.assertEqual(report(token, k, kind='restart', start_job=other_job['id'])[0], 200)
        self.assertIsNone(of(sid, k), 'another system\'s job')
        self.assertEqual(report(token, k, kind='restart', start_job=job['id'])[0], 200)
        self.assertEqual(of(sid, k), sched)
        k2 = loop_id()
        self.assertEqual(report(token, k2, kind='restart', start_job=job['id'])[0], 200)
        self.assertIsNone(of(sid, k2), 'one start, one loop')

    def test_an_ordinary_job_or_a_refused_start_links_nothing(self):
        token, sid, sched, job = self.started('j3')
        self.assertEqual(self.end(token, job, 'refused', 'busy')[0], 200)
        k = loop_id()
        self.assertEqual(report(token, k, kind='restart', start_job=job['id'])[0], 200)
        self.assertIsNone(loops_in(AID, sid)[0]['ScheduleID'])
        token, sid = self.pc('j4')
        self.trigger(self.schedule(sid, loose=(('benchy/stream', {}),)))
        job, _ = self.poll(token, 'j4')
        self.assertEqual(report(token, loop_id(), kind='restart', start_job=job['id'])[0], 200)
        self.assertIsNone(loops_in(AID, sid)[0]['ScheduleID'])


class TestCancel(Starts):
    def open_loop(self, seed, **kw):
        token, sid = self.pc(seed)
        key = loop_id()
        self.assertEqual(report(token, key, kind='restart', **kw)[0], 200)
        no = loops_in(AID, sid)[0]['LoopNo']
        self.before = {}
        self.before = {no: len(self.audited(no))}
        return token, sid, key, no

    def press(self, browser, no, token='auto', headers=None):
        fields = {'loop_cancel': '1'}
        if token == 'auto':
            fields['token_submit'] = browser.token('/?results') if 'name="token_submit"' in browser.get('/?results')[2] else browser.token('/?loops/%d' % no)
        elif token is not None:
            fields['token_submit'] = token
        return browser.post('/?loops/%d' % no, fields, headers=headers or {})[2]

    def row(self, sid):
        r = loops_in(AID, sid)[0]
        return r['CancelOn'], r['CancelBy']

    def audited(self, no):
        return sql("SELECT * FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='loop_cancelled' AND SubjectID='%d'" % (AID, no))[self.before.get(no, 0):]

    def test_get_does_nothing(self):
        token, sid, key, no = self.open_loop('k1')
        self.assertIn('value="Cancel loop"', self.admin.get('/?loops/%d' % no)[2])
        self.admin.get('/?loops/%d&loop_cancel=1' % no)
        self.assertEqual((self.row(sid), self.audited(no)), ((None, None), []))

    def test_a_bad_token_or_another_origin_does_nothing(self):
        token, sid, key, no = self.open_loop('k2')
        for kw in ({'token': None}, {'token': '0' * 40}, {'headers': {'Origin': 'http://evil.example'}}):
            self.assertIn('could not be verified', self.press(self.admin, no, **kw), kw)
            self.assertEqual((self.row(sid), self.audited(no)), ((None, None), []), kw)

    def test_a_user_below_administrator_does_nothing(self):
        token, sid, key, no = self.open_loop('k3')
        self.assertNotIn('value="Cancel loop"', self.users[3].get('/?loops/%d' % no)[2])
        self.assertIn('Only an account administrator can cancel a loop.', self.press(self.users[3], no))
        self.assertEqual((self.row(sid), self.audited(no)), ((None, None), []))

    def test_a_good_press_is_audited_one_way_and_the_pc_hears_it(self):
        token, sid, key, no = self.open_loop('k4')
        self.trigger(self.schedule(sid, loose=(('benchy/stream', {}),)))
        self.assertIsNone(self.poll(token, 'k4')[0], 'an open loop holds jobs')
        self.assertIn('The loop is canceled.', self.press(self.admin, no))
        on, by = self.row(sid)
        self.assertTrue(on)
        self.assertEqual((by, len(self.audited(no))), (USER, 1))
        self.assertIsNotNone(self.poll(token, 'k4')[0], 'a canceled loop holds nothing, at once')
        status, body, _ = report(token, key, kind='restart', phase='running')
        self.assertEqual((status, body['cancel']), (200, True))
        self.press(self.admin, no)
        self.assertEqual((self.row(sid), len(self.audited(no))), ((on, by), 1), 'a second press changes nothing')
        self.assertNotIn('value="Cancel loop"', self.admin.get('/?loops/%d' % no)[2])
        self.assertEqual(report(token, key, kind='restart', phase='ended', reason='cancelled_server')[0], 200)
        view = get_loop(AID, no)
        self.assertEqual(view['reason_text'], 'Canceled from the server.')

    def test_an_engine_that_cannot_hear_a_cancel_is_not_offered_one(self):
        for seed, engine, hears in (('k6', '0.19.3', False), ('k7', '0.20.0', True)):
            token, sid, key, no = self.open_loop(seed, engine=engine)
            page = self.admin.get('/?loops/%d' % no)[2]
            self.assertEqual(('value="Cancel loop"' in page, 'Cancel this loop at the PC' in page), (hears, not hears), engine)
            body = self.press(self.admin, no)
            self.assertIn('The loop is canceled.' if hears else 'Cancel this loop at the PC', body)
            self.assertEqual((self.row(sid)[0] is not None, len(self.audited(no))), (hears, int(hears)), engine)

    def test_a_level_2_administrator_may_and_another_accounts_loop_is_not_reached(self):
        token, sid, key, no = self.open_loop('k5')
        self.assertIn('The loop is canceled.', self.press(self.users[2], no))
        theirs = loop_id()
        self.assertEqual(report(self.b1, theirs, kind='restart')[0], 200)
        n = [l for l in loops_in(self.other) if l['LoopKey'] == theirs][0]['LoopNo']
        self.press(self.admin, n)   # loop numbers are an account's own: this reaches only a loop of this account with that number
        self.assertIsNone([l for l in loops_in(self.other) if l['LoopKey'] == theirs][0]['CancelOn'])


class TestAdministratorSchedules(Starts):
    def audits(self, sched):
        return [json.loads(r['Detail'])['field'] for r in sql("SELECT Detail FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='admin_schedule_changed' AND SubjectID='%d' ORDER BY rowid" % (AID, sched))]

    def tok(self, browser, sched):
        return browser.token('/?schedules/%d' % sched)

    def press(self, browser, sched, token_from, **fields):
        return browser.post('/?schedules/%d' % sched, dict(fields, token_submit=self.tok(browser, token_from)))[2]

    def save(self, browser, sched, system, hour, token_from=None):
        row = sql("SELECT * FROM phoromatic_schedules WHERE ScheduleID=%d" % sched)[0]
        return browser.post('/?sched/%d' % sched, {'token_submit': self.tok(browser, token_from or sched), 'schedule_title': row['Title'], 'schedule_description': 'qc native', 'run_on_systems[]': system, 'schedule_hour': hour, 'schedule_minute': '00', 'days_active[]': '0', 'run_priority': '100'})[2]

    def test_level_2_cannot_attach_move_or_run_it_and_level_1_can_with_an_audit_row_each(self):
        token, sid = self.pc('l1')
        suite = self.suite()
        sched = self.schedule(sid, loose=())
        plain = self.schedule(sid, loose=(('benchy/stream', {}),))
        # attach
        self.press(self.users[2], sched, plain, native_suite_add=str(suite))
        self.assertEqual(sql("SELECT COUNT(*) AS n FROM phoromatic_schedules_native_tests WHERE ScheduleID=%d" % sched)[0]['n'], 0)
        self.assertEqual(self.audits(sched), [])
        self.press(self.admin, sched, plain, native_suite_add=str(suite))
        self.assertEqual(sql("SELECT Ref FROM phoromatic_schedules_native_tests WHERE ScheduleID=%d" % sched), [{'Ref': 'native:%d' % suite}])
        self.assertEqual(self.audits(sched), ['tests'])
        # run now
        triggers = lambda: sql("SELECT COUNT(*) AS n FROM phoromatic_schedules_triggers WHERE ScheduleID=%d" % sched)[0]['n']
        self.press(self.users[2], sched, plain, do_manual_test_run='1')
        self.assertEqual(triggers(), 0)
        self.press(self.admin, sched, sched, do_manual_test_run='1')
        self.assertEqual((triggers(), self.audits(sched)), (1, ['tests', 'run_now']))
        # the time
        before = sql("SELECT RunAt FROM phoromatic_schedules WHERE ScheduleID=%d" % sched)[0]['RunAt']
        self.assertIn('Nothing Was Saved', self.save(self.users[2], sched, sid, '13', token_from=plain))
        self.assertEqual(sql("SELECT RunAt FROM phoromatic_schedules WHERE ScheduleID=%d" % sched)[0]['RunAt'], before)
        self.save(self.admin, sched, sid, '13')
        self.assertEqual(sql("SELECT RunAt FROM phoromatic_schedules WHERE ScheduleID=%d" % sched)[0]['RunAt'], '13.00')
        self.assertIn('time', self.audits(sched))

    def test_turning_restarts_on_or_off_for_a_scheduled_suite_is_audited(self):
        token, sid = self.pc('l3')
        self.hello(token, 'l3', os_name='Windows 11 Pro')   # restarts need Windows, and the PC reports the test the suite holds
        suite = self.suite(restart=False, ref='benchy/c-ray')
        sched = self.schedule(sid, suite)
        def save(restart):
            data = {'native_suite_save': '1', 'ns_title': 'Loop suite %d' % suite, 'ns_description': '', 'ns_id': str(suite), 'm[0][ref]': 'benchy/c-ray', 'm[0][version]': '',
                    'loop_on': '1', 'loop_iterations': '3', 'token_submit': self.admin.token('/?build_suite')}
            if restart:
                data['loop_restart'] = '1'
            return self.admin.post('/?build_suite', data)[2]
        for restart, n in ((True, 1), (False, 2)):
            page = save(restart)
            self.assertIs(json.loads(sql("SELECT LoopJSON FROM phoromatic_native_suites WHERE SuiteID=%d" % suite)[0]['LoopJSON'])['restart'], restart, re.findall(r'"error":"[^"]*"', page))
            self.assertEqual(self.audits(sched), ['tests'] * n)

    def test_the_trigger_address_and_a_group_change_see_it_too(self):
        token, sid = self.pc('l2')
        suite = self.suite()
        sched = self.schedule(sid, suite)
        got = php('echo json_encode(array(phoromatic_catalog_sched::trigger_gate(%s, %d, "nobody")["allowed"], phoromatic_catalog_sched::admin_tests(%s, %d)));' % (json.dumps(AID), sched, json.dumps(AID), sched))
        self.assertEqual(got, [False, ['native:%d' % suite]])


class TestWordsAndDefaults(Starts):
    def test_waiting_for_sign_in_and_ran_out_of_time(self):
        token, sid = self.pc('m1')
        key = loop_id()
        self.assertEqual(report(token, key, kind='restart', phase='restarting')[0], 200)
        no = loops_in(AID, sid)[0]['LoopNo']
        self.assertIsNone(get_loop(AID, no)['wait_text'])
        sql_exec("UPDATE phoromatic_loops SET LastHeardOn=%d WHERE SystemID='%s'" % (time.time() - 700, sid))
        view = get_loop(AID, no)
        self.assertRegex(view['wait_text'], r'^Waiting for someone to sign in at .+ since .+\. Ends by itself at .+\.$')
        for page in ('/?loops/%d' % no, '/?loops'):
            self.assertIn('Waiting for someone to sign in at', self.admin.get(page)[2], page)
        sql_exec("UPDATE phoromatic_loops SET DeadlineOn=%d WHERE SystemID='%s'" % (time.time() - 5, sid))
        self.assertRegex(get_loop(AID, no)['wait_text'], r'^Ran out of time: nobody signed in before .+\.$')
        self.assertIn('Ran out of time', self.admin.get('/?loops/%d' % no)[2])
        row = loops_in(AID, sid)[0]
        self.assertEqual((row['State'], row['Reason']), ('restarting', None), 'worked out, never written')

    def test_a_scheduled_loop_says_which_schedule_and_its_limit(self):
        token, sid, sched, job = self.started('m2')
        key = loop_id()
        report(token, key, kind='restart', start_job=job['id'])
        page = self.admin.get('/?loops/%d' % loops_in(AID, sid)[0]['LoopNo'])[2]
        self.assertIn('Started from schedule ', page)
        self.assertIn('Never runs past ', page)

    def test_three_runs_by_default_with_or_without_restarts(self):
        self.assertEqual(php('echo json_encode(array(phoromatic_loops::settings_check(array("restart" => true))[1]["iterations"], phoromatic_loops::settings_check(array())[1]["iterations"]));'), [3, 3])


if __name__ == '__main__':
    unittest.main()
