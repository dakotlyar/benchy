"""The legacy client status channel (r=update_system_status): the schedule and ticket ids a client reports are stored as integers, and the
dashboard, main and system pages echo them as integers, with the schedule and ticket names escaped. An approved client posting a
quote-bearing sched or bid must not get a new attribute onto those pages.

Run through tests/private-repo/run.sh (part of http/all).
"""
import re
import unittest

from bench_helpers import drop_schedule, new_system, req, schedule, system_row
from test_private_repo_http import AID, sql
from test_private_repo_tokens import sql_exec
from test_private_repo_web import WebBase

EVIL = '1" onmouseover="alert(1)" x="'
PAGES = ('/?main', '/?systems', '/?dashboard')


def links(body):
    """every <a ...> tag of the page that points at a schedule or a benchmark ticket"""
    return re.findall(r'<a [^>]*href="[^"]*/?(?:schedules|benchmark)/[^>]*>', body)


class TestLegacyStatus(WebBase):
    def pages(self):
        return [(p, self.admin.get(p)[2]) for p in PAGES]

    def test_a_quote_bearing_sched_and_bid_are_stored_as_integers_and_add_no_attribute(self):
        msi, sid = new_system()
        sched = schedule(sid, 'qc "quoted" legacy')
        try:
            req(msi, 'update_system_status', a='Running Benchmarks For: qc', sched=EVIL, bid=EVIL)
            row = system_row(sid)
            self.assertEqual((row['CurrentProcessSchedule'], row['CurrentProcessTicket']), (1, 1), 'the ids were stored as sent')
            for page, body in self.pages():
                self.assertNotIn('onmouseover', body, page)
                self.assertNotIn('alert(1)', body, page)
        finally:
            drop_schedule(sched)

    def test_a_row_stored_before_the_fix_still_adds_no_attribute(self):
        msi, sid = new_system()
        sched = schedule(sid, 'qc "quoted" legacy')
        try:
            req(msi, 'update_system_status', a='Running Benchmarks For: qc')
            self.assertEqual(sql_exec("UPDATE phoromatic_systems SET CurrentProcessSchedule='%s', CurrentProcessTicket='%s' WHERE SystemID='%s'" % (EVIL, EVIL, sid)), 'ok')
            self.assertEqual(system_row(sid)['CurrentProcessSchedule'], EVIL, 'the test could not seed the old row')
            for page, body in self.pages():
                self.assertNotIn('onmouseover', body, page)
                self.assertNotIn('alert(1)', body, page)
                for tag in links(body):
                    self.assertNotIn('onmouseover', tag, page)
        finally:
            drop_schedule(sched)

    def test_the_schedule_name_beside_the_link_is_escaped(self):
        msi, sid = new_system()
        sched = schedule(sid, 'qc "quoted" legacy')
        try:
            req(msi, 'update_system_status', a='Running Benchmarks For: qc', sched=str(sched))
            body = self.admin.get('/?main')[2]
            self.assertIn('?schedules/%d"' % sched, body)
            self.assertIn('<a href="?schedules/%d">qc &quot;quoted&quot; legacy</a><br />' % sched, body)
            self.assertIn('<a href="/?schedules/%d">qc &quot;quoted&quot; legacy</a><br />' % sched, body)
        finally:
            drop_schedule(sched)


if __name__ == '__main__':
    unittest.main()
