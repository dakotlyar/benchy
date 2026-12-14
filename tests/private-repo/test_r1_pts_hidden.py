"""R1: the Phoronix (PTS) engine is frozen and hidden. By default its tests and suites are offered only where they are already in use: a schedule
that holds one, a suite that exists, a system the Phoronix client has run on. A server administrator can offer it again (Server settings).

Run through tests/private-repo/run.sh (part of http/all).
"""
import json
import re
import unittest

from bench_helpers import drop_schedule, new_system, schedule, system_row
from test_native_enroll import audit
from test_native_pages import post, tok
from test_private_repo_http import AID, sql
from test_private_repo_tokens import sql_exec
from test_private_repo_web import WebBase

SETTINGS = '/?server_settings'
PROFILE = 'pts/qc-bench-1.0.0'


class TestPtsHidden(WebBase):
    def setUp(self):
        self.offer('hidden')
        self.addCleanup(self.offer, 'hidden')

    def offer(self, value):
        post(self.admin, SETTINGS, {'pts_engine': value}, token=tok(self.admin, SETTINGS))

    def rows(self, sched):
        return [r['TestProfile'] for r in sql("SELECT TestProfile FROM phoromatic_schedules_tests WHERE AccountID='%s' AND ScheduleID=%d" % (AID, sched))]

    def new_schedule(self, with_test):
        msi, sid = new_system()
        sched = schedule(sid)
        self.addCleanup(drop_schedule, sched)
        if not with_test:
            sql_exec("DELETE FROM phoromatic_schedules_tests WHERE AccountID='%s' AND ScheduleID=%d" % (AID, sched))
        return sched

    def test_a_schedule_with_no_phoronix_test_is_offered_none_and_takes_none(self):
        sched = self.new_schedule(False)
        path = '/?schedules/%d' % sched
        page = self.admin.get(path)[2]
        self.assertNotIn('Add A Test', page)
        self.assertNotIn('Add A Suite', page)
        body = post(self.admin, path, {'add_to_schedule_select_test': PROFILE})
        self.assertIn('no longer offered', body)
        self.assertEqual(self.rows(sched), [])
        post(self.admin, path, {'suite_add': 'pts/cpu'})
        self.assertEqual(self.rows(sched), [])

    def test_a_schedule_that_holds_one_stays_editable(self):
        sched = self.new_schedule(True)
        path = '/?schedules/%d' % sched
        page = self.admin.get(path)[2]
        self.assertIn('Add A Test', page)
        self.assertIn('Add A Suite', page)
        post(self.admin, path, {'add_to_schedule_select_test': 'pts/qc-other-1.0.0'})
        self.assertEqual(sorted(self.rows(sched)), [PROFILE, 'pts/qc-other-1.0.0'])

    def test_the_setting_offers_it_again_is_audited_and_is_for_server_administrators(self):
        sched = self.new_schedule(False)
        path = '/?schedules/%d' % sched
        other = self.as_user(2)
        before = len(audit('pts_engine_set', 'pts_engine'))
        post(other, SETTINGS, {'pts_engine': 'offered'}, token=tok(other, '/?systems'))   # their own good token: only the permission refuses it
        self.assertNotIn('Add A Test', self.admin.get(path)[2], 'not a server administrator: nothing changed')
        self.assertEqual(len(audit('pts_engine_set', 'pts_engine')), before)
        self.offer('offered')
        self.assertIn('Add A Test', self.admin.get(path)[2])
        post(self.admin, path, {'add_to_schedule_select_test': PROFILE})
        self.assertEqual(self.rows(sched), [PROFILE])
        self.assertEqual(json.loads(audit('pts_engine_set', 'pts_engine')[-1]['Detail']), {'before': 'hidden', 'after': 'offered'})
        self.offer('hidden')
        self.assertIn('Add A Test', self.admin.get(path)[2], 'it holds one now, so it stays editable')

    def test_suites_an_existing_one_is_saved_a_new_one_is_not(self):
        name = 'r1suite' + self.suffix
        form = lambda title, version: {'suite_title': title, 'suite_version': version, 'suite_description': 'r1', 'test_add[]': 'pts/c-ray-2.0.0', 'test_prefix[]': 'test_option_1_'}
        data = self.admin.get('/?build_suite')[2]
        self.assertIn('"ptsOffered":false', data)
        body = post(self.admin, '/?build_suite', form(name, '1.0.0'))
        self.assertIn('New Phoronix suites are no longer offered', body)
        self.offer('offered')
        self.assertIn('"ptsOffered":true', self.admin.get('/?build_suite')[2])
        self.assertIn('Saved As %s-1.0.0' % name, post(self.admin, '/?build_suite', form(name, '1.0.0')))
        self.offer('hidden')
        edit = '/?build_suite/%s-1.0.0' % name
        self.assertIn('"ptsOffered":true', self.admin.get(edit)[2])
        self.assertIn('Saved As %s-1.0.1' % name, post(self.admin, edit, form(name, '1.0.1')))

    def test_no_new_benchmark_ticket_while_hidden_and_old_ones_stay(self):
        title = 'r1ticket' + self.suffix
        fields = {'benchmark_title': title, 'benchmark_description': 'r1', 'benchmark_identifier': 'r1-ident', 'suite_to_run': 'pts/cpu',
                  'PTS_CONCURRENT_TEST_RUNS': '0', 'TOTAL_LOOP_TIME': '0'}
        made = lambda: [r['TicketID'] for r in sql("SELECT TicketID FROM phoromatic_benchmark_tickets WHERE AccountID='%s' AND Title='%s'" % (AID, title))]
        self.addCleanup(sql_exec, "DELETE FROM phoromatic_benchmark_tickets WHERE AccountID='%s' AND Title='%s'" % (AID, title))
        page = self.admin.get('/?benchmark')[2]
        self.assertIn('name="ticket_engine" value="native"', page)
        self.assertNotIn('Classic (PHP)', page)
        page = self.admin.get('/?benchmark/classic')[2]
        self.assertIn('which is hidden on this server', page)
        self.assertNotIn('name="run_benchmark"', page)
        self.assertIn('which is hidden on this server', post(self.admin, '/?benchmark', fields, token=tok(self.admin, '/?systems')))
        self.assertEqual(made(), [], 'the post is refused too')
        self.offer('offered')
        self.assertIn('Classic (PHP)', self.admin.get('/?benchmark')[2])
        self.assertNotIn('which is hidden on this server', self.admin.get('/?benchmark/classic')[2])
        post(self.admin, '/?benchmark', fields, token=tok(self.admin, '/?systems'))
        self.assertEqual(len(made()), 1)
        self.offer('hidden')
        self.assertIn(title, self.admin.get('/?benchmark/%d' % made()[0])[2], 'an existing ticket is still shown')

    def test_a_system_goes_back_to_phoronix_only_where_its_client_has_run(self):
        msi, sid = new_system()
        path = '/?systems/%s' % sid
        sql_exec("UPDATE phoromatic_systems SET EnginePolicy='native', CoreVersion=NULL WHERE SystemID='%s'" % sid)
        self.assertNotIn('Switch back to the PTS engine', self.admin.get(path)[2])
        self.assertIn('never run', post(self.admin, path, {'native_policy': 'pts'}))
        self.assertEqual(system_row(sid)['EnginePolicy'], 'native')
        sql_exec("UPDATE phoromatic_systems SET CoreVersion=10860 WHERE SystemID='%s'" % sid)
        self.assertIn('Switch back to the PTS engine', self.admin.get(path)[2])
        post(self.admin, path, {'native_policy': 'pts'})
        self.assertIsNone(system_row(sid)['EnginePolicy'])


if __name__ == '__main__':
    unittest.main()
