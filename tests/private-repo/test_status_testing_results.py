"""The Testing and Results queries behind the W6a bands (phoromatic_status::testing and results), the pure next_run(), and the NULL
LastCommunication notice in system_check_if_down(). Each case runs PHP inside the server container on the real database at a chosen moment.
Run through tests/private-repo/run.sh (part of http/all)."""
import json
import subprocess
import unittest
import uuid

from bench_helpers import drop_schedule, schedule
from test_private_repo_http import AID, SRV, new_account, sql
from test_private_repo_tokens import sql_exec
from test_status_classifier import srv_php

PRELUDE = ('chdir("/bench/pts-core/phoromatic/public_html"); define("PHOROMATIC_SERVER", true); define("PTS_MODE", "WEB_CLIENT"); define("PTS_AUTO_LOAD_OBJECTS", true);'
           'include("../../pts-core.php"); pts_core::init(); phoromatic_server::prepare_database(); $in = json_decode(stream_get_contents(STDIN), true); ')


def srv_raw(code, arg=None):
    """All of the PHP output (notices included), not just the last line"""
    run = subprocess.run(['docker', 'exec', '-i', SRV, 'php', '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', PRELUDE + code], input=json.dumps(arg), capture_output=True, text=True)
    return run.stdout + run.stderr


class TestNextRun(unittest.TestCase):
    MON_10 = '2026-12-07 10:00:00'   # a Monday; ActiveOn counts Monday as 0
    SUN_2359 = '2026-12-06 23:59:30'

    def run_cases(self, cases):
        return srv_php('$o = array(); foreach($in as $c) { $o[] = array(phoromatic_server::next_run($c[1], $c[2], strtotime($c[0])), phoromatic_server::next_run($c[1], $c[2], strtotime($c[0]), true)); } echo json_encode($o);', cases)

    def test_next_run(self):
        got = self.run_cases([
            [self.MON_10, '0', '11.30'],            # today, later
            [self.MON_10, '0', '10.00'],            # this very minute
            [self.MON_10, '0', '09.00'],            # today, passed
            [self.MON_10, '3', '08.00'],            # another day this week
            [self.MON_10, '', '08.00'],             # no days ticked
            [self.MON_10, '0,2', '09.00'],          # today passed, Wednesday is next
            [self.SUN_2359, '0', '00.00'],          # midnight: Monday 00:00 is a minute away, only when the week wraps
            [self.SUN_2359, '6', '23.59'],          # Sunday 23:59 itself, 30 s in
            [self.MON_10, '0', ''],                 # no time of day
            [self.MON_10, '0', 'x.y'],
        ])
        self.assertEqual(got, [[90, 90], [0, 0], [False, 10020], [4200, 4200], [False, False], [1880, 1880], [False, 1], [0, 0], [False, False], [False, False]])


class TestNullLastCommunication(unittest.TestCase):
    def test_a_system_that_never_checked_in_raises_no_notice(self):
        sid = 'QCNULL' + uuid.uuid4().hex[:6].upper()
        try:
            self.assertEqual(sql_exec("INSERT INTO phoromatic_systems (AccountID, SystemID, Title, State, CurrentTask, LastCommunication, EstimatedTimeForTask) VALUES ('%s', '%s', 'qcnull never', 1, 'Running x', NULL, 30)" % (AID, sid)), 'ok')
            out = srv_raw('$d = phoromatic_server::system_check_if_down($in[0], $in[1], null, "Running x"); $e = phoromatic_server::system_check_if_down($in[0], $in[1], "", "Unknown"); '
                          '$m = phoromatic_status::main($in[0]); $t = phoromatic_status::dashboard($in[0]); $x = phoromatic_status::testing($in[0]); echo "\\nRESULT" . json_encode(array($d, $e)) . "\\n";', [AID, sid])
            self.assertNotIn('Deprecated', out)
            self.assertNotIn('Warning', out)
            self.assertNotIn('Notice', out)
            self.assertIn('RESULT[false,true]', out, 'never seen is not down by age; the Unknown task still is')
        finally:
            sql_exec("DELETE FROM phoromatic_systems WHERE SystemID='%s'" % sid)


class TestResultsAndTesting(unittest.TestCase):
    INS = "INSERT INTO phoromatic_results (AccountID, UploadID, ScheduleID, Trigger, UploadTime, Title, SystemID, PPRID, DisplayStatus, InProgress) VALUES ('%s', %d, %d, 't', %s, 'qcw6a r%d', 'X', '%s', %d, %d)"

    @classmethod
    def setUpClass(cls):
        user = 'qcw6a' + uuid.uuid4().hex[:6]
        new_account(user)
        cls.B = sql("SELECT AccountID FROM phoromatic_users WHERE UserName='%s'" % user)[0]['AccountID']
        cls.UID = 70000 + int(uuid.uuid4().int % 9000) * 10
        cls.ids = []

    def seed(self, aid, n, offset, sched=0, pprid=None, display=1, progress=0):
        uid = self.UID + len(self.ids)
        self.ids.append((aid, uid))
        self.assertEqual(sql_exec(self.INS % (aid, uid, sched, "datetime('now', 'localtime', '%s')" % offset, n, pprid or 'QCW6A%d' % uid, display, progress)), 'ok')

    def tearDown(self):
        for aid, uid in self.ids:
            sql_exec("DELETE FROM phoromatic_results WHERE AccountID='%s' AND UploadID=%d" % (aid, uid))
        self.ids = []
        sql_exec("DELETE FROM phoromatic_schedules WHERE AccountID='%s' AND Title LIKE 'qcw6a%%'" % self.B)

    def test_results_counts_match_the_list_and_ignore_other_accounts(self):
        base_a = srv_php('echo json_encode(phoromatic_status::results($in[0]));', [AID])
        self.seed(self.B, 1, '-1 seconds')
        self.seed(self.B, 2, '-2 seconds', display=0)               # hidden by DisplayStatus: the list shows it, so it counts
        self.seed(self.B, 3, '-3 seconds', progress=1)
        self.seed(self.B, 4, '-3 days')
        self.seed(self.B, 5, '-10 days')
        for i in range(3):                                          # account A gets rows B must never count
            self.seed(AID, 10 + i, '-%d seconds' % (i + 1), progress=1)
        got = srv_php('$a = phoromatic_status::results($in[0]); $r = phoromatic_server::$db->querySingle("SELECT COUNT(*) FROM phoromatic_results WHERE AccountID = \'" . SQLite3::escapeString($in[0]) . "\'"); echo json_encode(array($a, $r));', [self.B])
        b, total = got
        self.assertEqual((b['today'], b['last_7_days'], b['in_progress'], total), (3, 4, 1, 5), 'the hidden result counts, exactly as the list shows it')
        self.assertLess(b['last_upload_age'], 120)
        a = srv_php('echo json_encode(phoromatic_status::results($in[0]));', [AID])
        self.assertEqual((a['today'] - base_a['today'], a['in_progress'] - base_a['in_progress']), (3, 3), "A counts its own rows and none of B's")
        none = srv_php('echo json_encode(phoromatic_status::results($in[0]));', ['NOSUCHACCOUNT'])
        self.assertEqual((none['today'], none['last_7_days'], none['in_progress'], none['last_upload'], none['last_upload_age']), (0, 0, 0, None, None))

    def test_testing_rows_bands_and_isolation(self):
        sa = 'QCW6ASYS' + uuid.uuid4().hex[:5].upper()
        sched_a = None
        try:
            self.assertEqual(sql_exec("INSERT INTO phoromatic_systems (AccountID, SystemID, Title, State, CurrentTask, LastCommunication) VALUES ('%s', '%s', 'qcw6a sys', 1, 'Idling', datetime('now'))" % (AID, sa)), 'ok')
            sched_a = schedule(sa, 'qcw6a A sched')
            sched_b = 9100 + int(uuid.uuid4().int % 800)
            self.assertEqual(sql_exec("INSERT INTO phoromatic_schedules (AccountID, ScheduleID, Title, Description, State, ActiveOn, RunAt, RunTargetSystems, RunTargetGroups, RunPriority, LastModifiedBy) VALUES ('%s', %d, 'qcw6a B active', 'x', 1, '0,1,2,3,4,5,6', '12.00', '', '', 100, 'qc')" % (self.B, sched_b)), 'ok')
            self.assertEqual(sql_exec("INSERT INTO phoromatic_schedules_tests (AccountID, ScheduleID, TestProfile, TestArguments, TestDescription) VALUES ('%s', %d, 'pts/qc-1.0.0', '', 'qc')" % (self.B, sched_b)), 'ok')
            self.assertEqual(sql_exec("INSERT INTO phoromatic_schedules (AccountID, ScheduleID, Title, Description, State, ActiveOn, RunAt, RunTargetSystems, RunTargetGroups, RunPriority, LastModifiedBy) VALUES ('%s', %d, 'qcw6a B off', 'x', 0, '1', '12.00', '', '', 100, 'qc')" % (self.B, sched_b + 1000)), 'ok')
            self.seed(self.B, 1, '-2 days', sched=sched_b, pprid='QCW6AOLD')
            self.seed(self.B, 2, '-1 hours', sched=sched_b, pprid='QCW6ANEW')
            self.seed(AID, 3, '-1 seconds', sched=sched_a, pprid='QCW6AMINE')
            got = srv_php('echo json_encode(array(phoromatic_status::testing($in[0]), phoromatic_status::testing($in[1])));', [self.B, AID])
            tb, ta = got
            self.assertEqual([r['id'] for r in tb['rows']], sorted([sched_b, sched_b + 1000], key=lambda i: (0, i)))
            self.assertEqual((tb['band']['active'], tb['band']['inactive'], tb['band']['running_now']), (1, 1, 0))
            active = [r for r in tb['rows'] if r['id'] == sched_b][0]
            off = [r for r in tb['rows'] if r['id'] == sched_b + 1000][0]
            self.assertEqual((active['last_pprid'], active['active']), ('QCW6ANEW', True), 'last run is the newest result of that schedule')
            self.assertLess(abs(active['last_run_age'] - 3600), 120)
            self.assertIsNotNone(active['next_run_minutes'])
            self.assertLessEqual(active['next_run_minutes'], 1440, 'daily schedule: within a day, week wrapping')
            self.assertEqual((off['active'], off['next_run_minutes'], off['last_run']), (False, None, None))
            self.assertEqual(tb['band']['next_run_minutes'], active['next_run_minutes'])
            self.assertEqual(active['systems'], [])
            # account B never sees A's schedule or result, and A never B's
            self.assertNotIn(str(sched_a), [str(r['id']) for r in tb['rows']])
            self.assertNotIn('QCW6AMINE', json.dumps(tb))
            self.assertNotIn('QCW6ANEW', json.dumps(ta))
            mine = [r for r in ta['rows'] if r['id'] == sched_a][0]
            self.assertEqual((mine['last_pprid'], [s['id'] for s in mine['systems']], [s['name'] for s in mine['systems']]), ('QCW6AMINE', [sa], ['qcw6a sys']))
        finally:
            if sched_a is not None:
                drop_schedule(sched_a)
            sql_exec("DELETE FROM phoromatic_schedules_tests WHERE AccountID='%s' AND TestProfile='pts/qc-1.0.0'" % self.B)
            sql_exec("DELETE FROM phoromatic_systems WHERE SystemID='%s'" % sa)


if __name__ == '__main__':
    unittest.main()
