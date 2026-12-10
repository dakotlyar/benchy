"""B10 checkpoint 2.3: picking the sides of the comparison (?compare/<LoopNo>), and an administrator marking a scheduled loop afterwards.

  * the picker lists the loops of the same PC, test list and kind with Without / With / Leave out; the default is the page's own pick; ticking and unticking changes the numbers
  * a loop on another PC or with another test list is listed, unticked and disabled, with the reason, and a posted number for it changes nothing
  * tenancy: another account's loops are not in the picker and a posted number of theirs is not used
  * the picker's POST needs the CSRF token and the same origin; without them the page shows the default pick with a message
  * an account administrator marks the side and label of a loop that a schedule started (with an audit row); a user below administrator, a missing token, a loop no schedule started and
    another account's loop change nothing
  * 2.2 follow-ups: friendly names in a refusal (the raw value in a title), and practice runs are not in "Left out of the numbers"

Run through tests/private-repo/run.sh b10 (also part of http/all).
"""
import json
import re
import unittest
import uuid

from test_b10_loops import Base, SUITE, loop_id, loop_obj, report, sql, up
from test_lu1_local_results import doc
from test_private_repo_http import AID
from test_private_repo_tokens import sql_exec
from test_private_repo_web import PASS, USER, Browser, make_user
from v2_helpers import allow_http, server_log_problems


def setUpModule():
    allow_http(True)


def tearDownModule():
    allow_http(False)
    problems = server_log_problems()
    assert not problems, 'PHP complained while serving: %s' % problems


def post(token, key, iteration, trial, suite_char, side, label, boot, left_out=None, env=None, seed='a1'):
    lo = loop_obj(key, iteration, planned=6, kind='session', side=side, label=label, suite=dict(SUITE, tests_sha256=suite_char * 64), left_out=left_out, boot=boot)
    lo['env'].update(env or {})

    def mut(d):
        r = d['runs'][0]
        r['loop'] = lo
        t = r['tests'][0]
        t['trials'] = [trial * 1.001, trial, trial * 0.999]
        t['value'] = trial
    status, body, _ = up(token, doc(seed, mutate=mut))
    assert status == 201, (status, body)


def number_of(account, key):
    return sql("SELECT LoopNo FROM phoromatic_loops WHERE AccountID='%s' AND LoopKey='%s'" % (account, key))[0]['LoopNo']


def boots(tag, n):
    return [(tag + str(i)).ljust(32, '0') for i in range(n)]


class Picker(Base):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.page = Browser().login(USER, PASS)

    def make(self, token, c, tag, side, label, values, account=AID, practice=True, env=None, extra_left_out=False):
        """One by-hand loop of `values` restarts (a practice run first); the tag keeps its restarts apart from another loop's. Returns its number."""
        key = loop_id()
        if practice:
            post(token, key, 0, values[0], c, side, label, 'a' * 32, env=env)
        for i, (v, boot) in enumerate(zip(values, boots(tag, len(values))), 1):
            post(token, key, i, v, c, side, label, boot, env=env)
        if extra_left_out:
            post(token, key, len(values) + 1, values[0], c, side, label, 'd' * 32, left_out='wake_during_test', env=env)
        return number_of(account, key)

    def get(self, n):
        status, _, body = self.page.get('/?compare/%s' % n)
        self.assertEqual(status, 200, body[:300])
        return body

    def pick(self, n, sides, **extra):
        """Post the picker as a browser would: the form's own token, the chosen sides"""
        fields = {'pick': '1', 'token_submit': self.page.token('/?compare/%s' % n)}
        fields.update(extra)
        for loop, say in sides.items():
            fields['side[%d]' % loop] = say
        status, _, body = self.page.post('/?compare/%s' % n, fields)
        self.assertEqual(status, 200, body[:300])
        return body

    def checked(self, body, n):
        m = re.search(r'id="pk-%d-(without|with|out)" value="\1" checked="checked"' % n, body)
        return m.group(1) if m else None

    def sides_line(self, body):
        m = re.search(r'(\d+) restarts? without, (\d+) restarts? with', body)
        return (int(m.group(1)), int(m.group(2))) if m else None


class TestPicker(Picker):
    def test_default_pick_then_untick_and_tick_change_the_numbers(self):
        w = self.make(self.a1, '6', 'ow', 'without', None, [1000, 1001, 999, 1002])
        x1 = self.make(self.a1, '6', 'x1', 'with', 'Tool 1', [900, 901, 899, 902])
        x2 = self.make(self.a1, '6', 'x2', 'with', 'Tool 1', [903, 898, 900, 901])
        loose = self.make(self.a1, '6', 'lo', None, None, [1000, 999, 1001, 1000])   # not marked either way
        body = self.get(x2)
        self.assertIn('id="pick"', body)
        self.assertEqual([self.checked(body, n) for n in (w, x1, x2, loose)], ['without', 'with', 'with', 'out'])
        self.assertEqual(self.sides_line(body), (4, 8))
        # untick one With loop
        body = self.pick(x2, {w: 'without', x1: 'with', x2: 'out', loose: 'out'})
        self.assertEqual(self.sides_line(body), (4, 4))
        self.assertEqual([self.checked(body, n) for n in (w, x1, x2, loose)], ['without', 'with', 'out', 'out'])
        self.assertIn('is left out of the numbers', body)
        # tick the loop nobody marked as Without
        body = self.pick(x2, {w: 'without', x1: 'with', x2: 'with', loose: 'without'})
        self.assertEqual(self.sides_line(body), (8, 8))
        self.assertEqual(self.checked(body, loose), 'without')
        # the same words in a different order, and a word that is not a side, are the same as leave out
        body = self.pick(x2, {w: 'without', x1: 'WITH', x2: 'with', loose: '<b>'})
        self.assertEqual(self.sides_line(body), (4, 4))
        # a GET after it is the default again: nothing was stored
        self.assertEqual(self.sides_line(self.get(x2)), (4, 8))

    def test_loops_of_another_setup_are_listed_unticked_with_the_reason(self):
        w = self.make(self.a1, '7', 'ow', 'without', None, [1000, 1001, 999, 1002])
        x = self.make(self.a1, '7', 'x1', 'with', 'Tool 1', [900, 901, 899, 902])
        tests = self.make(self.a1, '8', 'x1', 'with', 'Tool 1', [900, 901, 899, 902])
        key = loop_id()
        for i, boot in enumerate(boots('x9', 4), 1):
            post(self.a2, key, i, 900 + i, '7', 'with', 'Tool 1', boot, seed='a2')
        pc = number_of(AID, key)
        body = self.get(x)
        for n in (tests, pc):
            self.assertIn('id="pk-%d-with" value="with" disabled="disabled"' % n, body)
            self.assertEqual(self.checked(body, n), 'out', 'only Leave out is on, and cannot be changed')
        self.assertIn('Ran a different list of tests.', body)
        self.assertIn('Ran on another PC, so it can&#039;t be compared with this one.', body)
        self.assertEqual(self.sides_line(body), (4, 4))
        # a browser that posts their numbers anyway changes nothing
        body = self.pick(x, {w: 'without', x: 'with', tests: 'with', pc: 'without'})
        self.assertEqual(self.sides_line(body), (4, 4))

    def test_no_other_accounts_loops_in_the_picker(self):
        w = self.make(self.a1, '9', 'ow', 'without', None, [1000, 1001, 999, 1002])
        x = self.make(self.a1, '9', 'x1', 'with', 'Tool 1', [900, 901, 899, 902])
        secret = 'Secret B label'
        mine = max(r['LoopNo'] for r in sql("SELECT LoopNo FROM phoromatic_loops WHERE AccountID='%s'" % AID))
        theirs = []
        while not theirs or max(theirs) <= mine:   # loop numbers are each account's own: make theirs run past every number of this account's
            key = loop_id()
            for i, boot in enumerate(boots('bb', 4), 1):
                post(self.b1, key, i, 900 + i, '9', 'with', secret, boot, seed='b1')
            theirs.append(number_of(self.other, key))
        body = self.get(x)
        self.assertNotIn(secret, body)
        body = self.pick(x, dict({w: 'without', x: 'with'}, **{}) | {n: 'with' for n in theirs if n > mine})
        self.assertNotIn(secret, body)
        self.assertEqual(self.sides_line(body), (4, 4))
        for n in theirs:
            if n > mine:
                self.assertNotIn('id="pk-%d-' % n, body)

    def test_the_post_needs_the_token_and_the_origin(self):
        self.make(self.a1, 'b', 'ow', 'without', None, [1000, 1001, 999, 1002])
        x = self.make(self.a1, 'b', 'x1', 'with', 'Tool 1', [900, 901, 899, 902])
        body = self.page.post('/?compare/%d' % x, {'pick': '1', 'side[%d]' % x: 'out'})[2]
        self.assertIn('could not be verified', body)
        self.assertEqual(self.sides_line(body), (4, 4), 'the default pick, not the posted one')
        body = self.page.post('/?compare/%d' % x, {'pick': '1', 'side[%d]' % x: 'out', 'token_submit': '0' * 40})[2]
        self.assertIn('could not be verified', body)
        fields = {'pick': '1', 'side[%d]' % x: 'out', 'token_submit': self.page.token('/?compare/%d' % x)}
        body = self.page.post('/?compare/%d' % x, fields, headers={'Origin': 'http://evil.example'})[2]
        self.assertIn('could not be verified', body)
        self.assertEqual(self.sides_line(body), (4, 4))
        body = self.page.post('/?compare/%d' % x, fields)[2]
        self.assertNotIn('could not be verified', body)
        self.assertNotIn('Nothing was changed', body)
        # a signed-out browser gets the sign-in page, not the comparison
        self.assertNotIn('id="pick"', Browser().post('/?compare/%d' % x, {'pick': '1'})[2])

    def test_a_with_pick_of_two_labels_says_so(self):
        w = self.make(self.a1, 'c', 'ow', 'without', None, [1000, 1001, 999, 1002])
        x1 = self.make(self.a1, 'c', 'x1', 'with', 'Tool 1', [900, 901, 899, 902])
        x2 = self.make(self.a1, 'c', 'x2', 'with', 'Tool 2', [903, 898, 900, 901])
        body = self.get(x2)
        self.assertNotIn('different labels', body, 'the default pick takes the newest With label only')
        body = self.pick(x2, {w: 'without', x1: 'with', x2: 'with'})
        self.assertIn('The With loops have different labels, so they may not be the same software.', body)


class TestFollowUps(Picker):
    def test_a_refusal_uses_friendly_names_and_keeps_the_raw_value_in_a_title(self):
        self.make(self.a1, 'd', 'ow', 'without', None, [1000, 1001, 999, 1002], env={'power_mode': 'balanced', 'power_source': 'ac', 'locked': False})
        x = self.make(self.a1, 'd', 'x1', 'with', 'Tool 1', [1000, 999, 1001, 1000], env={'power_mode': 'best_performance', 'power_source': 'ac', 'locked': False})
        body = self.get(x)
        self.assertIn('Can&#039;t compare: the power mode changed', body)
        self.assertIn('Without: <span title="balanced">Balanced</span>. With: <span title="best_performance">Best performance</span>.', body)
        self.assertNotIn('Without: balanced', body)
        # the same for the power source, the lock and Office
        self.make(self.a1, 'e', 'ow', 'without', None, [1000, 1001, 999, 1002], env={'power_source': 'ac', 'office': '16.0.1', 'locked': False})
        x = self.make(self.a1, 'e', 'x1', 'with', 'Tool 1', [1000, 999, 1001, 1000], env={'power_source': 'battery', 'office': '16.0.1', 'locked': False})
        self.assertIn('Without: <span title="ac">Plugged in</span>. With: <span title="battery">On battery</span>.', self.get(x))
        self.make(self.a1, 'f', 'ow', 'without', None, [1000, 1001, 999, 1002], env={'office': None})
        x = self.make(self.a1, 'f', 'x1', 'with', 'Tool 1', [1000, 999, 1001, 1000], env={'office': '16.0.1'})
        self.assertIn('Without: <span title="none">Not installed</span>. With: 16.0.1.', self.get(x))

    def test_practice_runs_are_not_listed_as_left_out_but_the_other_reasons_are(self):
        self.make(self.a1, '1', 'ow', 'without', None, [1000, 1001, 999, 1002])
        x = self.make(self.a1, '1', 'x1', 'with', 'Tool 1', [900, 901, 899, 902])
        body = self.get(x)
        self.assertNotIn('Left out of the numbers', body, 'only practice runs were left out')
        self.assertNotIn('Practice run.', body)
        self.make(self.a1, '2', 'ow', 'without', None, [1000, 1001, 999, 1002], extra_left_out=True)
        x = self.make(self.a1, '2', 'x1', 'with', 'Tool 1', [900, 901, 899, 902])
        body = self.get(x)
        self.assertIn('Left out of the numbers', body)
        self.assertIn('The PC went to sleep or woke up during this run, so it was left out.', body)
        self.assertNotIn('>Practice<', body)
        self.assertNotIn('Practice run.', body)


class TestAdminMark(Picker):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.admin = Browser().login(USER, PASS)
        cls.name = 'b10pk%s' % uuid.uuid4().hex[:6]
        make_user(cls.admin, cls.name, 3)
        cls.user3 = Browser().login(cls.name, 'qcpass123')

    def scheduled(self, c, scheduled=True):
        n = self.make(self.a1, c, 'sc' + c, None, None, [1000, 1001, 999, 1002])
        if scheduled:
            sql_exec("UPDATE phoromatic_loops SET ScheduleID = 1 WHERE AccountID='%s' AND LoopNo=%d" % (AID, n))
        return n

    def side_of(self, n):
        r = sql("SELECT Side, Label FROM phoromatic_loops WHERE AccountID='%s' AND LoopNo=%d" % (AID, n))[0]
        return r['Side'], r['Label']

    def tok(self, browser, n):
        m = re.search(r'name="token_submit" value="([0-9a-f]+)"', browser.get('/?loops/%d' % n)[2])
        if m:
            return m.group(1)
        for path in ('/?results', '/?systems', '/?loops'):
            m = re.search(r'name="token_submit" value="([0-9a-f]+)"', browser.get(path)[2])
            if m:
                return m.group(1)
        self.fail('no token for this browser')

    def mark(self, browser, n, side, label, token='auto', headers=None):
        fields = {'loop_mark': '1', 'loop_side': side, 'loop_label': label}
        if token == 'auto':
            fields['token_submit'] = self.tok(browser, n)
        elif token is not None:
            fields['token_submit'] = token
        return browser.post('/?loops/%d' % n, fields, headers=headers or {})[2]

    def test_an_administrator_marks_a_scheduled_loop_and_the_comparison_uses_it(self):
        n = self.scheduled('3')
        page = self.admin.get('/?loops/%d' % n)[2]
        self.assertIn('name="loop_mark"', page)
        self.assertIn('Mark this loop', page)
        body = self.mark(self.admin, n, 'with', 'Tool <9>')
        self.assertIn('The loop is marked.', body)
        self.assertEqual(self.side_of(n), ('with', 'Tool <9>'))
        self.assertIn('Tool &lt;9&gt;', body)
        self.assertNotIn('Tool <9>', body)
        rows = sql("SELECT * FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='loop_marked' AND SubjectID='%d'" % (AID, n))
        self.assertEqual(len(rows), 1)
        d = json.loads(rows[0]['Detail'])
        self.assertEqual((d['side_before'], d['side_after'], d['label_changed']), (None, 'with', True))
        self.assertNotIn('Tool', rows[0]['Detail'], 'the label is not copied into the audit')
        # the loop is now a With loop of the comparison's default pick
        self.make(self.a1, '3', 'ow', 'without', None, [1000, 1001, 999, 1002])
        self.assertIn('href="?loops/%d">Loop %d</a>' % (n, n), self.get(n))
        self.assertEqual(self.sides_line(self.get(n)), (4, 4))
        # and can be cleared again
        self.assertIn('The loop is marked.', self.mark(self.admin, n, '', ''))
        self.assertEqual(self.side_of(n), (None, None))

    def test_nobody_else_can_mark_it(self):
        n = self.scheduled('4')
        page = self.user3.get('/?loops/%d' % n)[2]
        self.assertNotIn('name="loop_mark"', page)
        body = self.mark(self.user3, n, 'with', 'Sneaky')
        self.assertIn('Only an account administrator can mark a loop.', body)
        self.assertEqual(self.side_of(n), (None, None))
        # an administrator without the token, with a wrong one, or from another origin
        for kw in ({'token': None}, {'token': '0' * 40}, {'headers': {'Origin': 'http://evil.example'}}):
            self.assertIn('could not be verified', self.mark(self.admin, n, 'with', 'Nope', **kw))
            self.assertEqual(self.side_of(n), (None, None))
        # a GET never marks
        self.admin.get('/?loops/%d&loop_mark=1&loop_side=with' % n)
        self.assertEqual(self.side_of(n), (None, None))
        self.assertEqual(sql("SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='loop_marked' AND SubjectID='%d'" % (AID, n))[0]['n'], 0)

    def test_a_loop_started_at_the_pc_and_another_accounts_loop_cannot_be_marked(self):
        n = self.scheduled('5', scheduled=False)
        self.assertNotIn('name="loop_mark"', self.admin.get('/?loops/%d' % n)[2])
        self.assertIn('Only a loop that a schedule started can be marked here.', self.mark(self.admin, n, 'with', 'x'))
        self.assertEqual(self.side_of(n), (None, None))
        key = loop_id()
        post(self.b1, key, 1, 1000, '5', None, None, 'f' * 32, seed='b1')
        theirs = number_of(self.other, key)
        sql_exec("UPDATE phoromatic_loops SET ScheduleID = 1 WHERE AccountID='%s' AND LoopNo=%d" % (self.other, theirs))
        own = {r['LoopNo'] for r in sql("SELECT LoopNo FROM phoromatic_loops WHERE AccountID='%s'" % AID)}
        if theirs not in own:
            self.assertIn('No such loop', self.mark(self.admin, theirs, 'with', 'Theirs'))
        r = sql("SELECT Side, Label FROM phoromatic_loops WHERE AccountID='%s' AND LoopNo=%d" % (self.other, theirs))[0]
        self.assertEqual((r['Side'], r['Label']), (None, None))

    def test_a_label_and_side_that_are_not_allowed(self):
        n = self.scheduled('6')
        self.assertIn('Pick Without, With or none', self.mark(self.admin, n, 'sideways', 'x'))
        self.assertIn('That label is not allowed', self.mark(self.admin, n, 'with', 'x' * 201))
        self.assertEqual(self.side_of(n), (None, None))


if __name__ == '__main__':
    unittest.main()
