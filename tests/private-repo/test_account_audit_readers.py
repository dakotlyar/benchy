"""The account audit page readers (phoromatic_admin_audit, B7 W6c): per-account paging, the K1 IP rule and the plain-text detail lines.

Rows are seeded straight into the audit table (it refuses UPDATE and DELETE, so each run uses fresh account ids) and read back through the PHP class
in the server container, the way test_status_classifier.py does. Run through tests/private-repo/run.sh (part of http/all).
"""
import json
import unittest
import uuid

from test_private_repo_tokens import sql_exec
from test_status_classifier import srv_php

RUN = uuid.uuid4().hex[:8]
A = 'QCAUDA' + RUN
B = 'QCAUDB' + RUN
HOSTILE = '"<b>&\''


def seed(aid, when, actor_type, action, ip='192.0.2.10', label='x'):
    stmt = ("INSERT INTO phoromatic_admin_audit (AccountID, EventTime, ActorType, Actor, SourceIP, Action, SubjectLabel) VALUES ('%s', '%s', '%s', 'qc', '%s', '%s', '%s')"
            % (aid, when, actor_type, ip, action, label))
    assert sql_exec(stmt) == 'ok'


def page(aid, offset, limit):
    return srv_php('echo json_encode(phoromatic_admin_audit::page_for_account($in[0], $in[1], $in[2]));', [aid, offset, limit])


class TestPaging(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        for i in range(5):
            seed(A, '2030-01-01 10:00:00', 'user', 'bench_create', label='a-same%d' % i)  # one second, five rows: AuditID breaks the tie
        seed(A, '2030-01-02 10:00:00', 'user', 'bench_create', label='a-newest')
        seed(A, '2029-12-31 10:00:00', 'user', 'bench_create', label='a-oldest')
        seed(B, '2030-01-03 10:00:00', 'user', 'bench_create', label='b-only')
        seed('', '2030-01-04 10:00:00', 'user', 'bench_create', label='empty-account')

    def test_isolation_and_empty_ids(self):
        mine = [r['SubjectLabel'] for r in page(A, 0, 50)]
        self.assertEqual(len(mine), 7)
        self.assertNotIn('b-only', mine)
        self.assertNotIn('empty-account', mine)
        self.assertEqual([r['SubjectLabel'] for r in page(B, 0, 50)], ['b-only'])
        counts = srv_php('echo json_encode(array(phoromatic_admin_audit::count_for_account($in[0]), phoromatic_admin_audit::count_for_account($in[1]), phoromatic_admin_audit::count_for_account(""),'
                         'phoromatic_admin_audit::count_for_account(null), phoromatic_admin_audit::count_for_account(array("x")), phoromatic_admin_audit::count_for_account(12)));', [A, B])
        self.assertEqual(counts, [7, 1, 0, 0, 0, 0])
        self.assertEqual(page('', 0, 50), [], 'rows with AccountID = "" never match')
        self.assertEqual(srv_php('echo json_encode(array(phoromatic_admin_audit::page_for_account(null, 0, 5), phoromatic_admin_audit::page_for_account(array(), 0, 5)));'), [[], []])

    def test_ordering_newest_first_then_highest_id(self):
        rows = page(A, 0, 50)
        self.assertEqual(rows[0]['SubjectLabel'], 'a-newest')
        self.assertEqual(rows[-1]['SubjectLabel'], 'a-oldest')
        self.assertEqual([r['SubjectLabel'] for r in rows[1:6]], ['a-same%d' % i for i in (4, 3, 2, 1, 0)], 'equal times: the later row first')

    def test_limit_and_offset_clamps(self):
        self.assertEqual(len(page(A, 0, 0)), 1, 'limit 0 clamps up to 1')
        self.assertEqual(len(page(A, 0, -9)), 1)
        self.assertEqual(len(page(A, 0, 3)), 3)
        self.assertEqual(len(page(A, 0, 100000)), 7, 'a huge limit is accepted and clamped to 200')
        self.assertEqual(page(A, -5, 2), page(A, 0, 2), 'a negative offset is 0')
        self.assertEqual([r['SubjectLabel'] for r in page(A, 6, 5)], ['a-oldest'])
        self.assertEqual(page(A, 7, 5), [])
        self.assertEqual(page(A, 'abc', 2), page(A, 0, 2))


class TestIPRule(unittest.TestCase):
    OPS = ['member_added', 'member_level_changed', 'member_removed', 'server_admin_joined_tenant', 'server_admin_left_tenant', 'user_disabled', 'user_enabled', 'user_password_reset']
    WIDE = ['client_phone_home_set', 'pts_engine_set', 'https_cert_upload', 'https_mode_change', 'discovery_announce_change', 'v2_allow_http_set', 'v2_mirrors_set', 'tenant_auto_approve_set', 'sso_settings_set']

    def test_k1(self):
        hidden = [{'ActorType': 'root', 'Action': 'bench_create'}] + [{'ActorType': 'console', 'Action': a} for a in self.OPS + self.WIDE]
        hidden += [{'ActorType': 'user', 'Action': 'member_added'}, {'ActorType': 'user', 'Action': 'https_mode_change'}]  # hidden by the action whatever the actor
        shown = [{'ActorType': 'agent', 'Action': 'agent_enroll_failed'}, {'ActorType': 'user', 'Action': 'bench_create'}, {'ActorType': 'user', 'Action': 'user_created'}, {}]
        got = srv_php('echo json_encode(array_map("phoromatic_admin_audit::ip_visible_on_account_page", $in));', hidden + shown)
        self.assertEqual(got, [False] * len(hidden) + [True] * len(shown))

    def test_the_constants_match_the_source(self):
        self.assertEqual(srv_php('echo json_encode(phoromatic_admin_audit::OPERATOR_ACTIONS);'), self.OPS)
        self.assertEqual(srv_php('echo json_encode(phoromatic_admin_audit::SERVER_WIDE);'), self.WIDE)
        self.assertEqual(srv_php('echo json_encode(array_values(array_diff($in, phoromatic_admin_audit::ACTIONS)));', self.OPS), [], 'every operator action exists in ACTIONS')


class TestDetailLines(unittest.TestCase):
    def lines(self, detail, mx=300):
        return srv_php('echo json_encode(phoromatic_admin_audit::detail_lines($in[0], $in[1]));', [detail, mx])

    def test_plain_text_not_escaped(self):
        got = self.lines(json.dumps({HOSTILE: HOSTILE}))
        self.assertEqual(got, [[HOSTILE, HOSTILE, HOSTILE, False]])

    def test_nested_values_are_json(self):
        got = self.lines(json.dumps({'a': {'x': [1, 2], 'y': HOSTILE}, 'n': 5, 'f': False, 'z': None}))
        self.assertEqual(got[0][0], 'a')
        self.assertEqual(json.loads(got[0][1]), {'x': [1, 2], 'y': HOSTILE})
        self.assertEqual([g[1] for g in got[1:]], ['5', 'false', ''])

    def test_invalid_json_and_empty(self):
        self.assertEqual(self.lines('{not json <b>'), [['', '{not json <b>', '{not json <b>', False]])
        self.assertEqual(self.lines('"just a string"'), [['', '"just a string"', '"just a string"', False]])
        self.assertEqual(self.lines(''), [])
        self.assertEqual(srv_php('echo json_encode(phoromatic_admin_audit::detail_lines(null));'), [])

    def test_truncation_is_multibyte_safe_and_before_escaping(self):
        text = 'é中' * 200 + '<'   # 401 characters of 2 and 3 bytes each
        got = self.lines(json.dumps({'k': text}, ensure_ascii=False))[0]
        self.assertEqual(got[1], text)
        self.assertEqual(got[2], text[:300])
        self.assertTrue(got[3])
        exact = self.lines(json.dumps({'k': 'x' * 300}))[0]
        self.assertEqual((len(exact[2]), exact[3]), (300, False))
        self.assertEqual(self.lines(json.dumps({'k': '<b>&' * 10}), 6)[0][2], '<b>&<b')


if __name__ == '__main__':
    unittest.main()
