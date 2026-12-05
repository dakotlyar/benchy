"""The system status classifier (phoromatic_status, B7 W5a): the first matching rule wins, the client's promise of its next check-in and the task
percentage are clamped, an agent that stops goes late and then Not responding (R3), and the Main and Dashboard queries only ever see the account
they are given.

The classifier is a PHP class with no page of its own yet, so each case runs it inside the server container on the real database (at a chosen
moment, passed in), the way test_benches_issue.py does. Run through tests/private-repo/run.sh (part of http/all).
"""
import json
import subprocess
import unittest
import uuid

from bench_helpers import drop_schedule, new_system, req, schedule, system_row
from test_private_repo_http import AID, SRV, new_account, sql
from test_private_repo_tokens import sql_exec

OTHER_AID = None  # the second account, made once by TestAccountQueries


def srv_php(code, arg=None):
    """Run PHP in the server container with pts-core and the database loaded; the last echo is JSON"""
    driver = ('chdir("/bench/pts-core/phoromatic/public_html"); define("PHOROMATIC_SERVER", true); define("PTS_MODE", "WEB_CLIENT"); define("PTS_AUTO_LOAD_OBJECTS", true);'
              'include("../../pts-core.php"); pts_core::init(); phoromatic_server::prepare_database(); $in = json_decode(stream_get_contents(STDIN), true); ' + code)
    run = subprocess.run(['docker', 'exec', '-i', SRV, 'php', '-d', 'display_errors=1', '-r', driver], input=json.dumps(arg), capture_output=True, text=True)
    try:
        return json.loads(run.stdout.strip().splitlines()[-1])
    except (ValueError, IndexError):
        raise AssertionError('PHP gave no JSON: %s %s' % (run.stdout[-800:], run.stderr[-800:]))


def classify_at(sid, minutes_after_last, aid=AID):
    """The status of system sid, at the given number of minutes after its last check-in (read from the database)"""
    return srv_php('$st = phoromatic_server::$db->prepare("SELECT * FROM phoromatic_systems WHERE AccountID = :a AND SystemID = :y"); $st->bindValue(":a", $in[0]); $st->bindValue(":y", $in[1]);'
                   '$row = $st->execute()->fetchArray(SQLITE3_ASSOC); echo json_encode(phoromatic_status::system($in[0], $row, strtotime($row["LastCommunication"]) + $in[2] * 60));',
                   [aid, sid, minutes_after_last])


class TestClamps(unittest.TestCase):
    def test_promise_and_percent_clamps(self):
        got = srv_php('$p = array(); foreach($in["p"] as $v) { $p[] = phoromatic_status::clamp_promise($v); } $q = array(); foreach($in["q"] as $v) { $q[] = phoromatic_status::clamp_percent($v); } echo json_encode(array($p, $q));',
                      {'p': [5, '5', '5 min', 0, -3, 1, 1440, 1441, 99999999999, '', 'abc', None, 7.9, [1], '1e9'],
                       'q': [50, '50', -5, 0, 100, 101, 99999999999, 'abc', '12abc', None, 33.9, [4], '"><x']})
        self.assertEqual(got[0], [5, 5, 5, 0, 0, 1, 1440, 0, 0, 0, 0, 0, 7, 0, 0], 'a promise outside 1 to 1440 minutes counts as none')
        self.assertEqual(got[1], [50, 50, 0, 0, 100, 100, 100, 0, 12, 0, 33, 0, 0], 'a percentage is an integer 0 to 100')


class TestPrecedence(unittest.TestCase):
    NOW = 1800000000

    def run_rows(self, rows):
        base = {'SystemID': 'QCNOSUCH', 'State': 1, 'CurrentTask': '', 'TimeToNextCommunication': 0, 'MaintenanceMode': 0, 'AdoptionCandidate': None, 'CandidateTitle': None}
        out = srv_php('$out = array(); foreach($in["rows"] as $r) { $r = array_merge($in["base"], $r); $r["LastCommunication"] = date("Y-m-d H:i:s", $in["now"] - $r["_age"] * 60); '
                      '$out[] = phoromatic_status::system("' + AID + '", $r, $in["now"]); } echo json_encode($out);',
                      {'rows': rows, 'base': base, 'now': self.NOW})
        return out

    def test_the_first_matching_rule_wins(self):
        cases = [  # (row, state, card, tone)
            ({'State': 0, 'CurrentTask': 'Unknown', '_age': 1}, 'waiting_approval', 'attention', 'warn'),            # 1 beats 2
            ({'State': 1, 'CurrentTask': 'Unknown', '_age': 1}, 'not_responding', 'attention', 'bad'),               # 2 beats 3 to 6
            ({'CurrentTask': 'Running Benchmarks', '_age': 200}, 'not_responding', 'attention', 'bad'),              # 2 beats 4: three hours of silence
            ({'CurrentTask': 'Shutdown Running', '_age': 1}, 'shutdown', 'offline', 'na'),                           # 3 beats 4
            ({'CurrentTask': 'Idling, Installing', '_age': 1}, 'running', 'running', 'info'),                        # 4 beats 5
            ({'CurrentTask': 'Issued: pts/x', '_age': 1}, 'running', 'running', 'info'),
            ({'CurrentTask': 'Finishing up', '_age': 1}, 'running', 'running', 'info'),
            ({'CurrentTask': 'Idling', '_age': 1}, 'idle', 'idle', 'good'),
            ({'CurrentTask': 'Awaiting Authorization', '_age': 1}, 'other', 'idle', 'neutral'),                      # 6: the task text
            ({'CurrentTask': 'Setting up', '_age': 1}, 'other', 'idle', 'neutral'),
        ]
        got = self.run_rows([c[0] for c in cases])
        for (row, state, card, tone), st in zip(cases, got):
            self.assertEqual((st['state'], st['card'], st['tone']), (state, card, tone), row)
        self.assertEqual(got[8]['label'], 'Awaiting Authorization', 'rule 6 shows the task text')
        self.assertEqual(got[0]['label'], 'Waiting for approval')

    def test_adoption_label_and_flags(self):
        got = self.run_rows([
            {'State': 0, 'AdoptionCandidate': 'QCOLD', 'CandidateTitle': 'Old box', '_age': 1},
            {'State': 0, 'AdoptionCandidate': 'QCGONE', 'CandidateTitle': None, '_age': 1},
            {'CurrentTask': 'Idling', 'MaintenanceMode': 1, '_age': 1},
            {'CurrentTask': 'Running x', 'EnginePolicy': 'native', 'SystemProperties': json.dumps({'benchy_agent': {'not_set_up_reason': 'home_not_protected'}}), '_age': 1},
            {'CurrentTask': 'Running x', 'EnginePolicy': 'native', 'SystemProperties': json.dumps({'benchy_agent': {'not_set_up_reason': 'something_else'}}), '_age': 1},
            {'CurrentTask': 'Running x', 'EnginePolicy': 'legacy', 'SystemProperties': json.dumps({'benchy_agent': {'not_set_up_reason': 'home_not_protected'}}), '_age': 1},
        ])
        self.assertEqual(got[0]['label'], 'Same MAC as Old box: decide')
        self.assertEqual(got[1]['label'], 'Same MAC as a system that no longer exists: decide')
        self.assertEqual([f['key'] for f in got[2]['flags']], ['maintenance'])
        self.assertEqual(got[2]['card'], 'idle', 'maintenance is a flag only')
        self.assertEqual([f['key'] for f in got[3]['flags']], ['not_set_up'])
        self.assertEqual((got[3]['state'], got[3]['card']), ('running', 'attention'), 'an attention flag moves the system to Needs attention but not off its status')
        self.assertEqual(got[4]['flags'], [])
        self.assertEqual(got[5]['flags'], [])

    def test_late_needs_a_promise_and_ten_minutes_of_grace(self):
        rows = [{'CurrentTask': 'Idling', 'TimeToNextCommunication': t, '_age': a} for t, a in
                ((5, 14), (5, 16), (0, 500), (-5, 500), (1441, 500), (99999999, 500), ('abc', 500), (1440, 1000))]
        got = [s['late'] for s in self.run_rows(rows)]
        self.assertEqual(got, [False, True, False, False, False, False, False, False])
        # shut down and waiting systems are not "late": they are not expected to check in
        got = self.run_rows([{'CurrentTask': 'Shutdown', 'TimeToNextCommunication': 5, '_age': 30}, {'State': 0, 'TimeToNextCommunication': 5, '_age': 30}])
        self.assertEqual([s['late'] for s in got], [False, False])


class TestStoppedAgent(unittest.TestCase):
    """R3: an agent that reports a running task and a promise, then stops: late first, Not responding later"""

    def test_late_then_not_responding(self):
        msi, sid = new_system()
        try:
            req(msi, 'update_system_status', a='Running Benchmarks For: qc', o='5')
            self.assertEqual(int(system_row(sid)['TimeToNextCommunication']), 5, 'the promise was stored as sent')
            fresh = classify_at(sid, 1)
            self.assertEqual((fresh['state'], fresh['late']), ('running', False))
            self.assertFalse(classify_at(sid, 14)['late'], 'inside the promise and the 10 minute grace')
            late = classify_at(sid, 16)
            self.assertEqual((late['state'], late['late'], late['tone']), ('running', True, 'info'), 'still shown as running, but late')
            self.assertGreaterEqual(late['age_seconds'], 16 * 60)
            gone = classify_at(sid, 130)
            self.assertEqual((gone['state'], gone['card'], gone['tone'], gone['label']), ('not_responding', 'attention', 'bad', 'Not responding'))
            self.assertFalse(gone['late'])
        finally:
            sql_exec("DELETE FROM phoromatic_systems WHERE SystemID='%s'" % sid)

    def test_a_huge_or_odd_promise_never_hides_a_stopped_agent(self):
        msi, sid = new_system()
        try:
            req(msi, 'update_system_status', a='Running Benchmarks For: qc', o='99999999')
            self.assertFalse(classify_at(sid, 60)['late'], 'a promise outside 1 to 1440 minutes counts as none')
            self.assertEqual(classify_at(sid, 130)['state'], 'not_responding', 'the check on a long silence still trips')
        finally:
            sql_exec("DELETE FROM phoromatic_systems WHERE SystemID='%s'" % sid)


class TestAccountQueries(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        global OTHER_AID
        user = 'qcstat' + uuid.uuid4().hex[:6]
        new_account(user)
        OTHER_AID = sql("SELECT AccountID FROM phoromatic_users WHERE UserName='%s'" % user)[0]['AccountID']

    def test_main_and_dashboard_see_only_the_given_account(self):
        msi, sid = new_system(title='qcstat mine')
        sched = schedule(sid, 'qcstat sched')
        other = 'QCOTHER' + uuid.uuid4().hex[:6].upper()
        note_aid = None
        try:
            req(msi, 'update_system_status', a='Running Benchmarks For: qc', sched=str(sched), o='5')
            self.assertEqual(sql_exec("INSERT INTO phoromatic_systems (AccountID, SystemID, Title, State, CurrentTask, LastCommunication) VALUES ('%s', '%s', 'qcstat theirs', 1, 'Running x', datetime('now'))" % (OTHER_AID, other)), 'ok')
            self.assertEqual(sql_exec("INSERT INTO phoromatic_results (AccountID, UploadID, ScheduleID, Trigger, UploadTime, Title, SystemID, PPRID) VALUES ('%s', 991, 0, 't', datetime('now', 'localtime'), 'qcstat their result', '%s', 'QCPPRTHEIRS')" % (OTHER_AID, other)), 'ok')
            mine = srv_php('echo json_encode(array(phoromatic_status::main($in[0]), phoromatic_status::dashboard($in[0]), phoromatic_status::main($in[1])));', [AID, OTHER_AID])
            main, tiles, theirs = mine
            titles = [t['title'] for t in tiles]
            self.assertIn('qcstat mine', titles)
            self.assertNotIn('qcstat theirs', titles)
            self.assertNotIn('qcstat their result', json.dumps(main))
            self.assertEqual(main['band']['counts']['total'], len(tiles))
            self.assertEqual(theirs['band']['counts']['total'], 1)
            self.assertEqual(theirs['band']['results_today'], 1)
            self.assertEqual(theirs['latest'][0]['SystemName'], 'qcstat theirs')
            # counts and rows come from the one classifier
            self.assertEqual(sum(main['band']['counts'][k] for k in ('running', 'idle', 'attention', 'offline')), main['band']['counts']['total'])
            tile = [t for t in tiles if t['title'] == 'qcstat mine'][0]
            self.assertEqual((tile['status']['state'], tile['schedule']), ('running', {'id': sched, 'name': 'qcstat sched'}))
            # the one-schedule note is checked on an account of its own: AID is shared with every other test, and their running systems make it "3 schedules"
            user = 'qcnote' + uuid.uuid4().hex[:6]
            new_account(user)
            note_aid = sql("SELECT AccountID FROM phoromatic_users WHERE UserName='%s'" % user)[0]['AccountID']
            note_sid, note_sched = 'QCN' + uuid.uuid4().hex[:8].upper(), 940000 + uuid.uuid4().int % 50000
            self.assertEqual(sql_exec("INSERT INTO phoromatic_schedules (AccountID, ScheduleID, Title, Description, State, ActiveOn, RunAt, RunTargetSystems, RunTargetGroups, RunPriority, LastModifiedBy) VALUES ('%s', %d, 'qcstat sched', 'qc', 1, '0,1,2,3,4,5,6', '00.00', '%s', '', 100, 'qc')" % (note_aid, note_sched, note_sid)), 'ok')
            self.assertEqual(sql_exec("INSERT INTO phoromatic_systems (AccountID, SystemID, Title, State, CurrentTask, CurrentProcessSchedule, LastCommunication) VALUES ('%s', '%s', 'qcstat note', 1, 'Running Benchmarks For: qc', %d, datetime('now'))" % (note_aid, note_sid, note_sched)), 'ok')
            noted = srv_php('echo json_encode(phoromatic_status::main($in[0]));', [note_aid])
            self.assertEqual(noted['notes']['running'], 'qcstat sched', 'all running systems share one schedule')
            row = [s for s in main['schedules'] if s['id'] == sched][0]
            self.assertEqual((row['state'], row['label']), ('running', 'Running'))
        finally:
            drop_schedule(sched)
            sql_exec("DELETE FROM phoromatic_systems WHERE SystemID IN ('%s', '%s')" % (sid, other))
            sql_exec("DELETE FROM phoromatic_results WHERE AccountID='%s'" % OTHER_AID)
            if note_aid:
                sql_exec("DELETE FROM phoromatic_systems WHERE AccountID='%s'" % note_aid)
                sql_exec("DELETE FROM phoromatic_schedules WHERE AccountID='%s'" % note_aid)

    def test_results_today_is_a_count_and_the_latest_five_are_newest_first(self):
        base = "INSERT INTO phoromatic_results (AccountID, UploadID, ScheduleID, Trigger, UploadTime, Title, SystemID, PPRID) VALUES ('%s', %d, 0, 't', %s, 'qcstat r%d', 'X', 'QCPPR%d')"
        try:
            for i in range(7):
                self.assertEqual(sql_exec(base % (OTHER_AID, 900 + i, "datetime('now', 'localtime', '-%d seconds')" % (i * 5), i, i)), 'ok')
            self.assertEqual(sql_exec(base % (OTHER_AID, 950, "datetime('now', 'localtime', '-3 days')", 50, 50)), 'ok')
            got = srv_php('echo json_encode(array(phoromatic_status::results_today($in[0]), phoromatic_status::latest_results($in[0]), phoromatic_status::last_upload_age($in[0])));', [OTHER_AID])
            self.assertEqual(got[0], 7, 'the result from three days ago is not today')
            self.assertEqual([r['Title'] for r in got[1]], ['qcstat r%d' % i for i in range(5)])
            self.assertLess(got[2], 120)
        finally:
            sql_exec("DELETE FROM phoromatic_results WHERE AccountID='%s'" % OTHER_AID)


if __name__ == '__main__':
    unittest.main()
