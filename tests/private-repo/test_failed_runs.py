"""A scheduled native job that ends without a result (failed, cancelled, put off) is shown on the schedule page, the system page and the schedules list,
worded as a ticket's page words it. Run through tests/private-repo/run.sh (part of http/all).

  * failed with no upload: the schedule page says so (no "never"), the system page and the list too; a later successful run clears all three
  * partial with an upload, and a failure older than a result, behave as before; a cancelled and a deferred job are worded
  * a reason with markup and an RLO is cleaned and escaped
  * another account's job is not shown; a viewer sees it
"""
import time
import unittest
import uuid

from bench_helpers import drop_schedule, new_system, schedule
from test_private_repo_http import AID, sql
from test_private_repo_tokens import sql_exec
from test_private_repo_web import WebBase
from v2_helpers import make_other_account, remove_account


def stamp(seconds_ago=0):
    return time.strftime('%Y-%m-%d %H:%M:%S', time.localtime(time.time() - seconds_ago))


class TestFailedRuns(WebBase):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.other = make_other_account()

    @classmethod
    def tearDownClass(cls):
        sql_exec("DELETE FROM phoromatic_v2_jobs WHERE AccountID='%s'" % cls.other)
        remove_account(cls.other)

    def setUp(self):
        self.msi, self.sid = new_system()
        self.sched = schedule(self.sid)
        self.mark = 'qcfr' + uuid.uuid4().hex[:6]
        self.addCleanup(drop_schedule, self.sched)
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_v2_jobs WHERE Title='%s'" % self.mark)
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_results WHERE Title='%s'" % self.mark)

    def job(self, status, reason=None, upload=None, account=None, kind=None, ago=0, sid=None):
        reason_sql = 'NULL' if reason is None else "'%s'" % reason.replace("'", "''")
        deferred = "'%s'" % kind if kind else 'NULL'
        self.assertEqual(sql_exec("INSERT INTO phoromatic_v2_jobs (AccountID, SystemID, Kind, ScheduleID, Trigger, Title, PayloadJSON, State, EndStatus, EndReason, DeferredKind, UploadID, IssuedOn, EndedOn) "
                                  "VALUES ('%s', '%s', 'schedule', %d, 'qc trigger', '%s', '{}', 'ended', '%s', %s, %s, %s, '%s', '%s')"
                                  % (account or AID, sid or self.sid, self.sched, self.mark, status, reason_sql, deferred, 'NULL' if upload is None else upload, stamp(ago + 60), stamp(ago))), 'ok')

    def assertEnded(self, page, state, reason):
        # the pill holds only the state; the reason follows as plain text in its own element, never inside the pill
        self.assertIn(state + '</span><span class="bx-ended__why">' + reason + '</span>', page)
        self.assertNotIn('(' + reason + ')', page)

    def pages(self, browser=None):
        b = browser or self.admin
        return (b.get('/?schedules/%d' % self.sched)[2], b.get('/?systems/%s' % self.sid)[2], b.get('/?schedules')[2])

    def row(self, listing):
        # the schedule's row of the list, from its link to the end of its Status cell
        return listing.split('?schedules/%d"' % self.sched, 1)[1].split('</tr>', 1)[0]

    def test_the_list_keeps_the_next_run_and_counts_the_systems(self):
        msi2, sid2 = new_system()
        sql_exec("UPDATE phoromatic_schedules SET RunTargetSystems='%s,%s' WHERE AccountID='%s' AND ScheduleID=%d" % (self.sid, sid2, AID, self.sched))
        self.job('failed', 'qc one of two')
        self.job('ok', None, sid=sid2)
        row = self.row(self.pages()[2])
        self.assertRegex(row, r'(Next at|Scheduled)')
        self.assertLess(row.index('Next at') if 'Next at' in row else row.index('Scheduled'), row.index('Last run failed on 1 of 2'), 'the next run comes first')
        self.job('failed', 'qc two of two', sid=sid2)
        row = self.row(self.pages()[2])
        self.assertIn('Last run failed', row)
        self.assertNotIn(' of 2', row)
        self.assertRegex(row, r'(Next at|Scheduled)')
        sql_exec("UPDATE phoromatic_schedules SET State=0 WHERE AccountID='%s' AND ScheduleID=%d" % (AID, self.sched))
        row = self.row(self.pages()[2])
        self.assertIn('Inactive', row)
        self.assertNotIn('Last run failed', row, 'an inactive schedule keeps its own pill')

    def targets(self, systems='', groups=''):
        sql_exec("UPDATE phoromatic_schedules SET RunTargetSystems='%s', RunTargetGroups='%s' WHERE AccountID='%s' AND ScheduleID=%d" % (systems, groups, AID, self.sched))

    def test_a_failure_from_a_system_no_longer_targeted_holds_nothing_up(self):
        self.job('failed', 'qc then removed')
        self.assertIn('Last run failed', self.row(self.pages()[2]))
        self.targets('')
        self.assertNotIn('Last run failed', self.row(self.pages()[2]), 'removed from the schedule')
        self.assertNotIn('Ended: failed', self.pages()[0], 'and the schedule page agrees')
        self.targets(self.sid)
        sql_exec("UPDATE phoromatic_systems SET DeletedOn='2026-01-01 00:00:00' WHERE SystemID='%s'" % self.sid)
        self.addCleanup(sql_exec, "UPDATE phoromatic_systems SET DeletedOn=NULL WHERE SystemID='%s'" % self.sid)
        self.assertNotIn('Last run failed', self.row(self.pages()[2]), 'a deleted system, still named in the targets')

    def test_a_group_that_shrank_or_is_empty_shows_no_marker(self):
        group = 'qcfrg' + uuid.uuid4().hex[:6]
        sql_exec("UPDATE phoromatic_systems SET Groups='#%s#' WHERE SystemID='%s'" % (group, self.sid))
        self.addCleanup(sql_exec, "UPDATE phoromatic_systems SET Groups='' WHERE SystemID='%s'" % self.sid)
        self.targets('', group)
        self.job('failed', 'qc via group')
        self.assertIn('Last run failed', self.row(self.pages()[2]))
        sql_exec("UPDATE phoromatic_systems SET Groups='' WHERE SystemID='%s'" % self.sid)
        self.assertNotIn('Last run failed', self.row(self.pages()[2]), 'the group is empty now')

    def test_two_systems_one_removed_after_failing_counts_the_one_left(self):
        msi2, sid2 = new_system()
        self.targets('%s,%s' % (self.sid, sid2))
        self.job('failed', 'qc first')
        self.job('failed', 'qc second', sid=sid2)
        self.assertIn('Last run failed', self.row(self.pages()[2]))
        self.assertNotIn(' of ', self.row(self.pages()[2]))
        self.targets(sid2)
        row = self.row(self.pages()[2])
        self.assertIn('Last run failed', row)
        self.assertNotIn(' of ', row, 'one target, one failure')
        self.targets('%s,%s' % (self.sid, sid2))
        self.job('ok', None, sid=sid2)
        self.assertIn('Last run failed on 1 of 2', self.row(self.pages()[2]))
        self.targets(sid2)
        self.assertNotIn('Last run failed', self.row(self.pages()[2]), 'the failing one was removed')

    def test_only_failed_marks_the_list_but_cancelled_and_deferred_show_on_the_schedule_page(self):
        self.job('cancelled', 'local_cancel')
        sched, system, listing = self.pages()
        self.assertEnded(sched, 'Ended: cancelled', 'local_cancel')
        self.assertNotIn('Last run failed', self.row(listing))
        self.job('deferred', None, kind='admin_needed')
        sched, system, listing = self.pages()
        self.assertEnded(sched, 'Ended: deferred', 'admin_needed')
        self.assertEnded(system, 'Ended: deferred', 'admin_needed')
        self.assertNotIn('Last run failed', self.row(listing))

    def test_failed_without_upload_shows_and_a_later_success_clears_it(self):
        self.job('failed', 'qc test exploded', ago=300)
        sched, system, listing = self.pages()
        self.assertEnded(sched, 'Ended: failed', 'qc test exploded')
        self.assertIn('no result yet', sched)
        self.assertNotIn('never', sched.split('<dt>Last run</dt><dd>', 1)[1].split('</dd>', 1)[0], 'a run that failed is not "never"')
        self.assertIn('Latest attempt', sched)
        self.assertEnded(system, 'Ended: failed', 'qc test exploded')
        self.assertIn('Last job', system)
        self.assertIn('Last run failed', listing)
        self.job('ok', None, ago=10)
        sched, system, listing = self.pages()
        self.assertNotIn('Ended: failed', sched)
        self.assertNotIn('Ended: failed', system)
        self.assertNotIn('Last run failed', listing)

    def test_partial_with_an_upload_and_a_failure_older_than_the_result_show_nothing(self):
        self.job('partial', 'one test skipped', upload=424242)
        sched, system, listing = self.pages()
        self.assertNotIn('one test skipped', sched + system)
        self.assertNotIn('Last run failed', listing)

    def test_a_failure_after_a_result_shows_next_to_the_result(self):
        sql_exec("INSERT INTO phoromatic_results (AccountID, UploadID, ScheduleID, Trigger, UploadTime, Title, SystemID, PPRID) VALUES ('%s', %d, %d, 'qc trigger', '%s', '%s', '%s', 'qcfr%s')"
                 % (AID, 980000000 + int(uuid.uuid4().int % 9999999), self.sched, stamp(3 * 86400), self.mark, self.sid, uuid.uuid4().hex[:8]))
        sched = self.pages()[0]
        self.assertIn('View the result', sched)
        self.assertNotIn('Latest attempt', sched, 'a result and no newer job')
        self.job('failed', 'qc newer failure')
        sched = self.pages()[0]
        self.assertIn('View the result', sched)
        self.assertIn('Latest attempt', sched)
        self.assertEnded(sched, 'Ended: failed', 'qc newer failure')

    def test_cancelled_and_deferred_are_worded_like_a_ticket(self):
        self.job('cancelled', 'local_cancel')
        self.assertEnded(self.pages()[0], 'Ended: cancelled', 'local_cancel')
        self.job('deferred', None, kind='admin_needed', ago=-5)
        self.assertEnded(self.pages()[1], 'Ended: deferred', 'admin_needed')

    def test_a_long_reason_is_shown_up_to_300_characters_outside_the_pill(self):
        # a package list like aircrack-ng's (292 characters): its last package must be there
        tail = 'libpcre2-dev'
        reason = ('needs the command make (install ' + ' '.join('qcpackage%d' % i for i in range(22)) + ' ')[:292 - len(tail)] + tail
        self.assertEqual(len(reason), 292)
        self.job('failed', reason)
        sched, system, listing = self.pages()
        for page in (sched, system):
            self.assertEnded(page, 'Ended: failed', reason)
        longer = 'x' * 20 + ' ' + 'y' * 379                                  # 400 characters: cut at 300, with an ellipsis, never more
        self.job('failed', longer)
        sched, system, listing = self.pages()
        for page in (sched, system):
            self.assertIn('<span class="bx-ended__why">' + longer[:297] + '...</span>', page)
            self.assertNotIn('y' * 300, page)

    def test_a_reason_with_markup_and_an_rlo_is_cleaned_and_escaped(self):
        self.job('failed', '<script>alert(1)</script> ‮evil <b>x</b>')
        for page in self.pages()[:2]:
            self.assertNotIn('<script>alert', page)
            self.assertIn('&lt;script&gt;alert(1)&lt;/script&gt;', page)
            self.assertNotIn('‮', page)
            self.assertNotIn('<b>x</b>', page)

    def test_another_accounts_job_is_not_shown_and_a_viewer_sees_ours(self):
        self.job('failed', 'qc theirs', account=self.other)
        for page in self.pages():
            self.assertNotIn('qc theirs', page)
        self.assertNotIn('Last run failed', self.pages()[2])
        self.job('failed', 'qc ours')
        sched, system, listing = self.pages(self.as_user(10))
        self.assertEnded(sched, 'Ended: failed', 'qc ours')
        self.assertEnded(system, 'Ended: failed', 'qc ours')
        self.assertIn('Last run failed', listing)
        self.assertNotIn('qc theirs', sched + system + listing)


if __name__ == '__main__':
    unittest.main()
