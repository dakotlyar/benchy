"""CP2 of the settings simplification (Benchy 0.9.13): the account Settings page (?settings) rebuilt in task groups, per role.

Sections and wording, one account form with one Save (EC-2), effective values where a server policy overrides an option (EC-1), the
read-only view for viewers (EC-5, and a viewer's forged post changes nothing), what each level sees of the update script and the
Security links, and the mail notice (EC-10). Every column and POST name is the one the page had before. Run through
tests/private-repo/run.sh (part of http/all).
"""
import html
import re
import subprocess
import unittest

from single_account import hide_other_accounts, restore_other_accounts
from test_private_repo_http import AID, SRV, SUITE_XML, sql, srv_sh
from test_private_repo_tokens import sql_exec
from test_private_repo_upload_web import post_multipart
from test_private_repo_web import WebBase
from test_settings_csrf import restore_row, tok

PAGE = '/?settings'
ACCOUNT_COLUMNS = ('ArchiveResultsLocally', 'UploadSystemLogs', 'UploadInstallLogs', 'UploadRunLogs', 'ProgressiveResultUploads', 'RunInstallCommand', 'ForceInstallTests',
                   'UploadResultsToOpenBenchmarking', 'PowerOffWhenDone', 'PreSeedTestInstalls', 'NetworkPowerUpWhenNeeded', 'PowerOnSystemDaily', 'AutoApproveNewSystems',
                   'LimitNetworkCommunication')


def benchy(*args):
    return subprocess.run(['docker', 'exec', SRV, 'sh', '/bench/benchy'] + list(args), capture_output=True, text=True).stdout


def account_row():
    return sql("SELECT * FROM phoromatic_account_settings WHERE AccountID='%s'" % AID)[0]


def checked_boxes(page):
    """What the browser would post from the This-account form as displayed: the checked, enabled boxes (and the hidden markers)."""
    form = re.search(r'<form [^>]*id="account_settings_form".*?</form>', page, re.S).group(0)
    fields = {name: 'yes' for name in re.findall(r'<input type="checkbox" name="(\w+)" checked="checked" value="yes"', form)}
    fields['account_settings_update'] = '1'
    return fields


class TestSettingsPage(WebBase):
    @classmethod
    def setUpClass(cls):
        hide_other_accounts()
        super().setUpClass()

    @classmethod
    def tearDownClass(cls):
        benchy('phoromatic-client-phone-home', 'forbidden')
        benchy('phoromatic-tenant-auto-approve', 'forbidden')
        restore_other_accounts()

    def setUp(self):
        self.admin.get(PAGE)
        self.addCleanup(restore_row('phoromatic_account_settings', "AccountID='%s'" % AID))
        self.addCleanup(restore_row('phoromatic_user_settings', "AccountID='%s'" % AID + " AND UserID='%s'" % self.uid(self.admin_name())))

    def admin_name(self):
        return __import__('os').environ['QC_USER']

    def uid(self, name):
        return sql("SELECT UserID FROM phoromatic_users WHERE UserName='%s'" % name)[0]['UserID']

    def test_sections_come_in_the_designed_order_with_one_account_form(self):
        page = self.admin.get(PAGE)[2]
        marks = ('<h1>Settings: ', 'Your notifications', 'This account', '<h3>New systems</h3>', '<h3>Running tests</h3>', '<h3>Results and logs</h3>', '<h3>Power and network</h3>',
                 'Client update script', 'Security and access')
        pos = [page.find(m) for m in marks]
        self.assertNotIn(-1, pos, dict(zip(marks, pos)))
        self.assertEqual(pos, sorted(pos))
        self.assertEqual(len(re.findall(r'name="account_settings_update"', page)), 1, 'one account form, one Save')
        self.assertEqual(len(re.findall(r'name="env_var_update"', page)), 1)
        form = re.search(r'<form [^>]*id="account_settings_form".*?</form>', page, re.S).group(0)
        for c in ACCOUNT_COLUMNS:
            self.assertIn('name="%s"' % c, form, c)
        self.assertIn('name="env_var_update"', form, 'the test options are in the same form')
        self.assertIn('Only applies when the option above is on', page)
        self.assertEqual(page.count('(PTS clients only)'), 3)
        for gone in ('Build A Suite', 'Cache Settings', 'Global Settings', 'Account settings are system-wide', 'Benchy 10.8 or newer'):
            self.assertNotIn(gone, page)

    def test_saving_one_group_leaves_every_other_value_as_it_was(self):
        # EC-2: unticked boxes post nothing, so a save writes the whole form; what was on stays on and what was off stays off
        benchy('phoromatic-client-phone-home', 'client_choice')
        benchy('phoromatic-tenant-auto-approve', 'allowed')
        pattern = {c: (1 if i % 2 else 0) for i, c in enumerate(ACCOUNT_COLUMNS)}
        sql_exec("UPDATE phoromatic_account_settings SET %s WHERE AccountID='%s'" % (', '.join('%s=%d' % kv for kv in pattern.items()), AID))
        before = account_row()
        fields = checked_boxes(self.admin.get(PAGE)[2])
        self.assertEqual({k for k in fields if k in ACCOUNT_COLUMNS}, {c for c, v in pattern.items() if v})
        self.admin.post(PAGE, dict(fields, token_submit=tok(self.admin, PAGE)))
        self.assertEqual({c: account_row()[c] for c in ACCOUNT_COLUMNS}, {c: before[c] for c in ACCOUNT_COLUMNS}, 'a save with nothing changed')
        off = next(c for c, v in pattern.items() if not v and c not in ('AutoApproveNewSystems',))
        fields[off] = 'yes'
        self.admin.post(PAGE, dict(fields, token_submit=tok(self.admin, PAGE)))
        after = account_row()
        self.assertEqual(after[off], 1)
        self.assertEqual({c: after[c] for c in ACCOUNT_COLUMNS if c != off}, {c: before[c] for c in ACCOUNT_COLUMNS if c != off})
        # the notifications form and the account form do not touch each other
        self.admin.post(PAGE, {'user_settings_update': '1', 'NotifyOnWarnings': 'yes', 'token_submit': tok(self.admin, PAGE)})
        self.assertEqual({c: account_row()[c] for c in ACCOUNT_COLUMNS}, {c: after[c] for c in ACCOUNT_COLUMNS})
        user_now = sql("SELECT * FROM phoromatic_user_settings WHERE UserID='%s'" % self.uid(self.admin_name()))[0]
        self.assertEqual(user_now['NotifyOnWarnings'], 1)
        self.admin.post(PAGE, dict(checked_boxes(self.admin.get(PAGE)[2]), token_submit=tok(self.admin, PAGE)))
        self.assertEqual(sql("SELECT * FROM phoromatic_user_settings WHERE UserID='%s'" % self.uid(self.admin_name()))[0], user_now)

    def test_the_policy_locked_options_show_the_value_that_applies_and_a_save_keeps_the_stored_choice(self):
        # EC-1: the server forbids both; the boxes are shown off and disabled with the reason, and a save does not write them
        benchy('phoromatic-client-phone-home', 'forbidden')
        benchy('phoromatic-tenant-auto-approve', 'forbidden')
        sql_exec("UPDATE phoromatic_account_settings SET UploadResultsToOpenBenchmarking=1, AutoApproveNewSystems=1, PowerOffWhenDone=1 WHERE AccountID='%s'" % AID)
        page = self.admin.get(PAGE)[2]
        for col, words in (('UploadResultsToOpenBenchmarking', 'Your saved choice is kept'), ('AutoApproveNewSystems', 'requires approval for every new system')):
            box = re.search(r'<input type="checkbox" name="%s"[^>]*>' % col, page).group(0)
            self.assertIn('disabled="disabled"', box)
            self.assertNotIn('checked', box, 'shown as it applies: off')
            self.assertIn(words, page)
        self.assertIn('Locked by server', page)
        fields = checked_boxes(page)
        self.assertNotIn('UploadResultsToOpenBenchmarking', fields)
        fields.pop('PowerOffWhenDone')
        self.admin.post(PAGE, dict(fields, token_submit=tok(self.admin, PAGE)))
        row = account_row()
        self.assertEqual((row['UploadResultsToOpenBenchmarking'], row['AutoApproveNewSystems']), (1, 1), 'the stored choices are kept')
        self.assertEqual(row['PowerOffWhenDone'], 0, 'while the open boxes were saved')
        # a post that names the locked boxes is not read either: stored 0 stays 0 while the server forbids them
        sql_exec("UPDATE phoromatic_account_settings SET UploadResultsToOpenBenchmarking=0, AutoApproveNewSystems=0 WHERE AccountID='%s'" % AID)
        self.admin.post(PAGE, {'account_settings_update': '1', 'UploadResultsToOpenBenchmarking': 'yes', 'AutoApproveNewSystems': 'yes', 'token_submit': tok(self.admin, PAGE)})
        self.assertEqual((account_row()['UploadResultsToOpenBenchmarking'], account_row()['AutoApproveNewSystems']), (0, 0))
        sql_exec("UPDATE phoromatic_account_settings SET UploadResultsToOpenBenchmarking=1, AutoApproveNewSystems=1 WHERE AccountID='%s'" % AID)
        # open again: editable, and they show their stored value
        benchy('phoromatic-client-phone-home', 'client_choice')
        page = self.admin.get(PAGE)[2]
        self.assertNotIn('disabled', re.search(r'<input type="checkbox" name="UploadResultsToOpenBenchmarking"[^>]*>', page).group(0))
        self.assertIn('checked', re.search(r'<input type="checkbox" name="UploadResultsToOpenBenchmarking"[^>]*>', page).group(0))

    def test_a_viewer_sees_the_account_options_read_only_and_a_forged_post_changes_nothing(self):
        # EC-5 and decision 2; decision 7: the forged post is refused and tested, with no security bump
        viewer = self.as_user(10)
        page = viewer.get(PAGE)[2]
        self.assertIn('Only Group Administrators, Administrators and Power Users can change these.', page)
        self.assertIn('Read-only', page)
        self.assertNotIn('name="account_settings_update"', page)
        self.assertNotIn('name="PowerOffWhenDone"', page)
        self.assertNotIn('name="client_update_script"', page)
        self.assertIn('Power systems off when the day', page, 'the value is shown as text')
        self.assertIn('name="user_settings_update"', page, 'their own notifications are theirs to change')
        self.assertIn('A Group Administrator or Administrator can set a script', page)
        sql_exec("UPDATE phoromatic_account_settings SET GlobalEnvironmentVariables='FORCE_TIMES_TO_RUN=4' WHERE AccountID='%s'" % AID)
        before = account_row()
        t = tok(viewer, PAGE)
        viewer.post(PAGE, {'account_settings_update': '1', 'PowerOffWhenDone': 'yes', 'RunInstallCommand': 'yes', 'token_submit': t})
        viewer.post(PAGE, {'env_var_update': '1', 'FORCE_TIMES_TO_RUN': '9', 'token_submit': t})
        self.assertEqual(account_row()['GlobalEnvironmentVariables'], 'FORCE_TIMES_TO_RUN=4')
        viewer.post(PAGE, {'client_update_script': 'echo forged', 'token_submit': t})
        self.assertEqual(account_row(), before)
        self.assertNotIn('echo forged', self.admin.get(PAGE)[2])
        uid = self.uid(self.names[10])
        viewer.post(PAGE, {'user_settings_update': '1', 'NotifyOnHungSystems': 'yes', 'token_submit': t})
        self.assertEqual(sql("SELECT NotifyOnHungSystems AS v FROM phoromatic_user_settings WHERE UserID='%s'" % uid)[0]['v'], 1)

    def test_each_level_sees_the_update_script_and_the_links_it_can_use(self):
        # (the download cache page has no level gate, so everyone gets its link, as the old page gave it)
        links = {1: ('Private repository tokens', 'Bench tokens', 'Native enrollment codes', 'Download cache'), 2: ('Private repository tokens', 'Bench tokens', 'Native enrollment codes', 'Download cache'),
                 3: ('Bench tokens', 'Download cache'), 10: ('Download cache',)}
        every = ('Private repository tokens', 'Bench tokens', 'Native enrollment codes', 'Download cache')
        for level, browser in ((1, self.admin), (2, self.as_user(2)), (3, self.as_user(3)), (10, self.as_user(10))):
            page = browser.get(PAGE)[2]
            with self.subTest(level=level):
                self.assertEqual(('name="client_update_script"' in page), level in (1, 2))
                self.assertEqual(('A Group Administrator or Administrator can set a script' in page), level in (3, 10))
                for always in ('Your password', 'Your results feed (RSS)', 'Recent account activity'):
                    self.assertIn(always, page)
                for name in every:
                    self.assertEqual(name in page, name in links[level], name)
                self.assertEqual('name="account_settings_update"' in page, level != 10)
        self.assertIn('Benches</a> (view)', self.as_user(3).get(PAGE)[2])

    def test_the_update_script_still_saves_for_level_1_and_2_only(self):
        a2 = self.as_user(2)
        text = '#!/bin/sh\necho qc-script-%s\n' % self.suffix
        a2.post(PAGE, {'client_update_script': text, 'token_submit': tok(a2, PAGE)})
        self.assertIn('qc-script-%s' % self.suffix, self.admin.get(PAGE)[2])
        p3 = self.as_user(3)
        p3.post(PAGE, {'client_update_script': 'echo level3', 'token_submit': tok(p3, PAGE)})
        self.assertNotIn('level3', self.admin.get(PAGE)[2])
        self.admin.post(PAGE, {'client_update_script': '', 'token_submit': tok(self.admin, PAGE)})

    def test_the_mail_notice_is_shown_exactly_when_the_server_cannot_send_mail(self):
        # EC-10
        has_mail = subprocess.run(['docker', 'exec', SRV, 'sh', '-c', 'command -v sendmail >/dev/null 2>&1'], capture_output=True).returncode == 0
        page = self.admin.get(PAGE)[2]
        self.assertEqual("can't send email yet" in page.replace('&#039;', "'"), not has_mail)

    def test_a_link_cannot_prefill_a_test_option_and_a_quote_is_escaped(self):
        # a GET never fills a field (it was reflected unescaped; the URL filter only rejects a few known payloads, so the probe is a made-up attribute), and a posted value is escaped when it is shown again
        page = self.admin.get(PAGE + '/&FORCE_TIMES_TO_RUN=%22%20qcinject%3D1%20x%3D%22')[2]
        self.assertIn('name="env_var_update"', page, 'the settings page itself was served')
        self.assertNotIn('" qcinject', page)
        var = re.search(r'<input type="number"[^>]*name="(\w+)"', page).group(1)
        # (the benchmark page draws the form, and so the options, only once the account has a test suite)
        suite_dir = '/var/lib/benchy/phoromatic/accounts/%s/suites/qcsuite%s' % (AID, self.suffix)
        srv_sh("mkdir -p %s && printf '%%s' '%s' > %s/suite-definition.xml" % (suite_dir, SUITE_XML % {'title': 'QC Suite', 'version': '1.0.0', 'tests': '<Execute><Test>pts/idle</Test></Execute>'}, suite_dir))
        self.addCleanup(srv_sh, 'rm -rf ' + suite_dir)
        for path in ('/?sched', '/?benchmark'):
            body = self.admin.get(path + '/&' + var + '=%22%20qcinject%3D1%20x%3D%22')[2]
            self.assertIn('env_var_options', body, path + ' was served and drew the options')
            self.assertNotIn('" qcinject', body, path)   # (the encoded text in a form action's URL is harmless)
        text_var = re.search(r'<input name="(\w+)" value="', page)
        if text_var:
            body = self.admin.post(PAGE, {'env_var_update': '1', text_var.group(1): '" qcinject=1 x="', 'token_submit': tok(self.admin, PAGE)})[2]
            self.assertNotIn('" qcinject', body, 'a posted quote is shown escaped')

    def test_a_value_with_an_ampersand_and_a_quote_is_stored_the_same_after_every_save(self):
        # B1 (CP3 review): the value is stored escaped once (pts_strings::sanitize); showing it must not escape it again, or every save
        # added another "amp;". The browser submits what it decodes from the page, so a save that changes nothing must store the same string.
        page = self.admin.get(PAGE)[2]
        self.assertIn('<input name="PHODEVI_SANITIZE" value="', page)
        shown = lambda body: re.search(r'<input name="PHODEVI_SANITIZE" value="([^"]*)"', body).group(1)
        column = lambda: account_row()['GlobalEnvironmentVariables']
        self.admin.post(PAGE, {'env_var_update': '1', 'PHODEVI_SANITIZE': 'a&b "q" c', 'token_submit': tok(self.admin, PAGE)})
        stored = column()
        self.assertEqual(stored, 'PHODEVI_SANITIZE=a&amp;b "q" c')
        for _ in range(2):
            body = self.admin.get(PAGE)[2]
            self.assertEqual(shown(body), 'a&amp;b &quot;q&quot; c', 'escaped once for the page: the browser reads a&b "q" c')
            self.admin.post(PAGE, {'env_var_update': '1', 'PHODEVI_SANITIZE': html.unescape(shown(body)), 'token_submit': tok(self.admin, PAGE)})
            self.assertEqual(column(), stored, 'a save that changes nothing stores the same string')
        # the read-only list of a viewer shows it once-escaped too: the text the browser draws is a&b "q" c
        viewer = self.as_user(10)
        self.assertIn('<code>PHODEVI_SANITIZE</code> = a&amp;b &quot;q&quot; c', viewer.get(PAGE)[2])
        self.assertNotIn('amp;amp;', viewer.get(PAGE)[2])

    def test_a_schedule_keeps_an_ampersand_value_the_same_after_every_edit_save(self):
        title = 'qc-env-%s' % self.suffix
        fields = lambda value: {'schedule_title': title, 'schedule_hour': '3', 'schedule_minute': '0', 'run_priority': '100', 'PHODEVI_SANITIZE': value, 'token_submit': tok(self.admin, '/?sched')}
        self.admin.post('/?sched', fields('a&b "q" c'))
        row = sql("SELECT ScheduleID, EnvironmentVariables FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%s'" % (AID, title))[0]
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%s'" % (AID, title))
        stored = row['EnvironmentVariables']
        self.assertEqual(stored, 'PHODEVI_SANITIZE=a&amp;b "q" c')
        for _ in range(2):
            body = self.admin.get('/?sched/%s' % row['ScheduleID'])[2]
            value = re.search(r'<input name="PHODEVI_SANITIZE" value="([^"]*)"', body).group(1)
            self.assertEqual(value, 'a&amp;b &quot;q&quot; c')
            self.admin.post('/?sched/%s' % row['ScheduleID'], fields(html.unescape(value)))
            self.assertEqual(sql("SELECT EnvironmentVariables AS e FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%s'" % (AID, title))[0]['e'], stored)

    def test_a_stored_multi_choice_option_comes_back_ticked_and_survives_a_save(self):
        # S3: the stored list was split with the arguments the wrong way round, so no box was ticked and the next save cleared it
        page = self.admin.get(PAGE)[2]
        boxes = re.findall(r'<input type="checkbox" name="(\w+)\[\]" value="([^"]+)"', page)
        self.assertTrue(boxes, 'an enum_multi option is offered')
        var = boxes[0][0]
        values = [v for n, v in boxes if n == var][:2]
        self.assertEqual(len(values), 2)
        self.admin.post(PAGE, {'env_var_update': '1', var + '[]': values, 'token_submit': tok(self.admin, PAGE)})
        self.assertEqual(account_row()['GlobalEnvironmentVariables'], '%s=%s' % (var, ','.join(values)))
        ticked = lambda body: re.findall(r'name="%s\[\]" value="([^"]+)" checked="checked"' % var, body)
        self.assertEqual(ticked(self.admin.get(PAGE)[2]), values)
        before = account_row()['GlobalEnvironmentVariables']
        form = self.admin.get(PAGE)[2]
        self.admin.post(PAGE, {'env_var_update': '1', var + '[]': ticked(form), 'token_submit': tok(self.admin, PAGE)})
        self.assertEqual(account_row()['GlobalEnvironmentVariables'], before, 'a save that changes nothing keeps the choice')

    INJECT = 'FORCE_TIMES_TO_RUN'

    def test_a_level_3_user_cannot_add_a_variable_through_the_account_options(self):
        # F1: a ';' in a value used to start another NAME=value pair, so a level 3 user could set TEST_EXEC_PREPEND (a command prefix every client
        # runs), which only level 1-2 may do through the client update script. A value with a ';' is refused; a name that is not offered is never read;
        # an '&' (stored as &amp;) cannot open one either; an allowed option still saves.
        p3 = self.as_user(3)
        sql_exec("UPDATE phoromatic_account_settings SET GlobalEnvironmentVariables='FORCE_TIMES_TO_RUN=2' WHERE AccountID='%s'" % AID)
        stored = lambda: account_row()['GlobalEnvironmentVariables']
        body = p3.post(PAGE, {'env_var_update': '1', self.INJECT: '3;TEST_EXEC_PREPEND=/bin/qc-evil', 'token_submit': tok(p3, PAGE)})[2]
        self.assertIn('cannot contain a semicolon', body)
        self.assertEqual(stored(), 'FORCE_TIMES_TO_RUN=2', 'refused as a whole')
        p3.post(PAGE, {'env_var_update': '1', self.INJECT: '3', 'TEST_EXEC_PREPEND': '/bin/qc-evil', 'token_submit': tok(p3, PAGE)})
        self.assertEqual(stored(), 'FORCE_TIMES_TO_RUN=3', 'a name that is not offered is not read')
        p3.post(PAGE, {'env_var_update': '1', self.INJECT: '3&TEST_EXEC_PREPEND=/bin/qc-evil', 'token_submit': tok(p3, PAGE)})
        self.assertNotIn('TEST_EXEC_PREPEND', self.parsed(stored()), 'an ampersand does not start a pair')
        p3.post(PAGE, {'env_var_update': '1', self.INJECT: '5', 'token_submit': tok(p3, PAGE)})
        self.assertEqual(stored(), 'FORCE_TIMES_TO_RUN=5', 'an allowed option still saves')

    def parsed(self, value_string):
        """The pairs the clients would read from a stored string: (name -> value) through the server's own parser and the client's allow-list."""
        out = subprocess.run(['docker', 'exec', SRV, 'php', '-r', 'require "/bench/pts-core/objects/pts_strings.php"; require "/bench/pts-core/objects/pts_env.php"; '
                              '$s = pts_env::phoromatic_only(pts_strings::parse_value_string_vars($argv[1]), $skipped); echo json_encode(array($s, $skipped));', value_string], capture_output=True, text=True).stdout
        return __import__('json').loads(out)[0]

    def test_clients_apply_only_the_offered_names_from_a_stored_string(self):
        # defence in depth: a string already stored (before this release, or written to the database) cannot make a client apply a name the pages never offer
        stored = 'FORCE_TIMES_TO_RUN=3;TEST_EXEC_PREPEND=/bin/qc-evil;MONITOR=all,cpu.temp;PTS_CONCURRENT_TEST_RUNS=2;TOTAL_LOOP_TIME=5;PHODEVI_SANITIZE=a&amp;b'
        self.assertEqual(self.parsed(stored), {'FORCE_TIMES_TO_RUN': '3', 'MONITOR': 'all,cpu.temp', 'PTS_CONCURRENT_TEST_RUNS': '2', 'TOTAL_LOOP_TIME': '5', 'PHODEVI_SANITIZE': 'a&amp;b'})
        # and the page does not show it, so a save cannot carry it forward
        sql_exec("UPDATE phoromatic_account_settings SET GlobalEnvironmentVariables='%s' WHERE AccountID='%s'" % (stored, AID))
        self.assertNotIn('TEST_EXEC_PREPEND', self.admin.get(PAGE)[2])

    def test_a_level_3_user_cannot_add_a_variable_through_a_schedule_or_a_ticket(self):
        p3 = self.as_user(3)
        title = 'qc-inj-%s' % self.suffix
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_schedules WHERE AccountID='%s' AND Title LIKE '%s%%'" % (AID, title))
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_benchmark_tickets WHERE AccountID='%s' AND Title LIKE '%s%%'" % (AID, title))
        sched = lambda value, name: {'schedule_title': title + name, 'schedule_hour': '3', 'schedule_minute': '0', 'run_priority': '100', self.INJECT: value, 'token_submit': tok(p3, '/?sched')}
        body = p3.post('/?sched', sched('3;TEST_EXEC_PREPEND=/bin/qc-evil', 'a'))[2]
        self.assertIn('cannot contain a semicolon', body)
        self.assertEqual(sql("SELECT COUNT(*) AS n FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%sa'" % (AID, title))[0]['n'], 0)
        p3.post('/?sched', dict(sched('3', 'b'), TEST_EXEC_PREPEND='/bin/qc-evil'))
        row = sql("SELECT EnvironmentVariables AS e FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%sb'" % (AID, title))
        self.assertEqual(row[0]['e'], 'FORCE_TIMES_TO_RUN=3', 'an allowed option saves and a name that is not offered is not read')
        # the benchmark ticket (a new one is made only while the server offers the Phoronix engine, R1)
        setting = lambda value: self.admin.post('/?server_settings', {'pts_engine': value, 'token_submit': tok(self.admin, '/?server_settings')})
        setting('offered')
        self.addCleanup(setting, 'hidden')
        suite_dir = '/var/lib/benchy/phoromatic/accounts/%s/suites/qcinj%s' % (AID, self.suffix)
        srv_sh("mkdir -p %s && printf '%%s' '%s' > %s/suite-definition.xml" % (suite_dir, SUITE_XML % {'title': 'QC Suite', 'version': '1.0.0', 'tests': '<Execute><Test>pts/idle</Test></Execute>'}, suite_dir))
        self.addCleanup(srv_sh, 'rm -rf ' + suite_dir)
        ticket = lambda value, name: {'benchmark_title': title + name, 'benchmark_identifier': 'qc-ident', 'suite_to_run': 'qcinj' + self.suffix, 'PTS_CONCURRENT_TEST_RUNS': '', 'TOTAL_LOOP_TIME': '',
                                      self.INJECT: value, 'token_submit': tok(p3, '/?benchmark')}
        body = p3.post('/?benchmark', ticket('3;TEST_EXEC_PREPEND=/bin/qc-evil', 'c'))[2]
        self.assertIn('cannot contain a semicolon', body)
        count = lambda name: sql("SELECT COUNT(*) AS n FROM phoromatic_benchmark_tickets WHERE AccountID='%s' AND Title='%s%s'" % (AID, title, name))[0]['n']
        self.assertEqual(count('c'), 0)
        p3.post('/?benchmark', ticket('3', 'd'))
        self.assertEqual(count('d'), 1)
        self.assertEqual(sql("SELECT EnvironmentVariables AS e FROM phoromatic_benchmark_tickets WHERE AccountID='%s' AND Title='%sd'" % (AID, title))[0]['e'], 'FORCE_TIMES_TO_RUN=3')

    def test_editing_a_schedule_keeps_its_context_scripts_and_a_refused_save_leaves_no_files(self):
        p3 = self.as_user(3)
        title = 'qc-ctx-%s' % self.suffix
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%s'" % (AID, title))
        account = '/var/lib/benchy/phoromatic/accounts/%s/' % AID
        files = lambda: srv_sh('ls %s | grep -c "^context_"' % account).strip()
        base = lambda **extra: dict({'schedule_title': title, 'schedule_hour': '3', 'schedule_minute': '0', 'run_priority': '100', 'token_submit': tok(p3, '/?sched')}, **extra)
        script = b'#!/bin/sh\necho qc-ctx-%s\n' % self.suffix.encode()
        post_multipart(p3, '/?sched', base(), {'pre_run_set_context': ('pre.sh', script)})
        row = lambda: sql("SELECT ScheduleID, SetContextPreRun AS pre, SetContextPostRun AS post FROM phoromatic_schedules WHERE AccountID='%s' AND Title='%s'" % (AID, title))[0]
        sid, pre = row()['ScheduleID'], row()['pre']
        self.assertTrue(pre, 'the script was stored on the schedule')
        # an edit with no new file keeps it
        post_multipart(p3, '/?sched/%s' % sid, base(), {})
        self.assertEqual(row()['pre'], pre, 'editing without re-uploading keeps the script')
        # a new file in another slot leaves the first alone
        post_multipart(p3, '/?sched/%s' % sid, base(), {'post_run_set_context': ('post.sh', script + b'# two\n')})
        self.assertEqual((row()['pre'], bool(row()['post'])), (pre, True))
        self.assertIn('name="clear_pre_run_set_context"', p3.get('/?sched/%s' % sid)[2])
        # a refused save (a ';' in an option) stores no uploaded file and changes nothing
        n = files()
        body = post_multipart(p3, '/?sched/%s' % sid, base(**{'FORCE_TIMES_TO_RUN': '3;X=1'}), {'pre_install_set_context': ('new.sh', b'echo orphan-%s\n' % self.suffix.encode())})[2]
        self.assertIn('cannot contain a semicolon', body)
        self.assertEqual(files(), n, 'no orphan file')
        self.assertEqual(row()['pre'], pre)
        # the box clears one
        post_multipart(p3, '/?sched/%s' % sid, base(clear_pre_run_set_context='yes'), {})
        self.assertEqual((row()['pre'], bool(row()['post'])), (None, True), 'only the ticked one is removed')

    def test_the_server_box_is_for_server_administrators_only(self):
        # EC-6
        self.assertIn('href="?server_settings"', self.admin.get(PAGE)[2])
        for level in (2, 3, 10):
            self.assertNotIn('?server_settings', self.as_user(level).get(PAGE)[2])


if __name__ == '__main__':
    unittest.main()
