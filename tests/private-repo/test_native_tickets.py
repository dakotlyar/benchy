"""R1b: native benchmark tickets. A ticket is a phoromatic_benchmark_tickets row backed by a schedule of its own (no days, TicketID set); Run,
Repeat and a bench rerun are trigger rows, so the v2 poll, the result upload and the holds work as they do for Run Now.

Run through tests/private-repo/run.sh (part of http/all).
"""
import json
import time
import unittest
import uuid

from bench_helpers import absent_id, act, make_bench, new_system, open_session, req
from test_benches_issue import srv_php
from test_native_pages import post, tok
from test_private_repo_http import AID, sql
from test_private_repo_tokens import sql_exec
from test_private_repo_web import WebBase
from v2_helpers import allow_http, call, enroll, fixture_result, get_job, hello_body, new_run_id, server_log_problems, upload_result

FORM = '/?benchmark'
ELEVATED = 'qc/elevated'


def setUpModule():
    allow_http(True)


def tearDownModule():
    allow_http(False)
    problems = server_log_problems()
    assert not problems, 'PHP complained while serving the v2 API: %s' % problems


def rows(table, where):
    return sql("SELECT * FROM %s WHERE AccountID='%s' AND %s" % (table, AID, where))


class Base(WebBase):
    def setUp(self):
        self.made = []
        self.addCleanup(self.drop)

    def drop(self):
        for t in self.made:
            sched = [r['ScheduleID'] for r in rows('phoromatic_schedules', 'TicketID=%d' % t)]
            for s in sched:
                for table in ('phoromatic_schedules', 'phoromatic_schedules_native_tests', 'phoromatic_schedules_triggers', 'phoromatic_v2_jobs'):
                    sql_exec("DELETE FROM %s WHERE AccountID='%s' AND ScheduleID=%d" % (table, AID, s))
            sql_exec("DELETE FROM phoromatic_benchmark_tickets WHERE AccountID='%s' AND TicketID=%d" % (AID, t))
        sql_exec("DELETE FROM phoromatic_system_catalogue WHERE AccountID='%s'" % AID)

    def agent(self, seed='a'):
        token, reply = enroll(machine_seed=seed, hostname='qc-ticket-' + seed)
        items = [{'test': {'ref': 'benchy/stream', 'version': '1.0.0'}, 'title': 'STREAM', 'description': None, 'category': None, 'options': []},
                 {'test': {'ref': ELEVATED, 'version': '1.0.0'}, 'title': 'Elevated', 'description': None, 'category': None, 'options': [], 'admin': {'elevated_run': True, 'machine_install': False}}]
        status, body, _ = call('/api/v2/agent/hello', hello_body(seed, catalogue=items), token=token)
        self.assertEqual(status, 200, body)
        return token, reply['system']['id']

    def end_job(self, token, job_id, run):
        return call('/api/v2/jobs/%d/end' % job_id, {'status': 'ok', 'reason': None, 'run': run}, token=token)[0]

    def create(self, browser=None, **fields):
        browser = browser or self.admin
        title = 'qc ticket ' + uuid.uuid4().hex[:8]
        data = {'ticket_engine': 'native', 'benchmark_title': title, 'benchmark_description': 'r1b', 'native_suite': ''}
        data.update(fields)
        body = post(browser, FORM, data, token=tok(browser, '/?systems'))
        found = rows('phoromatic_benchmark_tickets', "Title='%s'" % title)
        if found:
            self.made.append(found[0]['TicketID'])
        return (found[0] if found else None), body, title

    def counts(self):
        return tuple(sql("SELECT COUNT(*) AS n FROM %s WHERE AccountID='%s'" % (t, AID))[0]['n'] for t in
                     ('phoromatic_benchmark_tickets', 'phoromatic_schedules', 'phoromatic_schedules_native_tests', 'phoromatic_schedules_triggers'))

    def next_second(self):
        # a trigger is named down to the second (phoromatic_tickets::trigger_name), so a Repeat in the second of the ticket's creation or of an
        # earlier Repeat gets the same name and counts as already run. A real run takes longer than a second; the fake one here does not.
        time.sleep(1.05 - time.time() % 1)

    def action(self, ticket, what, browser=None):
        browser = browser or self.admin
        return post(browser, '/?benchmark/%d' % ticket['TicketID'], {'ticket_action': what}, token=tok(browser, '/?systems'))


class TestTickets(Base):
    def test_the_ticket_page_shows_a_long_failure_reason_whole_and_outside_the_pill(self):
        token, sid = self.agent('b')
        ticket, _, title = self.create(**{'run_on_systems[]': [sid], 'native_tests[]': ['benchy/stream']})
        trigger = rows('phoromatic_schedules_triggers', 'ScheduleID=%d' % ticket['ScheduleID'])[0]['Trigger']
        tail = 'libpcre2-dev'
        reason = ('needs the command make (install ' + ' '.join('qcpackage%d' % i for i in range(22)) + ' ')[:292 - len(tail)] + tail
        now = time.strftime('%Y-%m-%d %H:%M:%S')
        self.assertEqual(sql_exec("INSERT INTO phoromatic_v2_jobs (AccountID, SystemID, Kind, ScheduleID, Trigger, Title, PayloadJSON, State, EndStatus, EndReason, UploadID, IssuedOn, EndedOn) "
                                  "VALUES ('%s', '%s', 'schedule', %d, '%s', 'qc', '{}', 'ended', 'failed', '%s', NULL, '%s', '%s')" % (AID, sid, ticket['ScheduleID'], trigger.replace("'", "''"), reason, now, now)), 'ok')
        page = self.admin.get('/?benchmark/%d' % ticket['TicketID'])[2]
        self.assertIn('Ended: failed</span><span class="bx-ended__why">' + reason + '</span>', page)
        self.assertNotIn('(' + reason + ')', page)

    def test_create_run_result_end_repeat_remove(self):
        token, sid = self.agent()
        self.assertIn('name="ticket_engine" value="native"', self.admin.get(FORM)[2])
        ticket, _, title = self.create(**{'run_on_systems[]': [sid], 'native_tests[]': ['benchy/stream']})
        self.assertEqual((ticket['Engine'], ticket['State']), ('native', 1))
        backing = rows('phoromatic_schedules', 'ScheduleID=%d' % ticket['ScheduleID'])[0]
        self.assertEqual((backing['TicketID'], backing['ActiveOn'], backing['PublicKey']), (ticket['TicketID'], '', None))

        # a PHP client that polls for the same system is handed no native ticket
        msi, pts = new_system()
        sql_exec("UPDATE phoromatic_benchmark_tickets SET RunTargetSystems='%s,%s' WHERE TicketID=%d" % (sid, pts, ticket['TicketID']))
        sql_exec("UPDATE phoromatic_benchmark_tickets SET TicketIssueTime=TicketIssueTime-60 WHERE TicketID=%d" % ticket['TicketID'])
        for_php = lambda: srv_php('$s = array("SystemID" => "%s", "Groups" => ""); $t = phoromatic_server::system_check_for_open_benchmark_ticket("%s", "%s", $s); echo $t ? "T:" . $t["Title"] : "none";' % (pts, AID, pts))
        self.assertEqual(for_php(), 'none')
        sql_exec("UPDATE phoromatic_benchmark_tickets SET Engine=NULL WHERE TicketID=%d" % ticket['TicketID'])
        self.assertEqual(for_php(), 'T:' + title, 'the same row as a PHP ticket is found, so it is the engine that hides it')
        sql_exec("UPDATE phoromatic_benchmark_tickets SET Engine='native' WHERE TicketID=%d" % ticket['TicketID'])
        req(msi, 'start')

        job, _ = get_job(token)
        self.assertIsNotNone(job, 'the ticket is issued')
        self.assertEqual((job['kind'], [t['ref'] for t in job['tests']]), ('schedule', ['benchy/stream']))
        self.assertEqual(rows('phoromatic_v2_jobs', 'JobID=%d' % job['id'])[0]['TicketID'], ticket['TicketID'])
        page = self.admin.get('/?benchmark/%d' % ticket['TicketID'])[2]
        self.assertIn('Issued', page)
        run = new_run_id()
        status, body, _ = upload_result(token, job['id'], fixture_result('stream-ok', run))
        self.assertEqual(status, 200, body)
        self.assertEqual(self.end_job(token, job['id'], run), 200)
        results = rows('phoromatic_results', 'BenchmarkTicketID=%d' % ticket['TicketID'])
        self.assertEqual(len(results), 1)
        page = self.admin.get('/?benchmark/%d' % ticket['TicketID'])[2]
        self.assertIn('Done', page)
        self.assertIn(results[0]['PPRID'], page)
        self.assertIsNone(get_job(token)[0], 'it runs once')

        self.next_second()
        self.action(ticket, 'repeat')
        again, _ = get_job(token)
        self.assertIsNotNone(again, 'Repeat issues it to a system that already ran it')
        self.assertNotEqual(again['id'], job['id'])
        run = new_run_id()
        upload_result(token, again['id'], fixture_result('stream-ok', run))
        self.end_job(token, again['id'], run)

        self.next_second()
        self.action(ticket, 'repeat')
        self.action(ticket, 'disable')
        self.assertEqual(rows('phoromatic_benchmark_tickets', 'TicketID=%d' % ticket['TicketID'])[0]['State'], 0)
        self.assertIsNone(get_job(token)[0], 'an ended ticket issues nothing')

        kept = len(rows('phoromatic_results', 'BenchmarkTicketID=%d' % ticket['TicketID']))
        self.action(ticket, 'remove')
        for table in ('phoromatic_schedules', 'phoromatic_schedules_native_tests', 'phoromatic_schedules_triggers'):
            self.assertEqual(rows(table, 'ScheduleID=%d' % ticket['ScheduleID']), [], table)
        self.assertEqual(rows('phoromatic_benchmark_tickets', 'TicketID=%d' % ticket['TicketID']), [])
        self.assertEqual(len(rows('phoromatic_results', 'BenchmarkTicketID=%d' % ticket['TicketID'])), kept)
        # the next ticket takes neither id again: the removed one's results keep them
        new, _, _ = self.create(**{'run_on_systems[]': [sid], 'native_tests[]': ['benchy/stream']})
        self.assertGreater(new['TicketID'], ticket['TicketID'])
        self.assertGreater(new['ScheduleID'], ticket['ScheduleID'])

    def test_k4_a_title_with_control_and_invisible_characters_is_stored_shown_and_issued_clean(self):
        # A right-to-left override or a zero-width character in a title can't reorder or hide what is read next to it
        token, sid = self.agent('ca')
        uid = uuid.uuid4().hex[:8]
        hostile = 'qc k4 %s \u202Egnp.exe\u202C\u200B ok\u2028x' % uid
        clean = 'qc k4 %s gnp.exe ok x' % uid
        body = post(self.admin, FORM, {'ticket_engine': 'native', 'benchmark_title': hostile, 'benchmark_description': 'k4', 'native_suite': '',
                                       'run_on_systems[]': [sid], 'native_tests[]': ['benchy/stream']}, token=tok(self.admin, '/?systems'))
        found = rows('phoromatic_benchmark_tickets', "Title LIKE 'qc k4 %s%%'" % uid)
        self.assertEqual(len(found), 1, body[:300])
        self.made.append(found[0]['TicketID'])
        self.assertEqual(found[0]['Title'], clean, 'stored clean')
        for url in ('/?benchmark/%d' % found[0]['TicketID'], '/?benchmark/all', '/?schedules'):
            page = self.admin.get(url)[2]
            for bad in ('\u202e', '\u202c', '\u200b', '\u2028'):
                self.assertNotIn(bad, page, url)
        # an old row that still holds them (nothing rewrites existing rows) is shown clean
        sql_exec("UPDATE phoromatic_benchmark_tickets SET Title='%s' WHERE TicketID=%d" % (hostile.replace("'", "''"), found[0]['TicketID']))
        sql_exec("UPDATE phoromatic_schedules SET Title='%s' WHERE ScheduleID=%d" % (hostile.replace("'", "''"), found[0]['ScheduleID']))
        for url in ('/?benchmark/%d' % found[0]['TicketID'], '/?benchmark/all'):
            page = self.admin.get(url)[2]
            self.assertIn(clean, page, url)
            for bad in ('\u202e', '\u202c', '\u200b', '\u2028'):
                self.assertNotIn(bad, page, url)
        sql_exec("UPDATE phoromatic_benchmark_tickets SET TicketIssueTime=TicketIssueTime-60 WHERE TicketID=%d" % found[0]['TicketID'])
        job, reply = get_job(token, seed='ca')
        self.assertIsNotNone(job, reply)
        self.assertTrue(job['title'].startswith(clean + ' - '), job['title'])
        self.assertFalse(set(job['title']) & set('\u202e\u202c\u200b\u2028'))

    def test_k4_a_test_title_an_agent_reports_is_shown_clean_on_the_tests_page(self):
        token, _ = enroll(machine_seed='cb', hostname='qc-k4-tests')
        items = [{'test': {'ref': 'qc/k4-title', 'version': '1.0.0'}, 'title': 'K4 Pass\u202EMark\u200B Pro \u00e9\u4e2d', 'description': 'd\u202Ee\u200Bsc', 'category': None, 'options': []}]
        status, body, _ = call('/api/v2/agent/hello', hello_body('cb', catalogue=items), token=token)
        self.assertEqual(status, 200, body)
        for url in ('/?tests', '/?tests/qc/k4-title'):
            page = self.admin.get(url)[2]
            self.assertIn('K4 PassMark Pro \u00e9\u4e2d', page, url)
            for bad in ('\u202e', '\u200b'):
                self.assertNotIn(bad, page, url)

    def test_a_ticket_from_before_the_upgrade_lists_ends_repeats_and_goes(self):
        tid = 3000000 + int(uuid.uuid4().int % 100000)
        title = 'qc old ticket %d' % tid
        self.made.append(tid)
        # as the step leaves an existing row: no engine, no schedule
        self.assertEqual(sql_exec("INSERT INTO phoromatic_benchmark_tickets (AccountID, TicketID, TicketIssueTime, Title, ResultIdentifier, SuiteToRun, Description, State, LastModifiedBy, LastModifiedOn, RunTargetGroups, RunTargetSystems) VALUES ('%s', %d, 1700000000, '%s', 'qc', 'pts/cpu', '', 1, 'qc', '2026-01-01 00:00:00', '', '')" % (AID, tid, title)), 'ok')
        row = lambda: rows('phoromatic_benchmark_tickets', 'TicketID=%d' % tid)
        ticket = row()[0]
        self.assertEqual((ticket['Engine'], ticket['ScheduleID']), (None, None))
        self.assertIn(title, self.admin.get('/?benchmark/all')[2])
        self.assertIn('Classic (PHP)', self.admin.get('/?benchmark/%d' % tid)[2])
        self.action(ticket, 'disable')
        self.assertEqual(row()[0]['State'], 0)
        self.action(ticket, 'repeat')
        self.assertEqual(row()[0]['State'], 1)
        self.assertGreater(int(row()[0]['TicketIssueTime']), 1700000000)
        self.action(ticket, 'remove')
        self.assertEqual(row(), [])

    def test_the_backing_schedule_is_in_no_list_and_no_editor_changes_it(self):
        token, sid = self.agent()
        ticket, _, title = self.create(**{'run_on_systems[]': [sid], 'native_tests[]': ['benchy/stream']})
        s = ticket['ScheduleID']
        for page in ('/?schedules', '/?systems/%s' % sid, '/?search', '/?main', '/?tracker', '/?sched'):
            self.assertNotIn('?schedules/%d' % s, self.admin.get(page)[2], page)
        state = lambda: (rows('phoromatic_schedules', 'ScheduleID=%d' % s), rows('phoromatic_schedules_native_tests', 'ScheduleID=%d' % s), rows('phoromatic_schedules_triggers', 'ScheduleID=%d' % s))
        before = state()
        path = '/?schedules/%d' % s
        for fields in ({'do_manual_test_run': '1'}, {'schedule_action': 'deactivate'}, {'skip_current_ticket': sid}, {'suite_add': 'pts/cpu'}, {'add_to_schedule_select_test': 'pts/c-ray-2.0.0'},
                       {'native_test_add': 'benchy/stream'}, {'native_test_remove': 'benchy/stream'}, {'native_test_switch': 'benchy/stream', 'native_test_version': '1.0.0'}):
            body = post(self.admin, path, fields, token=tok(self.admin, '/?systems'))
            self.assertIn('This belongs to benchmark ticket', body, fields)
        edit = {'schedule_title': 'changed', 'schedule_description': 'x', 'week_day_1': '1', 'schedule_hour': '1', 'schedule_minute': '0', 'run_on_systems[]': [sid], 'run_priority': '100'}
        self.assertIn('This belongs to benchmark ticket', post(self.admin, '/?sched/%d' % s, edit, token=tok(self.admin, '/?systems')))
        self.assertIn('This belongs to benchmark ticket', self.admin.get('/?sched/%d' % s)[2])
        self.assertEqual(state(), before)
        self.admin.get('/event.php?type=trigger&user=%s&public_key=&trigger=qc' % AID)
        self.assertEqual(state(), before)

    def test_an_administrator_test_needs_level_one_and_is_audited(self):
        token, sid = self.agent()
        audits = lambda: len(sql("SELECT AuditID FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='admin_schedule_changed'" % AID))
        low = self.as_user(2)
        before, n = self.counts(), audits()
        ticket, body, _ = self.create(low, **{'run_on_systems[]': [sid], 'native_tests[]': [ELEVATED]})
        self.assertIsNone(ticket)
        self.assertEqual((self.counts(), audits()), (before, n), 'nothing written')
        ticket, _, _ = self.create(**{'run_on_systems[]': [sid], 'native_tests[]': [ELEVATED]})
        self.assertIsNotNone(ticket)
        self.assertEqual(audits(), n + 1)
        triggers = len(rows('phoromatic_schedules_triggers', 'ScheduleID=%d' % ticket['ScheduleID']))
        self.assertIn('administrator', self.action(ticket, 'repeat', low))
        self.assertEqual(len(rows('phoromatic_schedules_triggers', 'ScheduleID=%d' % ticket['ScheduleID'])), triggers)

    def test_create_refuses_what_is_not_this_accounts(self):
        token, sid = self.agent()
        before = self.counts()
        for fields in ({'run_on_systems[]': ['NOTMINE'], 'native_tests[]': ['benchy/stream']},
                       {'run_on_systems[]': [sid], 'native_tests[]': ['benchy/not-offered']},
                       {'run_on_systems[]': [sid], 'native_suite': str(absent_id('phoromatic_native_suites', 'SuiteID'))},
                       {'run_on_groups[]': ['no-such-group'], 'native_tests[]': ['benchy/stream']},
                       {'native_tests[]': ['benchy/stream']},
                       {'run_on_systems[]': [sid]}):
            ticket, body, _ = self.create(**fields)
            self.assertIsNone(ticket, fields)
            self.assertIn('Nothing was created.', body, fields)
        self.assertEqual(self.counts(), before)

    def test_a_clashing_insert_rolls_the_whole_create_back(self):
        token, sid = self.agent()
        ticket, _, _ = self.create(**{'run_on_systems[]': [sid], 'native_tests[]': ['benchy/stream']})
        before = (self.counts(), rows('phoromatic_schedules', 'ScheduleID=%d' % ticket['ScheduleID']))
        # the last insert is ignored, as ON CONFLICT IGNORE would on a clash
        sql_exec("CREATE TRIGGER qc_clash BEFORE INSERT ON phoromatic_schedules_triggers BEGIN SELECT RAISE(IGNORE); END")
        self.addCleanup(sql_exec, 'DROP TRIGGER IF EXISTS qc_clash')
        again, body, _ = self.create(**{'run_on_systems[]': [sid], 'native_tests[]': ['benchy/stream']})
        self.assertIsNone(again)
        self.assertIn('Nothing was created.', body)
        self.assertEqual((self.counts(), rows('phoromatic_schedules', 'ScheduleID=%d' % ticket['ScheduleID'])), before)

    def test_a_suite_in_a_ticket_is_in_use_and_a_regroup_still_sees_the_ticket(self):
        token, sid = self.agent()
        suite = 40000 + int(uuid.uuid4().int % 1000)
        title = 'qcsuite' + uuid.uuid4().hex[:6]
        self.assertEqual(sql_exec("INSERT INTO phoromatic_native_suites (AccountID, SuiteID, Title, Description, Revision, CreatedOn, CreatedBy) VALUES ('%s', %d, '%s', '', 1, 'now', 'qc')" % (AID, suite, title)), 'ok')
        sql_exec("INSERT INTO phoromatic_native_suite_members (AccountID, SuiteID, Position, Ref, OptionsJSON) VALUES ('%s', %d, 0, '%s', '{}')" % (AID, suite, ELEVATED))
        for t in ('phoromatic_native_suites', 'phoromatic_native_suite_members'):
            self.addCleanup(sql_exec, "DELETE FROM %s WHERE AccountID='%s' AND SuiteID=%d" % (t, AID, suite))
        ticket, _, _ = self.create(**{'run_on_systems[]': [sid], 'native_suite': str(suite)})
        self.assertIsNotNone(ticket)
        used = srv_php('echo json_encode(phoromatic_native_suites::used_by("%s", %d));' % (AID, suite))
        self.assertIn('ticket \\"%s\\"' % ticket['Title'], used)


        # moving another system into an administrator ticket's group is still an account administrator's change
        group = 'qcgrp' + uuid.uuid4().hex[:5]
        sql_exec("INSERT INTO phoromatic_groups (AccountID, GroupName) VALUES ('%s', '%s')" % (AID, group))
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_groups WHERE AccountID='%s' AND GroupName='%s'" % (AID, group))
        sql_exec("UPDATE phoromatic_schedules SET RunTargetGroups='%s' WHERE ScheduleID=%d" % (group, ticket['ScheduleID']))
        msi, other = new_system()
        reached = srv_php('echo json_encode(phoromatic_catalog_sched::regroup("%s", "%s", "", "#%s#")["schedules"]);' % (AID, other, group))
        self.assertIn(ticket['Title'], reached)

    def test_a_bench_rerun_aims_a_trigger_at_that_member_only(self):
        token, sid = self.agent()
        msi, member, bench, session = make_bench(self.admin)
        sql_exec("UPDATE phoromatic_systems SET EnginePolicy='native' WHERE SystemID='%s'" % member)
        ticket, _, _ = self.create(**{'run_on_systems[]': [sid, member], 'native_tests[]': [ELEVATED]})
        triggers = lambda: rows('phoromatic_schedules_triggers', "ScheduleID=%d AND SubTarget IS NOT NULL" % ticket['ScheduleID'])
        audits = lambda: len(sql("SELECT AuditID FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='admin_schedule_changed'" % AID))
        path = '/?benches/%d' % bench
        low = self.as_user(2)
        act(low, path, 'ticket_rerun', tok=tok(low, '/?systems'), ticket_id=str(ticket['TicketID']))
        self.assertEqual(triggers(), [])
        n = audits()
        self.assertIn('will run again', act(self.admin, path, 'ticket_rerun', ticket_id=str(ticket['TicketID'])))
        self.assertEqual([t['SubTarget'] for t in triggers()], [member])
        self.assertEqual(audits(), n + 1)
        detail = json.loads(sql("SELECT Detail FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='admin_schedule_changed' ORDER BY AuditID DESC LIMIT 1" % AID)[0]['Detail'])
        self.assertEqual(triggers()[0]['Trigger'], '%s - %s' % (detail['to'], member))
        self.assertEqual(rows('phoromatic_bench_ticket_reruns', 'TicketID=%d' % ticket['TicketID']), [])
        self.assertIn('already requested', act(self.admin, path, 'ticket_rerun', ticket_id=str(ticket['TicketID'])))
        self.assertIn('rerun requested', self.admin.get(path)[2])


if __name__ == '__main__':
    unittest.main()
