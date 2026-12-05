"""W6a fix: the stress-run ticket page lists the logs of the account's systems and shows one with &view_log= (the ticket id reaches the
log path as a string, not an int). Run through tests/private-repo/run.sh (part of http/all)."""
import unittest
import uuid

from test_private_repo_http import AID, srv_sh
from test_private_repo_tokens import sql_exec
from test_private_repo_web import WebBase
from test_status_classifier import srv_php


class TestTicketStressLog(WebBase):
    def test_log_lists_on_the_ticket_page_and_shows_with_view_log(self):
        tid = 8800000 + int(uuid.uuid4().int % 90000)
        sid = 'QCSL' + uuid.uuid4().hex[:6].upper()
        marker = 'stress-log-marker-' + uuid.uuid4().hex[:8]
        base = srv_php('echo json_encode(phoromatic_server::phoromatic_path() . "accounts/" . $in[0] . "/stress-logs/" . $in[1] . "/");', [AID, tid])
        self.assertTrue(base.endswith('/%d/' % tid), base)
        try:
            self.assertEqual(sql_exec("INSERT INTO phoromatic_benchmark_tickets (AccountID, TicketID, TicketIssueTime, Title, ResultIdentifier, SuiteToRun, Description, State, EnvironmentVariables, RunTargetSystems, RunTargetGroups) "
                                      "VALUES ('%s', %d, '1793000000', 'qc stress ticket', 'qcstress', 'none', '', 1, 'PTS_CONCURRENT_TEST_RUNS=2', '%s', '')" % (AID, tid, sid)), 'ok')
            srv_sh("mkdir -p '%s' && printf '## %s\\nsecond line <b>\\n' > '%s%s.log' && chmod -R a+rX '%s'" % (base, marker, base, sid, base))
            status, _, page = self.admin.get('/?benchmark/%d' % tid)
            self.assertEqual(status, 200)
            self.assertNotIn('No logs are available yet', page)
            self.assertIn('view_log=' + sid, page)
            status, _, log = self.admin.get('/?benchmark/%d/&view_log=%s' % (tid, sid))
            self.assertEqual(status, 200)
            self.assertIn(marker, log)
            self.assertIn('second line &lt;b&gt;', log, 'the log is escaped')
        finally:
            sql_exec("DELETE FROM phoromatic_benchmark_tickets WHERE TicketID=%d" % tid)
            srv_sh("rm -rf '%s'" % base)


if __name__ == '__main__':
    unittest.main()
