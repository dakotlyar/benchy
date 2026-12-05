"""B7 R7: no tenancy leak from the new summary bands. Two accounts with DIFFERENT numbers of systems, schedules, benches and results; every band card on
Main, Systems, Benches, Testing (the schedules page and the testing landing) and Results must show that account's numbers and never the other's.
Test only; run on the two-account scratch server (tests/private-repo/run.sh tenancy, TN_ONLY='test_b7_two_account_counts.py').

THE SEED (distinct on purpose, so a leak changes a number):
                          account A (small)        account B (large)
    systems               2 idle, 1 waiting        5 idle, 2 waiting          (waiting = State 0, a pending system)
    results               2 today done, 1 today    7 today done, 4 today in progress, 3 done within the
                          in progress, 1 done 3    week, 6 older
                          days ago, 1 done 20
                          days ago
    schedules             2 active, 1 inactive     4 active, 3 inactive
    benches               2 live (1 open session,  5 live (3 open sessions), 2 retired
                          1 with no session = on
                          hold), 1 retired

Three checks: (1) A's pages show A's numbers and B's pages show B's (so the seed is distinguishable and the pages do read the right account);
(2) the same numbers straight from phoromatic_status (the class the bands read), including an account id that is hostile or empty;
(3) after MORE rows are added to B, A's pages are byte-for-byte the same cards as before."""
import json
import re
import unittest
import uuid

import fixture
import tn
from t4 import tenant_tables

RUN = uuid.uuid4().hex[:6].upper()
A = 'RA' + RUN[:2] + 'AA'
B = 'RA' + RUN[:2] + 'BB'
_WORLD = {}
CARD = re.compile(r'<a class="bx-stat bx-stat--\w+" href="[^"]*"><span class="bx-stat__label">(.*?)</span><span class="bx-stat__value">(.*?)</span>')


def cards(page):
    """{label: value} of the band cards of a page."""
    return {label: value for label, value in CARD.findall(page)}


def server_now():
    return tn.srv_php('echo time();').strip()


def stamp(offset_seconds, now):
    return tn.srv_php('echo date("Y-m-d H:i:s", %d);' % (int(now) + offset_seconds)).strip()


def seed(rows):
    payload = json.dumps({'rows': rows, 'done': tenant_tables(), 't2': 'XXXXXX'})
    out = tn.srv_php(fixture.SEED_PHP % {'storage': tn.STORAGE}, stdin=payload)
    assert 'seeded' in out, out


def system(aid, sid, state, now, title):
    return {'table': 'phoromatic_systems', 'aid': aid, 'canary': False,
            'vals': {'SystemID': sid, 'State': state, 'Title': title, 'DeletedOn': None, 'MachineSelfID': 'msi-' + sid, 'LastCommunication': stamp(-20, now), 'CreatedOn': stamp(-86400, now),
                     'CurrentTask': '', 'CurrentProcessSchedule': 0, 'CurrentProcessTicket': 0, 'TaskPercentComplete': 0, 'TimeToNextCommunication': 0, 'MaintenanceMode': 0, 'BlockPowerOffs': 0,
                     'AdoptionCandidate': None, 'LastIP': '192.0.2.5', 'ClientVersion': '1.0', 'SystemProperties': None, 'SystemVariables': None, 'TickThreadEvent': None, 'LastScheme': None,
                     'EnginePolicy': None, 'EstimatedTimeForTask': 0}}


def result(aid, uid, when, in_progress, title):
    return {'table': 'phoromatic_results', 'aid': aid, 'canary': False,
            'vals': {'UploadID': uid, 'PPRID': 'R7%06d' % uid, 'ScheduleID': 0, 'SystemID': 'none', 'UploadTime': when, 'InProgress': in_progress, 'Title': title, 'BenchmarkTicketID': 0, 'TimesViewed': 0}}


def schedule(aid, sid, state, title):
    return {'table': 'phoromatic_schedules', 'aid': aid, 'canary': False,
            'vals': {'ScheduleID': sid, 'State': state, 'Title': title, 'ActiveOn': '1,2,3,4,5,6,7', 'RunAt': '03.00', 'RunTargetSystems': '', 'RunTargetGroups': ''}}


def schedule_test(aid, sid):
    return {'table': 'phoromatic_schedules_tests', 'aid': aid, 'canary': False, 'vals': {'ScheduleID': sid, 'TestProfile': 'pts/sysbench-1.1.0', 'TestArguments': '', 'TestDescription': 'x'}}


def bench(aid, bid, title, retired=None):
    return {'table': 'phoromatic_benches', 'aid': aid, 'canary': False,
            'vals': {'BenchID': bid, 'Title': title, 'CreatedOn': '2026-11-01 10:00:00', 'RetiredOn': retired, 'RetiredBy': 'x' if retired else None}}


def open_session(aid, bid, sid, cid):
    return [{'table': 'phoromatic_components', 'aid': aid, 'canary': False, 'vals': {'ComponentID': cid, 'Class': 'cpu', 'Label': 'cpu%d' % cid, 'CreatedOn': '2026-11-01 10:00:00', 'RetiredOn': None, 'RetiredBy': None}},
            {'table': 'phoromatic_bench_sessions', 'aid': aid, 'canary': False, 'vals': {'SessionID': sid, 'BenchID': bid, 'ComponentID': cid, 'StartedOn': '2026-11-01 10:00:00', 'EndedOn': None, 'EndedBy': None}},
            {'table': 'phoromatic_bench_session_components', 'aid': aid, 'canary': False, 'vals': {'SessionID': sid, 'ComponentID': cid, 'Position': 0, 'OpenFlag': 1}}]


class TwoAccountBase(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not _WORLD:
            cls._seed()
        for k, v in _WORLD.items():
            setattr(cls, k, v)
        cls.ua = tn.Browser().login('r7a' + RUN.lower())
        cls.ub = tn.Browser().login('r7b' + RUN.lower())

    @classmethod
    def _seed(cls):
        tn.register('r7a' + RUN.lower(), A)
        tn.register('r7b' + RUN.lower(), B)
        base = int(RUN[:3], 16) % 500 * 10 + 990000      # ids that no other test uses
        now = server_now()
        day = 86400
        ra, rb = [], []
        # systems
        for i in range(2):
            ra.append(system(A, 'R7SA%s%d' % (RUN, i), 1, now, 'r7-A-idle-%d' % i))
        ra.append(system(A, 'R7SA%sP' % RUN, 0, now, 'r7-A-pending'))
        for i in range(5):
            rb.append(system(B, 'R7SB%s%d' % (RUN, i), 1, now, 'r7-B-idle-%d' % i))
        for i in range(2):
            rb.append(system(B, 'R7SB%sP%d' % (RUN, i), 0, now, 'r7-B-pending-%d' % i))
        # results
        n = base
        for t in (-120, -180):
            ra.append(result(A, n, stamp(t, now), 0, 'r7-A-today')); n += 1
        ra.append(result(A, n, stamp(-60, now), 1, 'r7-A-running')); n += 1
        ra.append(result(A, n, stamp(-3 * day, now), 0, 'r7-A-3days')); n += 1
        ra.append(result(A, n, stamp(-20 * day, now), 0, 'r7-A-20days')); n += 1
        for i in range(7):
            rb.append(result(B, n, stamp(-100 - i, now), 0, 'r7-B-today')); n += 1
        for i in range(4):
            rb.append(result(B, n, stamp(-50 - i, now), 1, 'r7-B-running')); n += 1
        for i in range(3):
            rb.append(result(B, n, stamp(-(2 + i) * day, now), 0, 'r7-B-week')); n += 1
        for i in range(6):
            rb.append(result(B, n, stamp(-(15 + i) * day, now), 0, 'r7-B-older')); n += 1
        # schedules (a schedule counts as active with at least one test)
        s = base
        for i in range(2):
            ra += [schedule(A, s, 1, 'r7-A-sched-%d' % i), schedule_test(A, s)]; s += 1
        ra.append(schedule(A, s, 0, 'r7-A-inactive')); s += 1
        for i in range(4):
            rb += [schedule(B, s, 1, 'r7-B-sched-%d' % i), schedule_test(B, s)]; s += 1
        for i in range(3):
            rb.append(schedule(B, s, 0, 'r7-B-inactive-%d' % i)); s += 1
        # benches: A has 2 live (one with an open session) and one retired; B has 5 live (three with an open session) and two retired
        b = base
        ra += [bench(A, b, 'r7-A-bench-0')] + open_session(A, b, base, base) + [bench(A, b + 1, 'r7-A-bench-1'), bench(A, b + 2, 'r7-A-bench-retired', '2026-11-02 10:00:00')]
        for i in range(5):
            rb.append(bench(B, b + 10 + i, 'r7-B-bench-%d' % i))
        for i in range(3):
            rb += open_session(B, b + 10 + i, base + 10 + i, base + 10 + i)
        for i in range(2):
            rb.append(bench(B, b + 20 + i, 'r7-B-bench-retired-%d' % i, '2026-11-02 10:00:00'))
        seed(ra)
        seed(rb)
        _WORLD.update({'base': base, 'now': now})

    def get(self, b, path):
        s, h, body = b.get(path)
        self.assertEqual(s, 200, (path, s))
        return body


class TestBandsShowOnlyTheirOwnAccount(TwoAccountBase):
    A_EXPECT = {
        '/?main': {'Idle': '2', 'Results today': '3'},
        '/?systems': {'Idle': '2', 'Total': '3'},
        '/?results': {'Today': '2', 'Last 7 days': '3', 'In progress': '1'},
        '/?schedules': {'Active': '2', 'Inactive': '1'},
        '/?benches': {'Benches': '2', 'Open sessions': '1', 'On hold': '1'},
    }
    B_EXPECT = {
        '/?main': {'Idle': '5', 'Results today': '11'},
        '/?systems': {'Idle': '5', 'Total': '7'},
        '/?results': {'Today': '7', 'Last 7 days': '10', 'In progress': '4'},
        '/?schedules': {'Active': '4', 'Inactive': '3'},
        '/?benches': {'Benches': '5', 'Open sessions': '3', 'On hold': '2'},
    }

    def check(self, browser, expect, who):
        for path, want in expect.items():
            body = self.get(browser, path)
            got = cards(body)
            for label, value in want.items():
                with self.subTest(account=who, page=path, card=label):
                    self.assertEqual(got.get(label), value, '%s %s: %r' % (path, label, got))

    def test_account_a_pages_show_a_numbers(self):
        self.check(self.ua, self.A_EXPECT, 'A')

    def test_account_b_pages_show_b_numbers(self):
        # the control: the seed really is different, and the pages do read the account they are asked as
        self.check(self.ub, self.B_EXPECT, 'B')

    def test_the_testing_landing_and_the_pages_name_nothing_of_the_other_account(self):
        for browser, mine, other in ((self.ua, 'r7-A-', 'r7-B-'), (self.ub, 'r7-B-', 'r7-A-')):
            for path in ('/?main', '/?systems', '/?benches', '/?testing', '/?schedules', '/?results'):
                page = self.get(browser, path)
                with self.subTest(page=path, mine=mine):
                    self.assertNotIn(other, page, 'a title of the other account')
                    self.assertNotIn(other.replace('r7-', 'R7S'), page)
            self.assertIn(mine + 'sched-0', self.get(browser, '/?schedules'), 'the control: its own schedule is listed')
            self.assertIn(mine + 'bench-0', self.get(browser, '/?benches'))

    def test_the_testing_landing_lists_only_its_own_tickets(self):
        # one ticket each, issued now
        now = int(self.now)
        seed([{'table': 'phoromatic_benchmark_tickets', 'aid': aid, 'canary': False,
               'vals': {'TicketID': self.base + k, 'State': 1, 'Title': 'r7-%s-ticket' % who, 'EnvironmentVariables': '', 'SuiteToRun': 'pts/sysbench-1.1.0', 'TicketIssueTime': now - 60,
                        'LastModifiedOn': stamp(-60, now), 'RunTargetSystems': '', 'RunTargetGroups': ''}}
              for k, (aid, who) in enumerate(((A, 'A'), (B, 'B')), 1)])
        a, b = self.get(self.ua, '/?testing'), self.get(self.ub, '/?testing')
        self.assertIn('r7-A-ticket', a)
        self.assertNotIn('r7-B-ticket', a)
        self.assertIn('r7-B-ticket', b)
        self.assertNotIn('r7-A-ticket', b)


class TestStatusClassDirectly(TwoAccountBase):
    """What the pages' bands read: phoromatic_status, called with an account id. Another account's rows never count, and an id that is not an account counts nothing."""
    def status(self, expr):
        out = tn.php_web_boot('echo "RESULT:" . json_encode(' + expr + ');')
        return json.loads(out.split('RESULT:', 1)[1])

    def test_counts_for_each_account(self):
        a = self.status("phoromatic_status::main('%s')['band']" % A)
        b = self.status("phoromatic_status::main('%s')['band']" % B)
        self.assertEqual((a['counts']['total'], a['counts']['idle'], a['results_today'], a['benches_on_hold']), (3, 2, 3, 1))
        self.assertEqual((b['counts']['total'], b['counts']['idle'], b['results_today'], b['benches_on_hold']), (7, 5, 11, 2))
        ra, rb = self.status("phoromatic_status::results('%s')" % A), self.status("phoromatic_status::results('%s')" % B)
        self.assertEqual((ra['today_done'], ra['week_done'], ra['in_progress']), (2, 3, 1))
        self.assertEqual((rb['today_done'], rb['week_done'], rb['in_progress']), (7, 10, 4))
        ta, tb = self.status("phoromatic_status::testing('%s')['band']" % A), self.status("phoromatic_status::testing('%s')['band']" % B)
        self.assertEqual((ta['active'], ta['inactive']), (2, 1))
        self.assertEqual((tb['active'], tb['inactive']), (4, 3))

    def test_an_id_that_is_not_an_account_counts_nothing(self):
        for aid in ('', "' OR '1'='1", A + "' OR '1'='1", 'NOSUCH', A.lower(), A + ' ', '%'):
            with self.subTest(account_id=aid):
                code = json.dumps(aid)
                main = self.status('phoromatic_status::main(%s)' % code)
                self.assertEqual(main['band']['counts']['total'], 0)
                self.assertEqual(main['band']['results_today'], 0)
                self.assertEqual(main['systems_total'], 0)
                r = self.status('phoromatic_status::results(%s)' % code)
                self.assertEqual((r['today'], r['last_7_days'], r['in_progress'], r['last_upload']), (0, 0, 0, None))
                t = self.status('phoromatic_status::testing(%s)' % code)
                self.assertEqual((t['band']['active'], t['band']['inactive'], len(t['rows'])), (0, 0, 0))
                self.assertEqual(self.status('phoromatic_status::benches_on_hold(%s)' % code), 0)

    def test_one_accounts_system_row_classified_under_the_other_is_not_counted_from_its_data(self):
        # classify_all reads the rows of the account it is given: A's list holds only A's systems
        items = self.status("array_map(function($i) { return $i['row']['Title']; }, phoromatic_status::classify_all('%s'))" % A)
        self.assertEqual(sorted(items), ['r7-A-idle-0', 'r7-A-idle-1', 'r7-A-pending'])


class TestZMoreRowsInBLeaveAUnchanged(TwoAccountBase):
    def test_adding_rows_to_b_changes_nothing_on_a(self):
        paths = ('/?main', '/?systems', '/?results', '/?schedules', '/?benches', '/?testing')
        before = {p: cards(self.get(self.ua, p)) for p in paths}
        now, n = int(self.now), self.base + 5000
        more = [system(B, 'R7SB%sX%d' % (RUN, i), 1, str(now), 'r7-B-extra-%d' % i) for i in range(4)]
        more += [result(B, n + i, stamp(-10 - i, str(now)), i % 2, 'r7-B-extra') for i in range(12)]
        more += [schedule(B, n + 100 + i, 1, 'r7-B-extra-sched-%d' % i) for i in range(3)]
        more += [bench(B, n + 200 + i, 'r7-B-extra-bench-%d' % i) for i in range(3)]
        seed(more)
        after = {p: cards(self.get(self.ua, p)) for p in paths}
        self.assertEqual(after, before, 'adding rows to account B moved a number on account A')
        b_main = cards(self.get(self.ub, '/?main'))
        self.assertNotEqual(b_main.get('Idle'), '5', 'the control: B did see its new systems (Idle was 5)')


if __name__ == '__main__':
    unittest.main()
