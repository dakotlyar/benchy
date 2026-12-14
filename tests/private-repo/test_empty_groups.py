"""A schedule or ticket with no target groups reaches only the systems it names. An empty group list splits to [''], and the '##' that was
searched for is in the Groups of every system that has two or more (field bug, EC-P7).

Run through tests/private-repo/run.sh (part of http/all).
"""
import json
import unittest
import uuid

from bench_helpers import drop_schedule, new_system, schedule, start
from test_benches_issue import srv_php
from test_private_repo_http import AID, sql
from test_private_repo_tokens import sql_exec
from test_private_repo_web import WebBase
from v2_helpers import allow_http, drop_native_schedule, enroll, get_job, native_schedule

GROUPS = {'named': '', 'none': '', 'one': '#qg1#', 'two': '#qg1##qg2#'}


def setUpModule():
    allow_http(True)


def tearDownModule():
    allow_http(False)


class TestEmptyTargetGroups(WebBase):
    def setUp(self):
        # only this test's schedules and tickets: another file's leftover must not hand these systems work
        for table in ('phoromatic_schedules', 'phoromatic_benchmark_tickets'):
            ids = 'ScheduleID' if table.endswith('schedules') else 'TicketID'
            on = [str(r[ids]) for r in sql("SELECT %s FROM %s WHERE AccountID='%s' AND State=1" % (ids, table, AID))]
            if on:
                where = "AccountID='%s' AND %s IN (%s)" % (AID, ids, ','.join(on))
                sql_exec('UPDATE %s SET State=0 WHERE %s' % (table, where))
                self.addCleanup(sql_exec, 'UPDATE %s SET State=1 WHERE %s' % (table, where))

    def fleet(self):
        fleet = {}
        for name, groups in GROUPS.items():
            msi, sid = new_system()
            sql_exec("UPDATE phoromatic_systems SET Groups='%s' WHERE SystemID='%s'" % (groups, sid))
            fleet[name] = (msi, sid)
        return fleet

    def reached(self, fleet, sched, ticket):
        """Per system: does the issue path, the ticket path, its page's schedule list and its next wake count this work"""
        out = {}
        for name, (_, sid) in fleet.items():
            code = ("$a = '%s'; $y = '%s'; $r = phoromatic_server::$db->querySingle(\"SELECT * FROM phoromatic_systems WHERE SystemID = '$y'\", true);"
                    "$s = phoromatic_server::system_check_for_open_schedule_run($a, $y, 0, $r); $t = phoromatic_server::system_check_for_open_benchmark_ticket($a, $y, $r);"
                    "$l = array_map(function($x) { return (int)$x['ScheduleID']; }, phoromatic_server::schedules_that_run_on_system($a, $y));"
                    "echo json_encode(array($s ? (int)$s['ScheduleID'] : 0, $t ? (int)$t['TicketID'] : 0, in_array(%d, $l), phoromatic_server::time_to_next_scheduled_job($a, $y) !== false));") % (AID, sid, sched)
            issued, ticketed, listed, wakes = json.loads(srv_php(code))
            out[name] = (issued == sched, ticketed == ticket, listed, wakes)
        return out

    def work(self, fleet, groups):
        sid = fleet['named'][1]
        sched = schedule(sid)
        self.addCleanup(drop_schedule, sched)
        ticket = 100000 + uuid.uuid4().int % 800000
        sql_exec("INSERT INTO phoromatic_benchmark_tickets (AccountID, TicketID, TicketIssueTime, Title, State, SuiteToRun, RunTargetSystems, RunTargetGroups) VALUES ('%s', %d, strftime('%%s','now') - 60, 'qc groups', 1, 'pts/cpu', '%s', '%s')" % (AID, ticket, sid, groups))
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_benchmark_tickets WHERE AccountID='%s' AND TicketID=%d" % (AID, ticket))
        sql_exec("UPDATE phoromatic_schedules SET RunTargetGroups='%s' WHERE AccountID='%s' AND ScheduleID=%d" % (groups, AID, sched))
        return sched, ticket

    def test_no_groups_reaches_only_the_named_systems(self):
        fleet = self.fleet()
        sched, ticket = self.work(fleet, '')
        got = self.reached(fleet, sched, ticket)
        self.assertEqual(got['named'], (True, True, True, True))
        for name in ('none', 'one', 'two'):
            self.assertEqual(got[name], (False, False, False, False), name)

    def test_groups_still_reach_every_member(self):
        fleet = self.fleet()
        sched, ticket = self.work(fleet, 'qg2,qg1')
        got = self.reached(fleet, sched, ticket)
        for name in ('named', 'one', 'two'):
            self.assertEqual(got[name], (True, True, True, True), name)
        self.assertEqual(got['none'], (False, False, False, False))

    def test_a_new_group_name_cannot_hold_a_comma(self):
        msi, sid = new_system()
        name = 'qc%sa' % uuid.uuid4().hex[:5]
        made = lambda n: sql("SELECT COUNT(*) AS n FROM phoromatic_groups WHERE AccountID='%s' AND GroupName='%s'" % (AID, n))[0]['n']
        groups = lambda: sql("SELECT Groups FROM phoromatic_systems WHERE SystemID='%s'" % sid)[0]['Groups']
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_groups WHERE AccountID='%s' AND GroupName LIKE '%s%%'" % (AID, name))
        post = lambda n: self.admin.post('/?systems', {'new_group': n, 'token_submit': self.admin.token('/?systems'), 'systems_for_group[]': sid})[2]
        self.assertIn('cannot contain a comma', post(name + ',other'))
        self.assertEqual((made(name + ',other'), made(name + 'other'), groups() or ''), (0, 0, ''), 'nothing made, nothing renamed, the system not moved')
        post(name)
        self.assertEqual((made(name), groups()), (1, '#%s#' % name))

    def test_a_real_check_in_and_a_native_poll(self):
        fleet = self.fleet()
        sched = schedule(fleet['named'][1])
        self.addCleanup(drop_schedule, sched)
        self.assertNotEqual(start(fleet['two'][0]).get('task'), 'benchmark', 'a PHP client in two groups is not named')
        self.assertEqual(start(fleet['named'][0]).get('task'), 'benchmark')
        agents = {}
        for name, seed in (('named', 'a'), ('two', 'b')):
            token, reply = enroll(machine_seed=seed, hostname='qc-eg-%s' % name)
            sid = reply['system']['id']
            sql_exec("UPDATE phoromatic_systems SET State=1, Groups='%s' WHERE SystemID='%s'" % (GROUPS[name], sid))
            agents[name] = (token, sid, seed)
            self.addCleanup(sql_exec, "DELETE FROM phoromatic_v2_jobs WHERE SystemID='%s'" % sid)
        native = native_schedule(agents['named'][1])
        self.addCleanup(drop_native_schedule, native)
        token, _, seed = agents['two']
        self.assertIsNone(get_job(token, seed=seed)[0], 'a native agent in two groups is not named')
        token, _, seed = agents['named']
        self.assertIsNotNone(get_job(token, seed=seed)[0])


if __name__ == '__main__':
    unittest.main()
