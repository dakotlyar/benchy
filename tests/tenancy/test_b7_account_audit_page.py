"""B7 W6c: the account audit page (?account_audit), driven over HTTP on the two-account scratch server. Test only; written to be read.

WHAT IT PROVES (design D8, security notes K1 and K2):
  1. Scoping.   An account administrator sees the rows of their own account and nothing else: no row of another account, no row with AccountID = ''.
  2. K1.        A source IP is printed only when it is the account's own business (an agent, a machine, a user of the account). The IP of a root row,
                of a server-console member action and of a SERVER_WIDE setting change is NOT printed; the page says "in the server audit" in its place.
  3. K2.        Every column is escaped (Actor, ActorDetail, SubjectLabel, Detail keys and Detail values): the seed `"<b>&'` never arrives as a raw <b> tag.
  4. Links.     A subject is linked only when it is a system, bench or schedule that exists in THIS account. An audit row that names another account's
                system, bench or schedule id (or an id that is not a number) gets no link.
  5. Paging.    50 rows a page, newest first; `?account_audit/abc`, `/0`, `/-1` and a huge number are clamped, not an error.
  6. Read only. A POST (with a valid token and without) changes no row of the account.
  7. Who.       A viewer (level 10) and a level-3 user are refused and see no rows; root is sent to ?admin; a server administrator switched into the
                account sees that account's rows (and only those).

THE SEED (what the tests read below). Two fresh accounts, A and B, made for each run (the audit table is append-only, so a fresh account id is the only
way to have a known row count). A gets, newest first:
    row-root        root actor, an ordinary action                IP 198.51.100.1   -> hidden by K1 (root)
    row-console     member_added (an operator action)             IP 198.51.100.2   -> hidden by K1 (operator action)
    row-wide        https_mode_change (a SERVER_WIDE action)      IP 198.51.100.3   -> hidden by K1 (server-wide)
    row-agent       agent_enroll_failed, ActorType agent          IP 198.51.100.4   -> shown
    row-user        bench_create, ActorType user                  IP 198.51.100.5   -> shown
    row-hostile     `"<b>&'` in Actor, ActorDetail, SubjectLabel, a Detail key and a Detail value   IP 198.51.100.6 -> shown, escaped
    row-link-*      subject rows for a system, bench and schedule of A, of B, and a bad id
    55 older filler rows (to get a second page)
B gets rows with the text B-CANARY-ROW and IPs 203.0.113.x; one more row has AccountID = '' (text EMPTYACCT-CANARY, IP 203.0.113.99). Neither may reach A.
Addresses are RFC 5737 documentation addresses.

Run: tests/private-repo/run.sh tenancy with TN_ONLY='test_b7_account_audit_page.py' (a scratch server of its own; nothing on the host)."""
import html
import json
import re
import unittest
import uuid

import fixture
import tn
from t4 import sa_act, tenant_tables

PAGE = '/?account_audit'
HOSTILE = '"<b>&\''
RUN = uuid.uuid4().hex[:6].upper()
_WORLD = {}
A = 'AU' + RUN[:2] + 'AA'   # an account id is exactly six letters or digits
B = 'AU' + RUN[:2] + 'BB'

INSERT_PHP = r'''
$o = json_decode(file_get_contents('php://stdin'), true);
$d = new SQLite3("%s/phoromatic.db"); $d->busyTimeout(20000);
$q = $d->prepare("INSERT INTO phoromatic_admin_audit (AccountID, EventTime, ActorType, Actor, ActorDetail, SourceIP, Action, SubjectType, SubjectID, SubjectLabel, Detail) VALUES (:a, :t, :at, :ac, :ad, :ip, :act, :st, :si, :sl, :d)");
foreach($o as $r) { foreach(array('a','t','at','ac','ad','ip','act','st','si','sl','d') as $k) { $q->bindValue(':' . $k, $r[$k]); } if($q->execute() === false) { fwrite(STDERR, $d->lastErrorMsg()); exit(1); } }
echo "inserted\n";
''' % tn.STORAGE


def audit_row(aid, when, label, ip='', actor_type='user', actor='someone', action='bench_create', actor_detail='', subject_type='', subject_id='', detail=''):
    return {'a': aid, 't': when, 'at': actor_type, 'ac': actor, 'ad': actor_detail, 'ip': ip, 'act': action, 'st': subject_type, 'si': subject_id, 'sl': label, 'd': detail}


def insert_audit(rows):
    out = tn.srv_php(INSERT_PHP, stdin=json.dumps(rows))
    assert 'inserted' in out, out


def seed_objects(aid, system, bench, schedule):
    """One system, one bench and one schedule of the account, through the fixture's generic inserter (every other table left alone)."""
    rows = [{'table': 'phoromatic_systems', 'aid': aid, 'canary': False, 'vals': {'SystemID': system, 'State': 1, 'Title': 'sys of ' + aid, 'DeletedOn': None, 'MachineSelfID': 'msi-' + system,
                                                                                    'LastCommunication': '2026-11-01 10:00:00', 'CreatedOn': '2026-11-01 10:00:00'}},
            {'table': 'phoromatic_benches', 'aid': aid, 'canary': False, 'vals': {'BenchID': bench, 'Title': 'bench of ' + aid, 'CreatedOn': '2026-11-01 10:00:00', 'RetiredOn': None, 'RetiredBy': None}},
            {'table': 'phoromatic_schedules', 'aid': aid, 'canary': False, 'vals': {'ScheduleID': schedule, 'State': 1, 'Title': 'schedule of ' + aid, 'ActiveOn': '1,2,3,4,5,6,7', 'RunAt': '00.00',
                                                                                     'RunTargetSystems': '', 'RunTargetGroups': ''}}]
    payload = json.dumps({'rows': rows, 'done': tenant_tables(), 't2': aid})
    out = tn.srv_php(fixture.SEED_PHP % {'storage': tn.STORAGE}, stdin=payload)
    assert 'seeded' in out, out


def table_rows(page):
    """The audit table of a page as a list of rows, each a list of its six cell bodies (raw HTML) : When, Who, What, About, Detail, Source IP."""
    body = re.search(r'<tbody>(.*?)</tbody>', page, re.S)
    if not body:
        return []
    return [re.findall(r'<td>(.*?)</td>', tr, re.S) for tr in body.group(1).split('<tr>')[1:]]


def row_with(page, text):
    """The one table row whose About cell shows `text` (the seed gives every row its own label)."""
    found = [r for r in table_rows(page) if text in r[3]]
    assert len(found) == 1, '%r: %d rows' % (text, len(found))
    return found[0]


class AuditBase(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        # one seed for the whole file (three classes share it): the audit table is append-only, so seeding twice would double every count
        if not _WORLD:
            cls._seed()
        for k, v in _WORLD.items():
            setattr(cls, k, v)
        cls.admin = tn.Browser().login('b7auda' + RUN.lower())

    @classmethod
    def _seed(cls):
        cls.st = tn.state()
        cls.sys_a, cls.sys_b = 'B7SYSA' + RUN, 'B7SYSB' + RUN
        cls.bench_a, cls.bench_b = 880100 + int(RUN[:3], 16) % 1000, 880200 + int(RUN[:3], 16) % 1000
        cls.sched_a, cls.sched_b = 880300 + int(RUN[:3], 16) % 1000, 880400 + int(RUN[:3], 16) % 1000
        tn.register('b7auda' + RUN.lower(), A)
        tn.register('b7audb' + RUN.lower(), B)
        admin = tn.Browser().login('b7auda' + RUN.lower())
        cls.names = {}
        for level in (2, 3, 10):
            cls.names[level] = 'b7a%d%s' % (level, RUN.lower())
            tn.make_user(admin, cls.names[level], level)
        seed_objects(A, cls.sys_a, cls.bench_a, cls.sched_a)
        seed_objects(B, cls.sys_b, cls.bench_b, cls.sched_b)
        hostile_detail = json.dumps({HOSTILE: HOSTILE, 'plain': 'ok'})
        # A: the newest rows first (the page is newest first); times are far enough apart to be unambiguous
        rows = [
            audit_row(A, '2031-01-01 12:00:00', 'row-root', ip='198.51.100.1', actor_type='root', actor='rootadmin', action='account_setting_set'),
            audit_row(A, '2031-01-01 11:59:00', 'row-console', ip='198.51.100.2', actor_type='user', actor='serveradmin', actor_detail='server console', action='member_added'),
            audit_row(A, '2031-01-01 11:58:00', 'row-wide', ip='198.51.100.3', actor_type='user', actor='serveradmin', action='https_mode_change'),
            audit_row(A, '2031-01-01 11:57:00', 'row-agent', ip='198.51.100.4', actor_type='agent', actor='agent-x', action='agent_enroll_failed'),
            audit_row(A, '2031-01-01 11:56:00', 'row-user', ip='198.51.100.5', actor_type='user', actor='b7auda', action='bench_create'),
            audit_row(A, '2031-01-01 11:55:00', 'row-hostile-' + HOSTILE, ip='198.51.100.6', actor_type='agent', actor=HOSTILE, actor_detail=HOSTILE, action='system_adopt_refused',
                      subject_type='note', subject_id='x', detail=hostile_detail),
            # subject links: what exists in A is linked, what does not (B's ids, a non-number, a missing id) is not
            audit_row(A, '2031-01-01 11:54:00', 'link-sys-A', subject_type='system', subject_id=cls.sys_a),
            audit_row(A, '2031-01-01 11:53:00', 'link-bench-A', subject_type='bench', subject_id=str(cls.bench_a)),
            audit_row(A, '2031-01-01 11:52:00', 'link-sched-A', subject_type='schedule', subject_id=str(cls.sched_a)),
            audit_row(A, '2031-01-01 11:51:00', 'link-sys-B', subject_type='system', subject_id=cls.sys_b),
            audit_row(A, '2031-01-01 11:50:00', 'link-bench-B', subject_type='bench', subject_id=str(cls.bench_b)),
            audit_row(A, '2031-01-01 11:49:00', 'link-sched-B', subject_type='schedule', subject_id=str(cls.sched_b)),
            audit_row(A, '2031-01-01 11:48:00', 'link-bench-bad', subject_type='bench', subject_id='12abc'),
            audit_row(A, '2031-01-01 11:47:00', 'link-sys-missing', subject_type='system', subject_id='NOSUCHSYSTEM'),
        ]
        rows += [audit_row(A, '2030-06-01 10:%02d:00' % i, 'filler-%02d' % i) for i in range(55)]
        rows += [audit_row(B, '2031-01-01 12:30:00', 'B-CANARY-ROW', ip='203.0.113.7', actor='B-CANARY-ACTOR', subject_type='system', subject_id=cls.sys_b),
                 audit_row(B, '2031-01-01 12:31:00', 'B-CANARY-ROW-2', ip='203.0.113.8'),
                 audit_row('', '2031-01-01 12:32:00', 'EMPTYACCT-CANARY', ip='203.0.113.99', actor='EMPTYACCT-CANARY-ACTOR', action='web_login_failed')]
        insert_audit(rows)
        _WORLD.update({k: getattr(cls, k) for k in ('st', 'sys_a', 'sys_b', 'bench_a', 'bench_b', 'sched_a', 'sched_b', 'names')})

    @property
    def total_a(self):
        """How many rows account A has, counted in the database by the test (the account's creation and its three users wrote real rows of their own, besides the seed)."""
        return tn.sql("SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE AccountID='%s'" % A)[0]['n']

    def page(self, b, path=PAGE):
        s, h, body = b.get(path)
        self.assertEqual(s, 200, (path, s))
        return body


class TestAccountAdminView(AuditBase):
    def test_only_the_accounts_own_rows_appear(self):
        page = self.page(self.admin)
        self.assertIn('%d rows' % self.total_a, page, 'the count in the heading is the account\'s own')
        shown = set()
        for n in (1, 2):
            shown |= {re.sub(r'<[^>]+>', '', r[3]).strip() for r in table_rows(self.page(self.admin, PAGE + '/%d' % n))}
        self.assertEqual(len([s for s in shown if 'filler-' in s]), 55, 'every one of the account\'s rows is on page 1 or 2')
        for other in ('B-CANARY', 'EMPTYACCT', '203.0.113.'):
            for n in (1, 2):
                self.assertNotIn(other, self.page(self.admin, PAGE + '/%d' % n), 'another account\'s or the empty account\'s row reached this account')

    def test_k1_only_the_agent_and_the_in_account_user_ip_are_printed(self):
        page = self.page(self.admin)
        for label, ip in (('row-agent', '198.51.100.4'), ('row-user', '198.51.100.5')):
            self.assertIn(ip, row_with(page, label)[5], label + ' keeps its IP: it is the bad-enrollment signal')
        for label, ip in (('row-root', '198.51.100.1'), ('row-console', '198.51.100.2'), ('row-wide', '198.51.100.3')):
            cell = row_with(page, label)[5]
            self.assertIn('in the server audit', cell, label)
            self.assertNotIn(ip, cell, label + ' leaks the operator\'s address')
            self.assertNotIn(ip, page, label + ' leaks the operator\'s address anywhere on the page')

    def test_k2_hostile_text_is_escaped_in_every_column(self):
        page = self.page(self.admin)
        cells = row_with(page, 'row-hostile-')
        escaped = html.escape(HOSTILE)      # &quot;&lt;b&gt;&amp;&#x27;
        who, about, detail = cells[1], cells[3], cells[4]
        self.assertEqual(escaped.count('&lt;b&gt;'), 1)
        for name, cell in (('Actor and ActorDetail', who), ('SubjectLabel', about), ('Detail', detail)):
            self.assertIn('&lt;b&gt;', cell, name)
            self.assertNotIn('<b>', cell, name + ' arrived as a raw tag')
        self.assertEqual(who.count('&lt;b&gt;'), 2, 'Actor and ActorDetail')
        self.assertEqual(detail.count('&lt;b&gt;'), 2, 'the Detail key and the Detail value')
        self.assertIn('plain', detail)
        # the whole page: no raw <b> from the seed anywhere, and the seed's `&` is never a bare ampersand followed by text that could start an entity
        self.assertNotIn('<b>', page)
        self.assertNotRegex(page, r'<b>&')

    def test_subject_links_only_for_a_system_bench_or_schedule_of_this_account(self):
        page = self.page(self.admin)
        want = {'link-sys-A': '?systems/' + self.sys_a, 'link-bench-A': '?benches/%d' % self.bench_a, 'link-sched-A': '?schedules/%d' % self.sched_a}
        for label, href in want.items():
            cell = row_with(page, label)[3]
            self.assertIn('<a href="%s">%s</a>' % (href, label), cell)
        for label in ('link-sys-B', 'link-bench-B', 'link-sched-B', 'link-bench-bad', 'link-sys-missing'):
            self.assertNotIn('<a ', row_with(page, label)[3], label + ' got a link to something that is not this account\'s')
        for gone in (self.sys_b, '?benches/%d' % self.bench_b, '?schedules/%d' % self.sched_b):
            self.assertNotIn('href="?systems/%s"' % gone, page)
            self.assertNotIn('href="' + gone + '"', page)
        self.assertNotIn('?benches/%d"' % self.bench_b, page)
        self.assertNotIn('?schedules/%d"' % self.sched_b, page)

    def test_paging_50_a_page_newest_first_and_a_clamped_page_number(self):
        p1 = self.page(self.admin)
        self.assertEqual(len(table_rows(p1)), 50)
        self.assertIn('Page 1 of 2', p1)
        self.assertIn('href="?account_audit/2" rel="next">Older', p1)
        self.assertNotIn('rel="prev"', p1)
        first = [re.sub(r'<[^>]+>', '', r[3]).strip() for r in table_rows(p1)]
        self.assertTrue(first[0].endswith('row-root'), 'newest first: ' + first[0])
        p2 = self.page(self.admin, PAGE + '/2')
        self.assertEqual(len(table_rows(p2)), self.total_a - 50)
        self.assertIn('Page 2 of 2', p2)
        self.assertIn('href="?account_audit/1" rel="prev">Newer', p2)
        self.assertNotIn('rel="next"', p2)
        # (the account's own real rows, written when the test made it, are dated now (2026): older than every seeded row, so they close the list)
        labels2 = [re.sub(r'<[^>]+>', '', r[3]).strip() for r in table_rows(p2)]
        self.assertFalse(set(first) & set(labels2), 'no row on both pages')
        self.assertIn('filler-', labels2[0], 'page 2 starts with the next-newest rows')
        self.assertNotIn('filler-', labels2[-1], 'the real rows of 2026 come last')
        self.assertNotIn('row-root', ' '.join(labels2))
        for odd, expect in (('abc', 1), ('0', 1), ('-1', 1), ('1.5', 1), ('2', 2), ('3', 2), ('99999999999999999999999', 2), ('%00', 1), ('1%27', 1)):
            with self.subTest(page=odd):
                body = self.page(self.admin, PAGE + '/' + odd)
                self.assertIn('Page %d of 2' % expect, body)
                self.assertNotRegex(body, r'Warning|Notice|Deprecated|Fatal error|Stack trace')

    def test_a_post_changes_nothing(self):
        before = tn.table_hash(A)
        total = tn.sql("SELECT COUNT(*) AS n FROM phoromatic_admin_audit")[0]['n']
        token = self.admin.token('/?settings')
        for fields in ({}, {'token_submit': token}, {'token_submit': token, 'action': 'delete', 'AuditID': '1', 'delete': 'all', 'account_id': B}):
            s, h, body = self.admin.post(PAGE, fields)
            self.assertIn(s, (200, 302, 403, 405), s)
            self.assertNotIn('B-CANARY', body)
        self.assertEqual(tn.table_hash(A), before, 'a POST changed the account\'s rows')
        self.assertEqual(tn.sql("SELECT COUNT(*) AS n FROM phoromatic_admin_audit")[0]['n'], total)

    def test_a_request_value_never_picks_the_account(self):
        # the account is the session's: asking for another account's rows by any name changes nothing
        for extra in ('account_id', 'AccountID', 'aid', 'a', 'tenant'):
            body = self.page(self.admin, PAGE + '/1&%s=%s' % (extra, B))
            self.assertNotIn('B-CANARY', body)
            self.assertIn('%d rows' % self.total_a, body)


class TestWhoMaySee(AuditBase):
    def test_a_level_2_administrator_sees_the_rows(self):
        b = tn.Browser().login(self.names[2])
        self.assertIn('%d rows' % self.total_a, self.page(b))

    def test_a_level_3_user_and_a_viewer_are_refused_with_no_rows(self):
        for level in (3, 10):
            with self.subTest(level=level):
                b = tn.Browser().login(self.names[level])
                for path in (PAGE, PAGE + '/2'):
                    page = self.page(b, path)
                    self.assertIn('This page is for account administrators.', page)
                    self.assertEqual(table_rows(page), [])
                    for text in ('row-root', 'row-agent', 'filler-', '198.51.100.', 'B-CANARY', 'rows.'):
                        self.assertNotIn(text, page)
                self.assertNotIn('?account_audit', self.page(b, '/?main'), 'not in their navigation')

    def test_an_anonymous_visitor_sees_no_rows(self):
        s, h, body = tn.Browser().get(PAGE)
        self.assertNotIn('row-root', body)
        self.assertNotIn('198.51.100.', body)
        self.assertEqual(table_rows(body), [])

    def test_root_is_sent_to_admin(self):
        root = tn.Browser().login_root()
        s, h, body = root.get(PAGE)
        self.assertNotIn('row-root', body)
        self.assertNotIn('198.51.100.', body)
        self.assertEqual(table_rows(body), [])
        loc = h.get('Location') or ''
        self.assertTrue(('admin' in loc) or 'Phoromatic Server Administration' in body, 'root should end on ?admin: %s %s' % (s, loc))


class TestServerAdminSwitchedIn(AuditBase):
    """A server administrator who belongs to account T1 and was added to A sees A's audit when they are switched into A, and T1's when they are not."""
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.sa_name = 'tn1lvl2'
        tn.cli('server-admin-grant', cls.sa_name)
        cls.sa = tn.Browser().login(cls.sa_name)
        s, loc, page = sa_act(cls.sa, 'member_add', account_id=A, user_name=cls.sa_name, level='2')
        assert 'The user was added to the account.' in page, page[:300]

    @classmethod
    def tearDownClass(cls):
        tn.sql_exec("DELETE FROM phoromatic_memberships WHERE AccountID='%s' AND UserID=(SELECT UserID FROM phoromatic_users WHERE UserName='%s')" % (A, cls.sa_name))
        tn.cli('server-admin-revoke', cls.sa_name)

    def test_switched_into_a_they_see_only_as_rows_and_the_member_added_row_has_no_ip(self):
        home = self.page(self.sa)
        self.assertNotIn('row-root', home, 'before the switch they are in their home account')
        s, h, body = self.sa.post('/?r_tenant_switch', {'account_id': A, 'token_submit': self.sa.token('/?settings')})
        self.assertEqual(s, 302)
        page = self.page(self.sa)
        self.assertIn('row-root', page)
        for other in ('B-CANARY', 'EMPTYACCT', '203.0.113.'):
            self.assertNotIn(other, page)
        for ip in ('198.51.100.1', '198.51.100.2', '198.51.100.3'):
            self.assertNotIn(ip, page, 'the server administrator\'s own view hides the operator addresses too')
        # the console's own member_added row for this switch-in (written by the real code path, with the real client address) shows no address either
        real = tn.sql("SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='member_added' AND SourceIP <> '198.51.100.2'" % A)[0]['n']
        self.assertGreaterEqual(real, 1, 'the console wrote a real member_added row for the switch-in')
        shown = [r for r in table_rows(page) + table_rows(self.page(self.sa, PAGE + '/2')) if 'member_added' in r[2]]
        self.assertGreaterEqual(len(shown), 2, 'the seeded row and the real one')
        for r in shown:
            self.assertIn('in the server audit', r[5])
            self.assertNotRegex(r[5], r'\d+\.\d+\.\d+\.\d+')
        self.sa.post('/?r_tenant_switch', {'account_id': self.st['T1']['aid'], 'token_submit': self.sa.token('/?settings')})


class TestRootDeleteRowHidesTheAddress(AuditBase):
    """K1 gap: root removing a disabled system from the Data tools page (?admin_data) is recorded as a root action, so the account page does not print root's address."""
    def test_a_root_system_delete_row_has_no_address_on_the_account_page(self):
        sysid = 'B7RDL' + RUN
        payload = json.dumps({'rows': [{'table': 'phoromatic_systems', 'aid': A, 'canary': False, 'vals': {
            'SystemID': sysid, 'State': -1, 'Title': 'rootdel-sys', 'DeletedOn': None, 'MachineSelfID': 'msi-' + sysid,
            'LastCommunication': '2026-11-01 10:00:00', 'CreatedOn': '2026-11-01 10:00:00'}}], 'done': tenant_tables(), 't2': A})
        self.assertIn('seeded', tn.srv_php(fixture.SEED_PHP % {'storage': tn.STORAGE}, stdin=payload))
        root = tn.Browser().login_root()
        s, h, body = root.post('/?admin_data/delete/system/%s/%s' % (A, sysid), {'token_submit': root.token('/?admin_data')})
        self.assertEqual(s, 200, body[:200])
        rows = tn.sql("SELECT ActorType, SourceIP FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='system_delete' AND SubjectID='%s'" % (A, sysid))
        self.assertEqual(len(rows), 1, rows)
        self.assertEqual(rows[0]['ActorType'], 'root')
        self.assertNotEqual(rows[0]['SourceIP'], '', 'the address is stored (it stays on the server audit)')
        found = None
        for n in range(1, 6):
            page = self.page(self.admin, PAGE + ('' if n == 1 else '/%d' % n))
            hit = [r for r in table_rows(page) if 'rootdel-sys' in r[3]]
            if hit:
                found = (hit[0], page)
                break
        self.assertIsNotNone(found, 'the delete row is on the page')
        self.assertIn('in the server audit', found[0][5])
        self.assertNotIn(rows[0]['SourceIP'], found[0][5])


class TestLevelChangeTakesEffectInTheSameSession(AuditBase):
    """The gate re-reads the membership on every request: an administrator who is demoted, or taken out of the account, through the real
    pages while their browser stays logged in is refused on the very next GET, with no rows and no addresses. No raw SQL changes a level here."""
    REFUSAL = 'This page is for account administrators.'

    def assert_refused(self, page):
        self.assertIn(self.REFUSAL, page)
        self.assertEqual(table_rows(page), [])
        for text in ('row-root', 'row-agent', 'row-user', 'filler-', '198.51.100.', 'B-CANARY', 'rows.'):
            self.assertNotIn(text, page)

    def set_level(self, uid, level):
        self.admin.post('/?users', {'update_user_levels': str(uid), 'admin_level_%s' % uid: str(level), 'token_submit': self.admin.token('/?users')})

    def test_demoted_through_users_the_same_browser_is_refused(self):
        name = 'b7d2%s' % uuid.uuid4().hex[:6]
        uid = tn.make_user(self.admin, name, 2)
        x = tn.Browser().login(name)
        self.assertIn('%d rows' % self.total_a, self.page(x), 'as a level-2 administrator it sees the rows')
        self.assertEqual(tn.sql("SELECT AdminLevel FROM phoromatic_users WHERE UserID='%s'" % uid)[0]['AdminLevel'], 2)
        self.addCleanup(self.set_level, uid, 2)   # restore through the same page
        self.set_level(uid, 3)
        self.assertEqual(tn.sql("SELECT AdminLevel FROM phoromatic_memberships WHERE UserID='%s' AND AccountID='%s'" % (uid, A))[0]['AdminLevel'], 3, 'the demotion really happened')
        self.assert_refused(self.page(x))
        self.assert_refused(self.page(x, PAGE + '/2'))
        self.set_level(uid, 2)
        self.assertIn('%d rows' % self.total_a, self.page(x), 'and back to the rows once restored')

    def test_removed_as_a_member_the_same_browser_is_refused(self):
        # a member whose home is another account (a home membership cannot be removed from here): made in B, added to A by the server console
        name = 'b7rm%s' % uuid.uuid4().hex[:6]
        admin_b = tn.Browser().login('b7audb' + RUN.lower())
        uid = tn.make_user(admin_b, name, 3)
        sa_name = 'tn1lvl2'
        tn.cli('server-admin-grant', sa_name)
        self.addCleanup(tn.cli, 'server-admin-revoke', sa_name)
        sa = tn.Browser().login(sa_name)
        s, loc, page = sa_act(sa, 'member_add', account_id=A, user_name=name, level='2')
        self.assertIn('The user was added to the account.', page)
        x = tn.Browser().login(name)
        s, h, body = x.post('/?r_tenant_switch', {'account_id': A, 'token_submit': x.token('/?settings')})
        self.assertEqual(s, 302)
        self.assertIn('%d rows' % self.total_a, self.page(x), 'switched into A as a level-2 administrator it sees the rows')
        s, h, body = self.admin.post('/?users', {'update_user_levels': '', 'remove_member': str(uid), 'token_submit': self.admin.token('/?users')})
        self.assertEqual(tn.sql("SELECT COUNT(*) AS n FROM phoromatic_memberships WHERE UserID='%s' AND AccountID='%s'" % (uid, A))[0]['n'], 0, 'the membership is gone')
        # the session is moved off the account it is no longer a member of (a redirect) or shown the refusal; either way no rows and no addresses
        s, h, body = x.get(PAGE)
        self.assertIn(s, (200, 302))
        if s == 200:
            self.assert_refused(body)
        else:
            self.assertNotIn('account_audit', h.get('Location') or '', 'not sent back to the audit page')
            self.assertEqual(table_rows(body), [])
            for text in ('row-root', 'filler-', '198.51.100.', 'B-CANARY'):
                self.assertNotIn(text, body)


if __name__ == '__main__':
    unittest.main()
