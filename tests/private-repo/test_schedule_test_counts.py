"""A schedule's test count on the schedules list and page is its PHP tests plus its native tests and native suites. Run through tests/private-repo/run.sh (part of http/all).

  * native tests only, a native suite only, PHP only, both: "N tests", a next run, no "No tests yet"
  * no tests at all: "0 tests" and "No tests yet", no next run
  * a native-only schedule keeps "Last run failed on N of M" beside "Next at" (or "Scheduled")
  * the schedule's own page shows a next run for a native-only schedule
"""
import re
import time
import unittest

from bench_helpers import drop_schedule, new_system, schedule
from test_private_repo_http import AID, sql
from test_private_repo_tokens import sql_exec
from test_private_repo_web import WebBase
from v2_helpers import drop_native_schedule, native_schedule


def stamp(seconds_ago=0):
    return time.strftime('%Y-%m-%d %H:%M:%S', time.localtime(time.time() - seconds_ago))


class TestScheduleTestCounts(WebBase):
    def setUp(self):
        self.msi, self.sid = new_system()
        self.made = []

    def tearDown(self):
        for sched in self.made:
            drop_native_schedule(sched)
            drop_schedule(sched)

    def native(self, tests=(('benchy/stream', {}),)):
        sched = native_schedule(self.sid, tests=tests)
        self.made.append(sched)
        return sched

    def add_suite(self, sched, pos=5):
        self.assertEqual(sql_exec("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, AddedOn, AddedBy, Kind) "
                                  "VALUES ('%s', %d, %d, 'suite:1', '{}', 'now', 'qc', 'suite')" % (AID, sched, pos)), 'ok')

    def row(self, sched):
        listing = self.admin.get('/?schedules')[2]
        return listing.split('?schedules/%d"' % sched, 1)[1].split('</tr>', 1)[0]

    def next_run_cell(self, row):
        # the last cell of the row is the Next run column
        return row.rsplit('<td>', 1)[1]

    def assert_runs(self, sched, count):
        row = self.row(sched)
        self.assertIn('%d test' % count, row)
        self.assertNotIn('No tests yet', row)
        self.assertRegex(row, r'(Next at|Scheduled)')
        self.assertNotIn('&mdash;', self.next_run_cell(row))

    def test_native_tests_only(self):
        sched = self.native(tests=(('benchy/stream', {}), ('benchy/c-ray', {})))
        self.assert_runs(sched, 2)
        page = self.admin.get('/?schedules/%d' % sched)[2]
        dd = page.split('<dt>Next run</dt><dd>', 1)[1].split('</dd>', 1)[0]
        self.assertNotIn('&mdash;', dd, 'the schedule page has a next run too')

    def test_a_native_suite_only(self):
        sched = self.native(tests=())
        self.add_suite(sched, 0)
        self.assert_runs(sched, 1)

    def test_php_only(self):
        sched = schedule(self.sid)
        self.made.append(sched)
        self.assert_runs(sched, 1)

    def test_php_and_native_together(self):
        sched = schedule(self.sid)
        self.made.append(sched)
        self.assertEqual(sql_exec("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, AddedOn, AddedBy) "
                                  "VALUES ('%s', %d, 0, 'benchy/stream', '{}', 'now', 'qc')" % (AID, sched)), 'ok')
        self.add_suite(sched)
        self.assert_runs(sched, 3)

    def test_no_tests_at_all(self):
        sched = self.native(tests=())
        row = self.row(sched)
        self.assertIn('0 tests', row)
        self.assertIn('No tests yet', row)
        self.assertNotRegex(row, r'(Next at|Scheduled)')
        self.assertIn('&mdash;', self.next_run_cell(row) if '<td>' in row else row)

    def test_a_native_only_schedule_keeps_last_run_failed_beside_next_run(self):
        msi2, sid2 = new_system()
        sched = self.native()
        sql_exec("UPDATE phoromatic_schedules SET RunTargetSystems='%s,%s' WHERE AccountID='%s' AND ScheduleID=%d" % (self.sid, sid2, AID, sched))
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_v2_jobs WHERE Title='qc count fail'")
        self.assertEqual(sql_exec("INSERT INTO phoromatic_v2_jobs (AccountID, SystemID, Kind, ScheduleID, Trigger, Title, PayloadJSON, State, EndStatus, EndReason, UploadID, IssuedOn, EndedOn) "
                                  "VALUES ('%s', '%s', 'schedule', %d, 'qc trigger', 'qc count fail', '{}', 'ended', 'failed', 'qc reason', NULL, '%s', '%s')"
                                  % (AID, self.sid, sched, stamp(60), stamp())), 'ok')
        row = self.row(sched)
        self.assertNotIn('No tests yet', row)
        m = re.search(r'(Next at|Scheduled)', row)
        self.assertTrue(m, row)
        self.assertLess(m.start(), row.index('Last run failed on 1 of 2'), 'the next run comes first, the failure beside it')


if __name__ == '__main__':
    unittest.main()
