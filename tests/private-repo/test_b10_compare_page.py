"""B10 checkpoint 2.2: the comparison page, ?compare/<LoopNo>. Loops are made the way a PC makes them (results posted with a `loop` object), then the page is read the way a browser reads it.

  * a compared loop ("Slower by X% (a to b)"), a flat one (still a percentage), few restarts (the percentage without a range), what differs (the power plan changed, as a fact), and a left-out iteration with its reason
  * the headline strings are phoromatic_compare's, word for word; a loop's label is escaped
  * ?loops/<n> of a finished loop links to it
  * tenancy: another account's loop is "No such loop", and nothing of it (its label) reaches the page of this account

Run through tests/private-repo/run.sh b10 (also part of http/all).
"""
import json
import re
import unittest

from test_b10_loops import Base, SUITE, loop_id, loop_obj, php, report, sql, up
from test_lu1_local_results import doc
from test_private_repo_http import AID
from test_private_repo_tokens import sql_exec
from test_private_repo_web import PASS, USER, Browser
from v2_helpers import allow_http, server_log_problems

LABEL = '<script>alert(1)</script> Acme "4.2"'


def setUpModule():
    allow_http(True)


def tearDownModule():
    allow_http(False)
    problems = server_log_problems()
    assert not problems, 'PHP complained while serving: %s' % problems


def post(token, key, iteration, trial, suite_char, side, label, boot, left_out=None, power_mode=None, watch=None):
    """One iteration of a by-hand loop: a result whose one test scored `trial` (three trials a hair apart)"""
    lo = loop_obj(key, iteration, planned=6, kind='session', side=side, label=label, suite=dict(SUITE, tests_sha256=suite_char * 64), left_out=left_out, boot=boot)
    if power_mode:
        lo['env']['power_mode'] = power_mode

    def mut(d):
        r = d['runs'][0]
        r['loop'] = lo
        t = r['tests'][0]
        t['trials'] = [trial * 1.001, trial, trial * 0.999]
        t['value'] = trial
        if watch:
            r['usage'] = {'v': 1, 'meter': 'test', 'windows': [
                {'test': 'benchy/t1', 'entry': 1, 'trial': k, 'seconds': 10, 'void': None,
                 'watch': [{'label': 'Secret <b>EDR</b>', 'found': 1, 'cpu_pct': watch[0] + k, 'mem_ws_mb': watch[1], 'io_write_mb': watch[2]}]} for k in (1, 2)]}
    status, body, _ = up(token, doc('a1', mutate=mut))
    assert status == 201, (status, body)


def number_of(key):
    return sql("SELECT LoopNo FROM phoromatic_loops WHERE AccountID='%s' AND LoopKey='%s'" % (AID, key))[0]['LoopNo']


def boots(prefix, n):
    return [(prefix + str(i)).ljust(32, '0') for i in range(n)]


class TestComparePage(Base):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.page = Browser().login(USER, PASS)

    def make(self, c, side, label, values, power_mode=None, extra_left_out=False, watch=None):
        key = loop_id()
        post(self.a1, key, 0, values[0], c, side, label, 'a' * 32, power_mode=power_mode)   # the practice run
        for i, (v, boot) in enumerate(zip(values, boots(('o' if side == 'without' else 'i') + c, len(values))), 1):
            post(self.a1, key, i, v, c, side, label, boot, power_mode=power_mode, watch=watch)
        if extra_left_out:
            post(self.a1, key, len(values) + 1, values[0], c, side, label, 'd' * 32, left_out='wake_during_test', power_mode=power_mode)
        return key, number_of(key)

    def get(self, n):
        status, _, body = self.page.get('/?compare/%s' % n)
        self.assertEqual(status, 200, body[:300])
        return body

    def test_slower_not_confirmed_with_a_left_out_iteration_and_an_escaped_label(self):
        self.make('1', 'without', None, [1000, 1001, 999, 1002], extra_left_out=True)
        _, n = self.make('1', 'with', LABEL, [900, 901, 899, 902])
        body = self.get(n)
        self.assertIn('Without and with', body)
        m = re.search(r'Slower by (\d+(?:\.\d)?)% \((\d+(?:\.\d)?) to (\d+(?:\.\d)?)\)', body)
        self.assertTrue(m, 'a slower headline with its range')
        self.assertNotIn('Not confirmed', body)
        self.assertNotIn('could be the night', body)
        self.assertIn('The PC went to sleep or woke up during this run, so it was left out.', body)
        self.assertIn('Left out of the numbers', body)
        self.assertIn('4 restarts without, 4 restarts with', body)
        self.assertNotIn('<script>alert(1)</script>', body)
        self.assertIn('&lt;script&gt;alert(1)&lt;/script&gt; Acme &quot;4.2&quot;', body)
        self.assertIn('class="cp-chart cp-chart--wide"', body)
        self.assertIn('class="cp-chart cp-chart--narrow"', body)

    def test_a_flat_result_is_still_only_a_percentage(self):
        self.make('2', 'without', None, [1000, 1001, 999, 1000])
        _, n = self.make('2', 'with', 'Tool 1', [1000, 999, 1001, 1000])
        body = self.get(n)
        self.assertRegex(body, r'(Slower|Faster) by \d+(\.\d)?% \(')
        for words in ('No measurable difference', 'We would have noticed', "Can't tell", 'varies too much', 'changed by itself'):
            self.assertNotIn(words, body)

    def test_few_restarts_show_the_percentage_without_a_range(self):
        self.make('3', 'without', None, [1000, 1001, 999])
        _, n = self.make('3', 'with', 'Tool 1', [900])
        body = self.get(n)
        self.assertRegex(body, r'Slower by \d+(\.\d)?%</p>')
        self.assertNotIn('Not enough restarts', body)
        self.assertIn('3 restarts without, 1 restart with', body)

    def test_a_difference_in_setup_is_a_fact_and_the_percentage_stays(self):
        self.make('4', 'without', None, [1000, 1001, 999, 1000])
        _, n = self.make('4', 'with', 'Tool 1', [1000, 999, 1001, 1000], power_mode='performance')
        body = self.get(n)
        self.assertRegex(body, r'Power plan changed: \w[\w ]* to Performance')
        self.assertRegex(body, r'(Slower|Faster) by \d')
        self.assertNotIn("Can&#039;t compare", body)
        self.assertNotIn('Run both sides again', body)

    def test_watched_programs_show_numbers_and_one_side_only(self):
        self.make('6', 'without', None, [1000, 1001, 999, 1000])
        _, n = self.make('6', 'with', 'Tool 1', [1000, 999, 1001, 1000], watch=(2.0, 150.0, 7.0))
        body = self.get(n)
        self.assertIn('Watched programs', body)
        self.assertIn('Watch entry 1: CPU', body)
        self.assertRegex(body, r'3\.5 %')
        self.assertIn('150 MB', body)
        self.assertIn('Recorded on one side only', body)
        self.assertNotIn('Secret', body)   # the PC's names for watched programs never reach the page

    def test_the_finished_loop_page_links_to_it(self):
        key = loop_id()
        post(self.a1, key, 1, 1000, '5', 'without', None, 'e' * 32)
        n = number_of(key)
        self.assertEqual(report(self.a1, key, phase='ended', side='without', suite=dict(SUITE, tests_sha256='5' * 64))[0], 200)
        status, _, body = self.page.get('/?loops/%d' % n)
        self.assertEqual(status, 200)
        self.assertIn('href="?compare/%d"' % n, body)

    def test_no_such_loop_and_bad_numbers(self):
        for q in ('999999', 'abc', '1%3Cscript%3E', '12345678901234'):
            body = self.get(q)
            self.assertIn('No such loop', body)
            self.assertNotIn('<script>', body.split('No such loop')[1][:400])

    def test_another_accounts_loop_is_not_found(self):
        mine = max([r['LoopNo'] for r in sql("SELECT LoopNo FROM phoromatic_loops WHERE AccountID='%s'" % AID)] or [0])
        secret = 'Secret B label'
        theirs = 0
        while theirs <= mine:
            key = loop_id()
            self.assertEqual(report(self.b1, key, label=secret, side='with')[0], 200)
            theirs = sql("SELECT LoopNo FROM phoromatic_loops WHERE AccountID='%s' AND LoopKey='%s'" % (self.other, key))[0]['LoopNo']
        mine_now = max(r['LoopNo'] for r in sql("SELECT LoopNo FROM phoromatic_loops WHERE AccountID='%s'" % AID))
        self.assertGreater(theirs, mine_now, 'the number only the other account has')
        body = self.get(theirs)
        self.assertIn('No such loop', body)
        self.assertNotIn(secret, body)
        # and the pick from this account's own loops never takes theirs
        pick = php('echo json_encode(phoromatic_compare_input::pick(%s, phoromatic_loops::get(%s, %d)));' % (json.dumps(AID), json.dumps(AID), mine_now))
        self.assertNotIn(secret, json.dumps(pick))

    @classmethod
    def tearDownClass(cls):
        sql_exec("DELETE FROM phoromatic_results WHERE AccountID='%s'" % AID + " AND SystemID='%s'" % cls.a1_id)
        super().tearDownClass()


if __name__ == '__main__':
    unittest.main()
