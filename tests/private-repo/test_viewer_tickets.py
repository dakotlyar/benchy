"""A viewer reads benchmark tickets and starts nothing; the classic PHP create needs the token and a same-site origin like every other change.

  * a viewer sees a native ticket, a PHP ticket and the past list without End, Repeat, Remove or a way to run one
  * a viewer's POST to create (native and PHP form), end, repeat or remove changes nothing
  * a ticket of another account is "not found", in the page and in the list
  * the form paths and ?sched give a viewer one sentence and no form
  * an administrator's classic post without a token, or from a foreign origin, makes no ticket and says so; a proper one still works

Run through tests/private-repo/run.sh (part of http/all)."""
import unittest
import uuid

from test_native_pages import post, tok
from test_private_repo_http import AID, SUITE_XML, sql, srv_sh
from test_private_repo_tokens import sql_exec
from test_private_repo_web import WebBase
from v2_helpers import make_other_account, remove_account

SETTINGS = '/?server_settings'
SENTENCE = "Your account can view results but can't start benchmarks."
BUTTONS = ('Repeat Ticket', 'Remove Ticket', 'End Ticket', 'ticket_action')


def count(where=''):
    return sql("SELECT COUNT(*) AS n FROM phoromatic_benchmark_tickets WHERE AccountID='%s'%s" % (AID, where))[0]['n']


class TestViewerTickets(WebBase):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.other = make_other_account()

    @classmethod
    def tearDownClass(cls):
        sql_exec("DELETE FROM phoromatic_benchmark_tickets WHERE AccountID='%s'" % cls.other)
        remove_account(cls.other)

    def setUp(self):
        self.viewer = self.as_user(10)
        self.ids = []
        self.addCleanup(self.drop)
        self.offer('offered')
        self.addCleanup(self.offer, 'hidden')

    def offer(self, value):
        post(self.admin, SETTINGS, {'pts_engine': value}, token=tok(self.admin, SETTINGS))

    def drop(self):
        for t in self.ids:
            sql_exec("DELETE FROM phoromatic_benchmark_tickets WHERE TicketID=%d" % t)
        sql_exec("DELETE FROM phoromatic_benchmark_tickets WHERE Title LIKE 'qcvt%%%s'" % self.suffix)

    def ticket(self, kind, title, account=None):
        tid = 8900000 + int(uuid.uuid4().int % 90000)
        self.ids.append(tid)
        engine = "'native'" if kind == 'native' else 'NULL'
        self.assertEqual(sql_exec("INSERT INTO phoromatic_benchmark_tickets (AccountID, TicketID, TicketIssueTime, Title, ResultIdentifier, SuiteToRun, Description, State, EnvironmentVariables, RunTargetSystems, RunTargetGroups, Engine) "
                                  "VALUES ('%s', %d, '1793000000', '%s', 'qcvt', 'none', '', 1, '', '', '', %s)" % (account or AID, tid, title, engine)), 'ok')
        return tid

    def assert_read_only(self, page):
        for marker in BUTTONS:
            self.assertNotIn(marker, page)

    def test_a_viewer_reads_native_and_php_tickets_and_the_list_without_buttons(self):
        native = self.ticket('native', 'qcvtnative' + self.suffix)
        php = self.ticket('php', 'qcvtphp' + self.suffix)
        for tid, title in ((native, 'qcvtnative'), (php, 'qcvtphp')):
            with self.subTest(title):
                status, _, page = self.viewer.get('/?benchmark/%d' % tid)
                self.assertEqual(status, 200)
                self.assertIn(title + self.suffix, page)
                self.assertIn('Ticket Payload', page)
                self.assert_read_only(page)
                self.assertNotIn('href="?benchmark">Run a benchmark', page)
                _, _, admin_page = self.admin.get('/?benchmark/%d' % tid)
                self.assertIn('Remove Ticket', admin_page, 'the administrator still has the buttons')
        status, _, page = self.viewer.get('/?benchmark/all')
        self.assertEqual(status, 200)
        self.assertIn('qcvtnative' + self.suffix, page)
        self.assertIn('qcvtphp' + self.suffix, page)
        self.assertNotIn('href="?benchmark">Run a benchmark', page)

    def test_a_viewer_post_changes_nothing(self):
        native = self.ticket('native', 'qcvtn2' + self.suffix)
        php = self.ticket('php', 'qcvtp2' + self.suffix)
        before = count()
        t = tok(self.viewer, '/?systems')
        for tid in (native, php):
            for action in ('disable', 'repeat', 'remove'):
                with self.subTest('%d %s' % (tid, action)):
                    state = sql("SELECT State, TicketIssueTime FROM phoromatic_benchmark_tickets WHERE TicketID=%d" % tid)
                    post(self.viewer, '/?benchmark/%d' % tid, {'ticket_action': action}, token=t)
                    self.assertEqual(sql("SELECT State, TicketIssueTime FROM phoromatic_benchmark_tickets WHERE TicketID=%d" % tid), state)
        self.assertEqual(count(), before, 'nothing was removed')
        title = 'qcvtmade' + self.suffix
        for fields in ({'ticket_engine': 'native', 'benchmark_title': title, 'benchmark_description': '', 'native_suite': ''},
                       {'benchmark_title': title, 'benchmark_identifier': 'qcvt-ident', 'suite_to_run': 'pts/cpu', 'PTS_CONCURRENT_TEST_RUNS': '0', 'TOTAL_LOOP_TIME': '0'}):
            body = post(self.viewer, '/?benchmark', fields, token=t)
            self.assertIn(SENTENCE, body)
            self.assertEqual(count("AND Title='%s'" % title), 0)
        self.assertEqual(sql("SELECT COUNT(*) AS n FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%s'" % (AID, title))[0]['n'], 0)

    def test_the_form_paths_and_the_schedule_form_give_a_viewer_one_sentence(self):
        for path in ('/?benchmark', '/?benchmark/classic'):
            with self.subTest(path):
                status, _, page = self.viewer.get(path)
                self.assertEqual(status, 200)
                self.assertIn(SENTENCE, page)
                self.assertIn('Logout', page, 'the normal header')
                self.assertNotIn('<form action="/?benchmark"', page)
                self.assertNotIn('name="benchmark_title"', page)
        for path in ('/?sched', '/?sched/1'):
            with self.subTest(path):
                status, _, page = self.viewer.get(path)
                self.assertEqual(status, 200)
                self.assertIn("can't change them", page)
                self.assertNotIn('name="schedule_title"', page)
        title = 'qcvtsched' + self.suffix
        post(self.viewer, '/?sched', {'schedule_title': title, 'schedule_hour': '01', 'schedule_minute': '00'}, token=tok(self.viewer, '/?systems'))
        self.assertEqual(sql("SELECT COUNT(*) AS n FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%s'" % (AID, title))[0]['n'], 0)

    def test_another_accounts_ticket_is_not_shown(self):
        theirs = self.ticket('native', 'qcvtother' + self.suffix, account=self.other)
        theirs_php = self.ticket('php', 'qcvtotherphp' + self.suffix, account=self.other)
        for who in (self.viewer, self.admin):
            for tid in (theirs, theirs_php):
                page = who.get('/?benchmark/%d' % tid)[2]
                self.assertIn('Ticket not found', page)
                self.assertNotIn('qcvtother', page)
            page = who.get('/?benchmark/all')[2]
            self.assertNotIn('qcvtother', page)

    def test_the_classic_post_needs_the_token_and_the_origin(self):
        title = 'qcvtclassic' + self.suffix
        fields = {'benchmark_title': title, 'benchmark_identifier': 'qcvt-ident', 'suite_to_run': 'pts/cpu', 'PTS_CONCURRENT_TEST_RUNS': '0', 'TOTAL_LOOP_TIME': '0'}
        made = lambda: count("AND Title='%s'" % title)
        # the classic form and its refusal are drawn only when the account has a PHP suite
        suite_dir = '/var/lib/benchy/phoromatic/accounts/%s/suites/qcvt%s' % (AID, self.suffix)
        srv_sh("mkdir -p %s && printf '%%s' '%s' > %s/suite-definition.xml" % (suite_dir, SUITE_XML % {'title': 'QC Suite', 'version': '1.0.0', 'tests': '<Execute><Test>pts/idle</Test></Execute>'}, suite_dir))
        self.addCleanup(srv_sh, 'rm -rf ' + suite_dir)
        form = self.admin.get('/?benchmark/classic')[2]
        self.assertIn('name="token_submit"', form.split('name="run_benchmark"', 1)[1], 'the classic form carries the token')
        body = post(self.admin, '/?benchmark', fields, token=None)
        self.assertIn('could not be verified', body)
        self.assertEqual(made(), 0, 'no token, no ticket')
        body = post(self.admin, '/?benchmark', fields, token='0' * 32)
        self.assertIn('could not be verified', body)
        self.assertEqual(made(), 0, 'a wrong token, no ticket')
        body = post(self.admin, '/?benchmark', fields, token=tok(self.admin, '/?systems'), headers={'Origin': 'https://evil.example'})
        self.assertIn('could not be verified', body)
        self.assertEqual(made(), 0, 'a foreign origin, no ticket')
        native = dict(fields, ticket_engine='native', native_suite='')
        self.assertIn('could not be verified', post(self.admin, '/?benchmark', native, token=None))
        self.assertEqual(made(), 0, 'the native post is refused and says so too')
        post(self.admin, '/?benchmark', fields, token=tok(self.admin, '/?systems'))
        self.assertEqual(made(), 1, 'a proper post still creates it')
        self.ids.extend(r['TicketID'] for r in sql("SELECT TicketID FROM phoromatic_benchmark_tickets WHERE AccountID='%s' AND Title='%s'" % (AID, title)))


if __name__ == '__main__':
    unittest.main()
