"""B10, checkpoint 1.4 (Baseline mode, server): a result's `loop` object filed in the same transaction as the result, the phase report POST /api/v2/loops/<id>, and the tenancy of both.

  * offline results land once, in one group: results posted out of order, then every one posted again, make one loop with one iteration each and no second result
  * the job route files a loop too (and a repeat of it changes nothing); a `loop` object this server can't use leaves the result stored and ungrouped
  * the label is cleaned (no control, format or private-use characters, a limit), is user text, and is in no result row
  * the phase report: the checks in order (token, approval, shape), the loop made by the first word, reason codes from a fixed list (an unknown one is `other`), an ended loop stays ended,
    the deadline kept within 25 hours of the start, a loop that was started as something else refused
  * "All results are in" only when the loop has ended and every finished iteration has its result; "No word since" after 30 minutes; a deleted result marks its iteration
  * tenancy: the same loop id from another account, or another system of the same account, is another loop; one account never reads another's
  * the job hold: no job while a loop is open on the system or on a system of the same PC (the same machine id on a live token), released when it ends or passes its deadline,
    only a system's newest loop holds, another account's loop never does
  * the upload-only token (Scope 'upload') posts results and reports loops and is refused (403 wrong_token_scope) on every other route

Run through tests/private-repo/run.sh b10 (also part of http/all).
"""
import base64
import json
import time
import unittest

from test_lu1_local_results import doc, enroll_in, row_in, up
from test_native_jobs import Agent
from test_private_repo_http import AID, srv_sh, sql
from test_private_repo_tokens import sql_exec
from v2_helpers import allow_http, call, drop_native_schedule, fixture_result, get_job, hello_body, make_other_account, native_schedule, new_run_id, poll_body, remove_account, server_log_problems, upload_result

BOOT = ('define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);define("PHOROMATIC_SERVER",true);$_SERVER["argv"]=array("x");include("/bench/pts-core/pts-core.php");pts_core::init();'
        'phoromatic_server::prepare_database();')
PATH = '/api/v2/loops/'
SUITE = {'id': 7, 'revision': 3, 'tests_sha256': 'a' * 64}


def setUpModule():
    allow_http(True)


def tearDownModule():
    allow_http(False)
    problems = server_log_problems()
    assert not problems, 'PHP complained while serving the v2 API: %s' % problems


def php(code):
    """Runs PHP on the server with the loop code loaded; its JSON output"""
    out = srv_sh("php -r 'eval(base64_decode(\"%s\"));'" % base64.b64encode((BOOT + code).encode()).decode())
    lines = [l for l in out.strip().splitlines() if l.strip()]
    return json.loads(lines[-1]) if lines else None


def iso(t):
    return time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime(t))


def loop_id():
    return time.strftime('%Y%m%dT%H%M%SZ', time.gmtime()) + '-' + new_run_id()[-6:]


def loop_obj(key, iteration, planned=3, kind='session', side='with', label='Acme Agent 4.2', suite=None, left_out=None, boot='b' * 32):
    now = time.time()
    o = {'v': 1, 'id': key, 'kind': kind, 'iteration': iteration, 'planned': planned, 'suite': dict(suite or SUITE), 'boot': {'id': boot, 'at': iso(now - 3600), 'fresh': True},
         'env': {'os_build': '26200.1234', 'power_source': 'ac', 'power_mode': 'balanced', 'office': None, 'edge': '143.0.1', 'locked': False}}
    if side:
        o['side'] = side
    if label is not None:
        o['label'] = label
    if left_out:
        o['left_out'] = left_out
    return o


def loop_doc(seed, key, iteration, run=None, **kw):
    lo = loop_obj(key, iteration, **kw)
    return doc(seed, run=run, mutate=lambda d: d['runs'][0].update({'loop': lo}))


def report(token, key, **kw):
    body = {'v': 1, 'kind': 'session', 'planned': 3, 'phase': 'running', 'suite': dict(SUITE)}
    body.update(kw)
    return call(PATH + key, body, token=token)


def loops_in(account, system=None):
    return sql("SELECT * FROM phoromatic_loops WHERE AccountID='%s'%s ORDER BY LoopNo" % (account, " AND SystemID='%s'" % system if system else ''))


def its_of(account, system, key):
    return sql("SELECT * FROM phoromatic_loop_iterations WHERE AccountID='%s' AND SystemID='%s' AND LoopKey='%s' ORDER BY Iteration" % (account, system, key))


def get_loop(account, no):
    return php('echo json_encode(phoromatic_loops::get(%s, %d));' % (json.dumps(account), no))


class Base(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.other = make_other_account()
        cls.a1, cls.a1_id = enroll_in(AID, 'a1', 'b10-a1')
        cls.a2, cls.a2_id = enroll_in(AID, 'a2', 'b10-a2')
        cls.b1, cls.b1_id = enroll_in(cls.other, 'b1', 'b10-b1')

    @classmethod
    def tearDownClass(cls):
        for sid in (cls.a1_id, cls.a2_id, cls.b1_id):
            sql_exec("DELETE FROM phoromatic_v2_local_results WHERE SystemID='%s'" % sid)
            sql_exec("DELETE FROM phoromatic_loop_iterations WHERE SystemID='%s'" % sid)
            sql_exec("DELETE FROM phoromatic_loops WHERE SystemID='%s'" % sid)
        sql_exec("DELETE FROM phoromatic_results WHERE AccountID='%s'" % cls.other)
        remove_account(cls.other)


class TestResultsLandOnceInOneGroup(Base):
    def test_offline_results_posted_out_of_order_and_twice_make_one_loop(self):
        key = loop_id()
        docs = {i: loop_doc('a1', key, i) for i in (2, 0, 1)}
        first = {}
        for i in (2, 0, 1):   # the order a PC that was offline sends them in
            status, body, _ = up(self.a1, docs[i])
            self.assertEqual((status, body['duplicate']), (201, False), body)
            first[i] = body['upload_id']
        for i in (1, 2, 0):
            status, body, _ = up(self.a1, docs[i])
            self.assertEqual((status, body['duplicate'], body['upload_id']), (200, True, first[i]), body)
        loops = loops_in(AID, self.a1_id)
        self.assertEqual([l['LoopKey'] for l in loops if l['LoopKey'] == key], [key])
        loop = [l for l in loops if l['LoopKey'] == key][0]
        its = its_of(AID, self.a1_id, key)
        self.assertEqual([(r['Iteration'], r['Status'], r['UploadID']) for r in its], [(0, 'practice', first[0]), (1, 'counted', first[1]), (2, 'counted', first[2])])
        self.assertEqual((loop['Kind'], loop['Planned'], loop['Side'], loop['Label'], loop['SuiteID'], loop['TestsHash']), ('session', 3, 'with', 'Acme Agent 4.2', 7, 'a' * 64))
        self.assertTrue(all(r['Fresh'] == 1 and r['BootID'] == 'b' * 32 and r['BootOn'] for r in its))
        self.assertEqual(json.loads(its[0]['EnvJSON'])['edge'], '143.0.1')
        n = sql("SELECT COUNT(*) AS n FROM phoromatic_results WHERE AccountID='%s' AND UploadID IN (%s)" % (AID, ','.join(str(v) for v in first.values())))[0]['n']
        self.assertEqual(n, 3, 'one result each, however often it was posted')
        self.assertEqual(len([l for l in loops_in(AID) if l['LoopNo'] == loop['LoopNo']]), 1, 'the loop number is its own in the account')

    def test_a_job_result_with_a_loop_is_filed_too_and_a_repeat_changes_nothing(self):
        agent = Agent('setUp')
        agent.setUp()
        try:
            self.assertEqual(call('/api/v2/agent/hello', hello_body(), token=agent.token)[0], 200)
            job, _ = get_job(agent.token)
            run = new_run_id()
            agent.run_job(job, run)
            key = loop_id()
            result = fixture_result('stream-ok', run, mutate=lambda d: d['runs'][0].update({'loop': loop_obj(key, 1, kind='restart', side='without')}))
            status, sent, _ = upload_result(agent.token, job['id'], result)
            self.assertEqual(status, 200, sent)
            loop = loops_in(AID, agent.sid)[0]
            self.assertEqual((loop['LoopKey'], loop['Kind'], loop['Side'], loop['ScheduleID'] is not None), (key, 'restart', 'without', True))
            before = (loops_in(AID, agent.sid), its_of(AID, agent.sid, key))
            self.assertEqual(upload_result(agent.token, job['id'], result)[0], 200)
            self.assertEqual((loops_in(AID, agent.sid), its_of(AID, agent.sid, key)), before)
            self.assertEqual(before[1][0]['UploadID'], sent['upload_id'])
        finally:
            agent.doCleanups()
            sql_exec("DELETE FROM phoromatic_loop_iterations WHERE SystemID='%s'" % agent.sid)
            sql_exec("DELETE FROM phoromatic_loops WHERE SystemID='%s'" % agent.sid)

    def test_a_loop_object_this_server_cannot_use_leaves_the_result_stored_and_ungrouped(self):
        def broken(change):
            def mut(d):
                lo = loop_obj(loop_id(), 1)
                change(lo)
                d['runs'][0]['loop'] = lo
            return mut
        cases = {'v 2': lambda o: o.update(v=2), 'kind': lambda o: o.update(kind='daily'), 'side': lambda o: o.update(side='both'), 'iteration above planned': lambda o: o.update(iteration=4),
                 'planned 21': lambda o: o.update(planned=21), 'short hash': lambda o: o['suite'].update(tests_sha256='abc'), 'no boot': lambda o: o.pop('boot'), 'id not text': lambda o: o.update(id=17),
                 'boot time not a time': lambda o: o['boot'].update(at='yesterday'), 'fresh not a boolean': lambda o: o['boot'].update(fresh='yes')}
        before = len(loops_in(AID, self.a1_id))
        for name, change in cases.items():
            status, body, _ = up(self.a1, doc('a1', mutate=broken(change)))
            self.assertEqual(status, 201, (name, body))
            self.assertIsNotNone(row_in(AID, body['upload_id']), name)
        self.assertEqual(len(loops_in(AID, self.a1_id)), before, 'none of them is a loop')

    def test_the_label_is_cleaned_and_is_in_no_result_row(self):
        key = loop_id()
        label = 'Acme‮ Agent\x07 ​4.2\n7'
        status, body, _ = up(self.a1, loop_doc('a1', key, 1, label=label))
        self.assertEqual(status, 201, body)
        stored = loops_in(AID, self.a1_id)[-1]['Label']
        self.assertEqual(stored, 'Acme Agent 4.2 7')
        self.assertNotIn('Acme', json.dumps(row_in(AID, body['upload_id'])), 'the label is not in the result row (title, description, notes)')
        key2 = loop_id()
        status, body, _ = up(self.a1, loop_doc('a1', key2, 1, label='x' * 201))
        self.assertEqual(status, 201)
        self.assertIsNone([l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key2][0]['Label'], 'a label over the engine\'s own limit is left off; the loop is still grouped')
        key3 = loop_id()
        up(self.a1, loop_doc('a1', key3, 1, label='<script>alert(1)</script>'))
        self.assertEqual([l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key3][0]['Label'], '<script>alert(1)</script>', 'kept as the person typed it: whatever prints it escapes it')

    def test_a_deleted_result_marks_its_iteration_and_no_longer_holds_the_loop_open(self):
        key = loop_id()
        d1 = loop_doc('a1', key, 1)
        s1, b1, _ = up(self.a1, d1)
        s2, b2, _ = up(self.a1, loop_doc('a1', key, 2))
        self.assertEqual((s1, s2), (201, 201))
        self.assertEqual(report(self.a1, key, phase='ended')[0], 200)
        no = loops_in(AID, self.a1_id)[-1]['LoopNo']
        self.assertTrue(get_loop(AID, no)['all_in'])
        sql_exec("DELETE FROM phoromatic_results WHERE AccountID='%s' AND UploadID=%d" % (AID, b1['upload_id']))
        php('phoromatic_local_results::forget_upload(%s, %d);' % (json.dumps(AID), b1['upload_id']))
        its = its_of(AID, self.a1_id, key)
        self.assertEqual([(r['Iteration'], r['Status'], r['UploadID']) for r in its], [(1, 'result_deleted', None), (2, 'counted', b2['upload_id'])])
        loop = get_loop(AID, no)
        self.assertTrue(loop['all_in'], 'a result somebody deleted is not waited for')
        self.assertEqual([i['status_text'] for i in loop['iterations']], ['Result deleted', 'Counted'])
        s, again, _ = up(self.a1, d1)
        self.assertEqual((s, again['duplicate']), (201, False), 'the run key went with the result, so the run can be uploaded again')
        self.assertEqual([(r['Iteration'], r['Status'], r['UploadID']) for r in its_of(AID, self.a1_id, key)][0], (1, 'counted', again['upload_id']))


class TestPhaseReport(Base):
    def test_the_checks_in_order(self):
        key = loop_id()
        self.assertEqual(call(PATH + key, {'v': 1}, token=None)[0], 401)
        self.assertEqual(call(PATH + key, raw=b'[]', token=self.a1)[0], 400)
        status, body, _ = call(PATH + key, method='GET', token=self.a1)
        self.assertEqual(status, 400, body)
        for name, change in (('phase', {'phase': 'asleep'}), ('kind', {'kind': 'nightly'}), ('planned 0', {'planned': 0}), ('planned text', {'planned': '3'}), ('hash', {'suite': {'id': 7, 'revision': 3, 'tests_sha256': 'zz'}}),
                             ('no suite', {'suite': None}), ('reason with spaces', {'reason': 'two failed'}), ('outcome', {'iteration': 1, 'outcome': 'fine'}), ('v', {'v': 2}), ('side', {'side': 'both'})):
            status, body, _ = report(self.a1, key, **change)
            self.assertEqual(status, 400, (name, body))
        self.assertEqual(report(self.a1, key, planned=21)[0], 400, 'more than 20 runs is no loop')
        self.assertEqual(report(self.a1, 'short')[0], 404, 'a loop id the engine can\'t have made')
        self.assertFalse([l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key], 'none of those made a loop')
        sql_exec("UPDATE phoromatic_systems SET State=0 WHERE SystemID='%s'" % self.a2_id)
        try:
            status, body, _ = report(self.a2, key)
            self.assertEqual((status, body['error']['code']), (403, 'system_not_approved'))
        finally:
            sql_exec("UPDATE phoromatic_systems SET State=1 WHERE SystemID='%s'" % self.a2_id)
        self.assertFalse([l for l in loops_in(AID, self.a2_id) if l['LoopKey'] == key])

    def test_the_first_report_makes_the_loop_and_a_repeat_changes_nothing(self):
        key = loop_id()
        status, body, _ = report(self.a1, key, phase='checking', kind='restart', planned=8, side='without', label='  Acme   Agent ', engine='0.19.0', started=iso(time.time() - 30))
        self.assertEqual((status, body['cancel'], body['api']), (200, False, 2), body)
        loop = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertEqual((loop['State'], loop['Kind'], loop['Planned'], loop['Side'], loop['Label'], loop['Engine'], loop['SuiteID'], loop['TestsHash']), ('checking', 'restart', 8, 'without', 'Acme Agent', '0.19.0', 7, 'a' * 64))
        self.assertTrue(loop['LastHeardOn'] and loop['StartedOn'] and loop['LoopNo'] >= 1 and loop['DeadlineOn'] > loop['StartedOn'])
        self.assertEqual(report(self.a1, key, phase='checking', kind='restart', planned=8)[0], 200)
        self.assertEqual(len([l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key]), 1)
        status, body, _ = report(self.a1, key, phase='settling', reason='settle_boot', kind='restart', planned=8)
        row = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertEqual((status, row['State'], row['Reason'], row['LoopNo'], row['Label']), (200, 'settling', 'settle_boot', loop['LoopNo'], 'Acme Agent'), 'the phase moves; the number and the person\'s label stay')
        view = get_loop(AID, loop['LoopNo'])
        self.assertEqual((view['state_text'], view['reason_text']), ('Waiting for the PC to settle', 'Waiting after start-up before testing.'))

    def test_reasons_are_codes_from_a_fixed_list_and_the_server_writes_the_sentence(self):
        key = loop_id()
        report(self.a1, key, phase='paused', reason='locked')
        row = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertEqual(row['Reason'], 'locked')
        report(self.a1, key, phase='paused', reason='a_word_from_a_newer_engine')
        row = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertEqual(row['Reason'], 'other', 'stored as other: nothing the PC typed is kept')
        view = get_loop(AID, row['LoopNo'])
        self.assertEqual(view['reason_text'], 'Something else happened; the PC gave no reason this server knows.')
        self.assertNotIn('newer_engine', json.dumps(view))
        for code in ('settle_boot', 'settle_update', 'settle_wake', 'settle_signin', 'cooldown', 'pause_requested', 'locked', 'wake_during_test', 'wake_unreadable', 'test_failed', 'two_failed', 'deadline', 'cancelled', 'install_failed',
                     'engine_stopped', 'unlock_timeout', 'restart_stopped', 'restart_refused', 'other_signed_in', 'activity', 'restart_limit', 'restart_during_test', 'practice_failed', 'engine_changed', 'suite_changed', 'state_unwritable', 'agent_too_old', 'pc_lock_admin', 'pc_lock_failed', 'watch_not_running', 'watch_running'):
            key = loop_id()
            report(self.a1, key, phase='paused', reason=code)
            row = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
            self.assertEqual(row['Reason'], code, 'stored as itself, not other')
            text = php('echo json_encode(phoromatic_loops::reason_text(%s));' % json.dumps(code))
            self.assertTrue(text and text != php('echo json_encode(phoromatic_loops::reason_text("other"));'), code)

    def test_an_ended_loop_stays_ended_and_the_deadline_stays_near_the_start(self):
        key = loop_id()
        report(self.a1, key, phase='running', deadline=iso(time.time() + 80000))
        row = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertLessEqual(row['DeadlineOn'], row['StartedOn'] + 86400 + 3600, 'at most 25 hours after the start, whatever the PC says')
        report(self.a1, key, phase='running', deadline=iso(time.time() + 86400 * 5))
        row2 = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertLessEqual(row2['DeadlineOn'], row['StartedOn'] + 86400 + 3600, 'a report every 5 minutes can not keep it open for ever')
        status, body, _ = report(self.a1, key, phase='ended', reason='two_failed')
        self.assertEqual(status, 200)
        ended = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertEqual((ended['State'], ended['Reason']), ('ended', 'two_failed'))
        self.assertTrue(ended['EndedOn'])
        report(self.a1, key, phase='running')
        again = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertEqual((again['State'], again['Reason'], again['EndedOn']), ('ended', 'two_failed', ended['EndedOn']), 'a late or repeated report does not reopen it')

    def test_a_loop_the_pc_started_as_something_else_is_refused(self):
        key = loop_id()
        self.assertEqual(report(self.a1, key, kind='session')[0], 200)
        status, body, _ = report(self.a1, key, kind='restart')
        self.assertEqual((status, body['error']['code']), (400, 'bad_request'))
        status, body, _ = report(self.a1, key, suite={'id': 8, 'revision': 1, 'tests_sha256': 'a' * 64})
        self.assertEqual(status, 400, 'another suite')
        row = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertEqual((row['Kind'], row['SuiteID']), ('session', 7))

    def test_an_iterations_reason_comes_from_outcome_reason_and_never_from_the_phase_reason(self):
        key = loop_id()
        left = lambda: [(r['Status'], r['Reason']) for r in its_of(AID, self.a1_id, key) if r['Iteration'] == 1]
        self.assertEqual(report(self.a1, key, phase='cooling', reason='cooldown', iteration=1, outcome='left_out', outcome_reason='wake_during_test')[0], 200)
        self.assertEqual(left(), [('left_out', 'wake_during_test')])
        # later phase reports repeat the iteration with the phase's own reason: the iteration's stays
        for phase, reason in (('cooling', 'cooldown'), ('settling', 'settle_wake'), ('running', None)):
            self.assertEqual(report(self.a1, key, phase=phase, reason=reason, iteration=1, outcome='left_out', outcome_reason='wake_during_test')[0], 200)
            self.assertEqual(left(), [('left_out', 'wake_during_test')], phase)
        # an engine that sends no outcome_reason does not blank it, and the phase reason is not taken in its place
        self.assertEqual(report(self.a1, key, phase='settling', reason='settle_wake', iteration=1, outcome='left_out')[0], 200)
        self.assertEqual(left(), [('left_out', 'wake_during_test')])
        self.assertEqual(report(self.a1, key, phase='settling', reason='settle_wake', iteration=1, outcome='left_out', outcome_reason=None)[0], 200)
        self.assertEqual(left(), [('left_out', 'wake_during_test')])
        self.assertEqual([l['Reason'] for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key], ['settle_wake'], 'the phase reason is the loop row\'s')
        # a first report with no outcome_reason stores no reason; a word the server does not know is kept as other
        self.assertEqual(report(self.a1, key, iteration=2, outcome='counted', reason='cooldown')[0], 200)
        self.assertEqual([(r['Status'], r['Reason']) for r in its_of(AID, self.a1_id, key) if r['Iteration'] == 2], [('counted', None)])
        self.assertEqual(report(self.a1, key, iteration=3, outcome='failed', outcome_reason='a_word_from_a_newer_engine')[0], 200)
        self.assertEqual([(r['Status'], r['Reason']) for r in its_of(AID, self.a1_id, key) if r['Iteration'] == 3], [('failed', 'other')])
        self.assertEqual(report(self.a1, key, iteration=3, outcome='failed', outcome_reason='two failed')[0], 400, 'a bad code is refused by the schema')

    def test_a_deleted_result_that_did_not_count_keeps_its_status(self):
        key = loop_id()
        report(self.a1, key, iteration=1, outcome='failed', reason='test_failed')
        its = its_of(AID, self.a1_id, key)
        php('phoromatic_loops::result_deleted(%s, 12345);' % json.dumps(AID))
        self.assertEqual([(r['Status'], r['Reason']) for r in its_of(AID, self.a1_id, key)], [(r['Status'], r['Reason']) for r in its])

    def test_linux_power_modes_with_a_dash_are_kept_and_ones_with_other_characters_are_not(self):
        for mode, want in (('balanced-performance', 'balanced-performance'), ('low-power', 'low-power'), ('Bad Mode', 'unknown'), ('a;b', 'unknown')):
            key = loop_id()
            doc_ = loop_doc('a1', key, 1)
            doc_['runs'][0]['loop']['env']['power_mode'] = mode
            status, body, _ = up(self.a1, doc_)
            self.assertEqual(status, 201, body)
            it = its_of(AID, self.a1_id, key)[0]
            self.assertEqual(json.loads(it['EnvJSON'])['power_mode'], want, mode)

    def test_an_earlier_run_arriving_late_moves_the_start_and_the_deadline_back(self):
        key = loop_id()
        now = time.time()

        def at(n, t):
            d = loop_doc('a1', key, n)
            d['runs'][0]['started'] = iso(t)[:-1] + '.000Z'
            d['runs'][0]['ended'] = iso(t + 30)[:-1] + '.000Z'
            return d
        up(self.a1, at(2, now - 100))
        row = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertLessEqual(abs(row['StartedOn'] - (now - 100)), 3)
        up(self.a1, at(1, now - 500))
        again = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        self.assertLessEqual(abs(again['StartedOn'] - (now - 500)), 3, 'the earlier run sets the start')
        self.assertEqual(again['DeadlineOn'] - again['StartedOn'], row['DeadlineOn'] - row['StartedOn'], 'the deadline follows the start')
        up(self.a1, at(3, now - 50))
        self.assertEqual([l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]['StartedOn'], again['StartedOn'], 'a later run does not move it')

    def test_a_report_before_its_result_waits_for_it_and_all_results_are_in_once_it_lands(self):
        key = loop_id()
        run = new_run_id()
        report(self.a1, key, phase='sending', iteration=1, outcome='counted', run=run)
        report(self.a1, key, phase='ended')
        no = loops_in(AID, self.a1_id)[-1]['LoopNo']
        view = get_loop(AID, no)
        self.assertEqual((view['ended'], view['waiting_results'], view['all_in']), (True, 1, False), 'ended, but the result is not here yet')
        status, body, _ = up(self.a1, loop_doc('a1', key, 1, run=run))
        self.assertEqual(status, 201, body)
        view = get_loop(AID, no)
        self.assertEqual((view['waiting_results'], view['all_in'], [(i['Iteration'], i['Status'], i['UploadID']) for i in view['iterations']]), (0, True, [(1, 'counted', body['upload_id'])]))
        self.assertEqual(len(its_of(AID, self.a1_id, key)), 1, 'the result took the place the report made; one iteration')
        # a failed and a left-out iteration have no result and do not hold it open
        key2 = loop_id()
        report(self.a1, key2, iteration=1, outcome='failed', reason='test_failed')
        report(self.a1, key2, iteration=2, outcome='left_out', reason='wake_during_test')
        report(self.a1, key2, phase='ended')
        view = get_loop(AID, loops_in(AID, self.a1_id)[-1]['LoopNo'])
        self.assertEqual((view['all_in'], sorted(view['counts'].items())), (True, [('failed', 1), ('left_out', 1)]))

    def test_no_word_since_after_thirty_minutes_and_never_for_an_ended_loop(self):
        key = loop_id()
        up(self.a1, loop_doc('a1', key, 1))
        no = loops_in(AID, self.a1_id)[-1]['LoopNo']
        view = get_loop(AID, no)
        self.assertEqual((view['silent'], view['last_iteration']), (False, 1))
        sql_exec("UPDATE phoromatic_loops SET LastHeardOn = %d WHERE AccountID='%s' AND SystemID='%s' AND LoopKey='%s'" % (time.time() - 1790, AID, self.a1_id, key))
        self.assertFalse(get_loop(AID, no)['silent'])
        sql_exec("UPDATE phoromatic_loops SET LastHeardOn = %d WHERE AccountID='%s' AND SystemID='%s' AND LoopKey='%s'" % (time.time() - 1810, AID, self.a1_id, key))
        self.assertTrue(get_loop(AID, no)['silent'])
        report(self.a1, key, phase='ended')
        sql_exec("UPDATE phoromatic_loops SET LastHeardOn = %d WHERE AccountID='%s' AND SystemID='%s' AND LoopKey='%s'" % (time.time() - 99999, AID, self.a1_id, key))
        self.assertFalse(get_loop(AID, no)['silent'])

    def test_an_iteration_that_changes_status_does_not_keep_the_old_reason(self):
        key = loop_id()
        reason = lambda: [(r['Status'], r['Reason']) for r in its_of(AID, self.a1_id, key) if r['Iteration'] == 1]
        self.assertEqual(report(self.a1, key, iteration=1, outcome='left_out', outcome_reason='locked')[0], 200)
        self.assertEqual(reason(), [('left_out', 'locked')])
        self.assertEqual(report(self.a1, key, iteration=1, outcome='left_out')[0], 200)
        self.assertEqual(reason(), [('left_out', 'locked')], 'the same status keeps its reason when this word has none')
        self.assertEqual(report(self.a1, key, iteration=1, outcome='counted')[0], 200)
        self.assertEqual(reason(), [('counted', None)], 'counted is not "locked"')
        self.assertEqual(report(self.a1, key, iteration=1, outcome='failed', outcome_reason='test_failed')[0], 200)
        self.assertEqual(reason(), [('failed', 'test_failed')], 'a new status takes its own reason')

    def test_the_upload_only_token_may_report(self):
        sql_exec("UPDATE phoromatic_system_tokens SET Scope='upload' WHERE SystemID='%s'" % self.a2_id)
        try:
            self.assertEqual(report(self.a2, loop_id())[0], 200)
        finally:
            sql_exec("UPDATE phoromatic_system_tokens SET Scope=NULL WHERE SystemID='%s'" % self.a2_id)


class TestTenancy(Base):
    def test_the_same_loop_id_from_another_account_or_system_is_another_loop(self):
        key = loop_id()
        self.assertEqual(report(self.a1, key, label='Mine A1', side='with')[0], 200)
        self.assertEqual(report(self.b1, key, label='Theirs B1', side='without')[0], 200)
        self.assertEqual(report(self.a2, key, label='Mine A2', side='with', phase='ended')[0], 200)
        a1 = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
        a2 = [l for l in loops_in(AID, self.a2_id) if l['LoopKey'] == key][0]
        b1 = [l for l in loops_in(self.other, self.b1_id) if l['LoopKey'] == key][0]
        self.assertEqual((a1['Label'], a1['State']), ('Mine A1', 'running'), 'another system of the same account does not touch it')
        self.assertEqual((a2['Label'], a2['State']), ('Mine A2', 'ended'))
        self.assertEqual((b1['Label'], b1['Side']), ('Theirs B1', 'without'))
        self.assertEqual(len({(a1['AccountID'], a1['SystemID']), (a2['AccountID'], a2['SystemID']), (b1['AccountID'], b1['SystemID'])}), 3)
        # results too: the same loop id and iteration from the three, one each
        for tok, seed in ((self.a1, 'a1'), (self.a2, 'a2'), (self.b1, 'b1')):
            self.assertEqual(up(tok, loop_doc(seed, key, 1))[0], 201)
        self.assertEqual([len(its_of(AID, self.a1_id, key)), len(its_of(AID, self.a2_id, key)), len(its_of(self.other, self.b1_id, key))], [1, 1, 1])
        self.assertNotEqual(its_of(AID, self.a1_id, key)[0]['UploadID'], its_of(AID, self.a2_id, key)[0]['UploadID'])

    def test_one_account_never_reads_another_accounts_loops(self):
        key = loop_id()
        report(self.b1, key, label='Secret B label')
        b = [l for l in loops_in(self.other, self.b1_id) if l['LoopKey'] == key][0]
        theirs_as_a = php('echo json_encode(phoromatic_loops::get(%s, %d));' % (json.dumps(AID), b['LoopNo']))
        self.assertNotIn('Secret B label', json.dumps(theirs_as_a), 'the same loop number in account A is A\'s own loop or nothing')
        listing = php('echo json_encode(phoromatic_loops::all(%s, 500));' % json.dumps(AID))
        self.assertNotIn('Secret B label', json.dumps(listing))
        listing_b = php('echo json_encode(phoromatic_loops::all(%s, 500));' % json.dumps(self.other))
        self.assertIn('Secret B label', json.dumps(listing_b))
        self.assertTrue(all(l['AccountID'] == self.other for l in listing_b))
        self.assertTrue(all(l['AccountID'] == AID for l in listing))

    def test_a_result_with_another_accounts_suite_id_does_not_borrow_its_title(self):
        title = 'Other account\'s suite title'
        sql_exec("INSERT OR REPLACE INTO phoromatic_native_suites (AccountID, SuiteID, Title, Description, Revision, CreatedOn, CreatedBy) VALUES ('%s', 7, '%s', '', 1, 'now', 'qc')" % (self.other, title))
        try:
            key = loop_id()
            self.assertEqual(up(self.a1, loop_doc('a1', key, 1))[0], 201)
            loop = [l for l in loops_in(AID, self.a1_id) if l['LoopKey'] == key][0]
            self.assertIsNone(loop['SuiteTitle'], 'the title comes from the token\'s own account only')
        finally:
            sql_exec("DELETE FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=7" % self.other)


class Rig(Base):
    """Systems with a due native schedule each, on machine ids of the test's choosing"""

    def rig(self, seed, account=None):
        account = account or AID
        token, sid = enroll_in(account, seed, 'b10-hold-' + seed)
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_v2_jobs WHERE SystemID='%s'" % sid)
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_loops WHERE SystemID='%s'" % sid)
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_loop_iterations WHERE SystemID='%s'" % sid)
        if account == AID:
            sched = native_schedule(sid)
            self.addCleanup(drop_native_schedule, sched)
        self.assertEqual(call('/api/v2/agent/hello', hello_body(seed), token=token)[0], 200)
        return token, sid

    def poll(self, token, seed):
        job, body = get_job(token, seed=seed)
        return job, body['hold']


class TestJobHold(Rig):
    HOLD = 'A Baseline mode loop is open on this PC, so no job is started until it ends.'

    def test_no_job_while_a_loop_is_open_and_the_next_poll_after_it_ends_gets_one(self):
        token, sid = self.rig('c1')
        key = loop_id()
        self.assertEqual(report(token, key, phase='settling', reason='settle_boot')[0], 200)
        job, hold = self.poll(token, 'c1')
        self.assertEqual((job, hold), (None, self.HOLD))
        self.assertEqual(report(token, key, phase='paused', reason='pause_requested')[0], 200)
        self.assertIsNone(self.poll(token, 'c1')[0], 'a paused loop is still open')
        self.assertEqual(report(token, key, phase='ended')[0], 200)
        job, hold = self.poll(token, 'c1')
        self.assertIsNotNone(job, hold)

    def test_the_hold_ends_at_the_loops_deadline(self):
        token, sid = self.rig('c2')
        key = loop_id()
        self.assertEqual(report(token, key)[0], 200)
        row = [l for l in loops_in(AID, sid) if l['LoopKey'] == key][0]
        self.assertTrue(row['DeadlineOn'] > time.time() + 80000, 'the deadline is a day and a bit away')
        self.assertIsNone(self.poll(token, 'c2')[0])
        sql_exec("UPDATE phoromatic_loops SET DeadlineOn = %d WHERE AccountID='%s' AND SystemID='%s' AND LoopKey='%s'" % (time.time() - 5, AID, sid, key))
        job, hold = self.poll(token, 'c2')
        self.assertIsNotNone(job, 'a loop that is past its deadline holds nothing, whatever state it was left in: %s' % hold)

    def test_only_the_newest_loop_of_a_system_holds(self):
        token, sid = self.rig('c3')
        old, new = loop_id(), loop_id()
        self.assertEqual(report(token, old)[0], 200)
        self.assertEqual(report(token, new)[0], 200)
        self.assertEqual(report(token, new, phase='ended')[0], 200)
        self.assertEqual([l['State'] for l in loops_in(AID, sid) if l['LoopKey'] in (old, new)], ['running', 'ended'])
        job, hold = self.poll(token, 'c3')
        self.assertIsNotNone(job, 'the older loop was left open by a PC that moved on: %s' % hold)

    def test_a_loop_on_another_system_of_the_same_pc_holds_and_one_on_another_pc_does_not(self):
        desk, desk_id = self.rig('c4')
        agent, agent_id = self.rig('c4')       # the Unattended agent's system: the same machine id on its own live token
        other_pc, other_id = self.rig('c5')
        self.assertEqual(report(desk, loop_id())[0], 200)
        job, hold = self.poll(agent, 'c4')
        self.assertEqual((job, hold), (None, self.HOLD))
        job, hold = self.poll(other_pc, 'c5')
        self.assertIsNotNone(job, hold)
        # a revoked token no longer says who is on the PC
        sql_exec("UPDATE phoromatic_system_tokens SET RevokedOn='2026-01-01 00:00:00' WHERE SystemID='%s'" % desk_id)
        job, hold = self.poll(agent, 'c4')
        self.assertIsNotNone(job, hold)

    def test_another_accounts_loop_never_holds_even_on_the_same_machine_id(self):
        mine, mine_id = self.rig('c6')
        theirs, their_id = self.rig('c6', account=self.other)
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_loops WHERE SystemID='%s'" % their_id)
        self.assertEqual(report(theirs, loop_id())[0], 200)
        self.assertEqual(len(loops_in(self.other, their_id)), 1)
        job, hold = self.poll(mine, 'c6')
        self.assertIsNotNone(job, hold)


class TestUploadOnlyToken(Rig):
    def test_the_upload_only_token_posts_results_and_reports_loops_and_nothing_else(self):
        token, sid = self.rig('e1')
        sql_exec("UPDATE phoromatic_system_tokens SET Scope='upload' WHERE SystemID='%s'" % sid)
        key = loop_id()
        self.assertEqual(report(token, key)[0], 200)
        self.assertEqual(up(token, loop_doc('e1', key, 1))[0], 201)
        for path, body in (('/api/v2/agent/hello', hello_body('e1')), ('/api/v2/agent/poll', poll_body('e1')), ('/api/v2/jobs/1/events', {'events': []}),
                           ('/api/v2/jobs/1/end', {'status': 'ok', 'reason': None, 'run': None})):
            status, reply, _ = call(path, body, token=token)
            self.assertEqual((status, reply['error']['code']), (403, 'wrong_token_scope'), path)
        status, reply, _ = call('/api/v2/suites', token=token, method='GET')
        self.assertEqual((status, reply['error']['code']), (403, 'wrong_token_scope'))
        status, reply, _ = call('/api/v2/catalog', token=token, method='GET')
        self.assertEqual((status, reply['error']['code']), (403, 'wrong_token_scope'))
        sql_exec("UPDATE phoromatic_system_tokens SET Scope=NULL WHERE SystemID='%s'" % sid)
        self.assertEqual(call('/api/v2/agent/poll', poll_body('e1'), token=token)[0], 200, 'the same token without the scope is an ordinary agent token')


if __name__ == '__main__':
    unittest.main()
