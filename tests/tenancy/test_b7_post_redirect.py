"""B7 W7: post/redirect/get on the two forms that used to redirect after the page was already written.

Create a schedule (?sched) and Run a benchmark (?benchmark) save, then send `header('Location: ...')`. The server ran with no output buffering, so the page
frame had already gone out and the redirect failed: the form came back blank, with no confirmation, and sending it again made a duplicate. index.php now
buffers every page, so the save answers 302 and the target page shows an ok message once.

Run: tests/private-repo/run.sh tenancy with TN_ONLY='test_b7_post_redirect.py' (a scratch server of its own)."""
import re
import unittest
import uuid

import tn

RUN = uuid.uuid4().hex[:6].upper()
AID = 'PR' + RUN[:2] + 'AA'
USER = 'b7prg' + RUN.lower()
CONTEXTS = ('pre_install_set_context', 'post_install_set_context', 'pre_run_set_context', 'post_run_set_context')


class TestPostRedirectGet(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tn.register(USER, AID)
        cls.b = tn.Browser().login(USER)

    def count(self, table, title):
        return tn.sql("SELECT COUNT(*) AS n FROM %s WHERE AccountID='%s' AND Title='%s'" % (table, AID, title))[0]['n']

    def save(self, path, fields):
        fields = dict(fields, token_submit=self.b.token(path))
        return self.b.multipart(path, fields, {c: ('', b'') for c in CONTEXTS})

    def check(self, path, fields, table, title, target, message):
        s, h, body = self.save(path, fields)
        self.assertEqual(s, 302, (path, s, re.sub(r'\s+', ' ', body)[:300]))
        loc = h['Location']
        self.assertRegex(loc, target)
        self.assertEqual(self.count(table, title), 1)
        s, h, page = self.b.get('/' + loc.lstrip('/'))
        self.assertEqual(s, 200)
        self.assertEqual(page.count(message), 1, 'the target page confirms the save')
        self.assertIn('bx-msg--ok', page)
        s, h, again = self.b.get('/' + loc.lstrip('/'))
        self.assertNotIn(message, again, 'the confirmation shows once')

    def test_create_a_schedule_redirects_and_confirms(self):
        title = 'prg-sched-' + RUN
        self.check('/?sched', {'schedule_title': title, 'schedule_description': 'x', 'schedule_hour': '3', 'schedule_minute': '0', 'run_priority': '100', 'days_active[]': '1'},
                   'phoromatic_schedules', title, r'schedules/\d+$', 'Schedule created.')

    def test_run_a_benchmark_redirects_and_confirms(self):
        title = 'prg-bench-' + RUN
        self.check('/?benchmark', {'benchmark_title': title, 'benchmark_description': 'x', 'benchmark_identifier': 'prg-' + RUN, 'suite_to_run': 'pts/cpu',
                                   'PTS_CONCURRENT_TEST_RUNS': '', 'TOTAL_LOOP_TIME': ''},
                   'phoromatic_benchmark_tickets', title, r'benchmark/\d+$', 'Benchmark started.')


if __name__ == '__main__':
    unittest.main()
