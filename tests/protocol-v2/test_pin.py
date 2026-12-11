"""The protocol-v2 copy and its PIN (E4.4 C3, server design 11): static, no server needed.

  * PIN names the engine commit the copy came from, and lists every local change as a `local-field:` line;
  * each local field is in v2.schema.json, and the two capability words are named where the schema describes capabilities;
  * the fields of the engine amendment's 4.2 table that this server reads are all either local fields or already in the pinned schema, so a
    field added to one and not the other shows here (the table below is copied from benchy-engine spec/elevated-scheduled.md 4.2, rev 5);
  * the catalog fields (hello_response.catalog, job_test.version) and the two catalog error codes are in the copy;
"""
import json
import os
import re
import unittest

STATIC = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'pts-core', 'static', 'protocol-v2')

# 4.2 of the amendment, protocol v2 rows the server uses (message, field): C3's four and C4's end_request.deferred_kind
AMENDMENT_ROWS = {('hello_request.engine', 'not_set_up_reason'), ('catalogue_test', 'admin'), ('poll_request', 'ready_for_approval'), ('poll_response', 'hold_detail'), ('end_request', 'deferred_kind')}
CAPABILITY_WORDS = ('elevation_unattended', 'elevation_desktop')


def pin():
    with open(os.path.join(STATIC, 'PIN')) as f:
        return f.read()


def schema():
    with open(os.path.join(STATIC, 'v2.schema.json')) as f:
        return json.load(f)


def walk(node, path):
    for key in path.split('.'):
        node = node[key]
    return node


class TestPin(unittest.TestCase):
    def test_pin_names_the_engine_tag_and_its_commit(self):
        text = pin()
        self.assertRegex(text, r'^Copied from the benchy-engine repository, tag v0\.6\.0 \(commit [0-9a-f]{40}\)')
        self.assertNotIn('TODO', text)

    def test_every_local_field_in_pin_is_in_the_schema(self):
        fields = re.findall(r'^local-field: (\S+) (\S+)$', pin(), re.M)
        self.assertEqual(len(fields), 5, fields)
        doc = schema()
        for file, path in fields:
            self.assertEqual(file, 'v2.schema.json')
            self.assertTrue(walk(doc, path).get('description', '').startswith('Local change'), path)

    def test_the_local_definition_for_server_discovery_is_in_the_schema(self):
        self.assertEqual(re.findall(r'^local-def: (\S+) (\S+)$', pin(), re.M), [('v2.schema.json', '$defs.server_info'), ('v2.schema.json', '$defs.local_result_response'), ('v2.schema.json', '$defs.catalog_list_response'), ('v2.schema.json', '$defs.suites_response'), ('v2.schema.json', '$defs.loop_report_request'), ('v2.schema.json', '$defs.loop_report_response')])
        node = walk(schema(), '$defs.server_info')
        self.assertTrue(node['description'].startswith('Local change'))
        self.assertEqual(sorted(node['required']), ['join_codes', 'name', 'product', 'protocol', 'tls', 'version'])

    def test_the_local_result_definition_and_fields_are_in_the_schemas(self):
        node = walk(schema(), '$defs.local_result_response')
        self.assertTrue(node['description'].startswith('Local change'))
        self.assertEqual(sorted(node['required']), ['duplicate', 'origin'])
        self.assertEqual(node['properties']['origin']['enum'], ['local', 'job'])
        codes = schema()['$defs']['server_error_code']['enum']
        for code in ('local_results_off', 'run_conflict'):
            self.assertIn(code, codes)
        with open(os.path.join(STATIC, 'result-v1.schema.json')) as f:
            result = json.load(f)['$defs']
        for node in (result['run']['properties']['machine_id'], result['run']['properties']['ran_by'], result['result_entry']['properties']['source']):
            self.assertTrue(node['description'].startswith('Local change'))
        for name in ('machine_id', 'ran_by'):
            self.assertNotIn(name, result['run']['required'])
        self.assertNotIn('source', result['result_entry']['required'])

    def test_the_local_property_for_join_codes_is_in_the_schema(self):
        self.assertEqual(re.findall(r'^local-prop: (\S+) (\S+)$', pin(), re.M), [('v2.schema.json', '$defs.enroll_request.properties.join_code'), ('v2.schema.json', '$defs.hello_response.properties.engine'),
                          ('v2.schema.json', '$defs.hello_response.properties.catalog.properties.tiers.items.properties.title'),
                          ('v2.schema.json', '$defs.suites_response.properties.suites.items.properties.loop'),
                          ('v2.schema.json', '$defs.job.properties.loop_start'), ('v2.schema.json', '$defs.hello_request.properties.may_restart'),
                          ('v2.schema.json', '$defs.end_request.properties.loop'), ('v2.schema.json', '$defs.loop_report_request.properties.start_job')])
        node = walk(schema(), '$defs.enroll_request')
        self.assertTrue(node['properties']['join_code']['description'].startswith('Local change'))
        self.assertEqual(node['properties']['join_code']['pattern'], '^[0-9A-HJKMNP-TV-Z]{10}$')
        self.assertNotIn('code', node['required'])
        self.assertEqual(node['oneOf'], [{'required': ['code']}, {'required': ['join_code']}])

    def test_the_local_property_for_the_engine_on_offer_is_in_the_schema(self):
        node = walk(schema(), '$defs.hello_response')
        self.assertNotIn('engine', node['required'])
        avail = node['properties']['engine']['properties']['available']
        self.assertEqual(avail['required'], ['version', 'sequence'])

    def test_the_named_catalog_definition_and_title_are_in_the_schema(self):
        defs = schema()['$defs']
        node = defs['catalog_list_response']
        self.assertTrue(node['description'].startswith('Local change'))
        self.assertEqual(node['properties']['catalog'], {'$ref': '#/$defs/hello_response/properties/catalog'})
        item = defs['hello_response']['properties']['catalog']['properties']['tiers']['items']
        self.assertEqual(item['properties']['tier']['pattern'], '^[a-z][a-z0-9]{1,23}$')
        self.assertEqual(item['properties']['title']['maxLength'], 40)
        self.assertNotIn('title', item['required'])

    def test_the_account_suites_definition_is_in_the_schema(self):
        node = walk(schema(), '$defs.suites_response')
        self.assertTrue(node['description'].startswith('Local change'))
        self.assertEqual(node['required'], ['suites'])
        self.assertEqual(node['properties']['suites']['maxItems'], 200)
        suite = node['properties']['suites']['items']
        self.assertEqual(sorted(suite['required']), ['description', 'id', 'members', 'revision', 'title'])
        self.assertEqual(suite['properties']['members']['maxItems'], 50)
        self.assertEqual(sorted(suite['properties']['members']['items']['required']), ['confirmed', 'options', 'ref', 'version'])
        self.assertNotIn('elevated', suite['properties'])

    def test_the_baseline_mode_definitions_are_in_the_schema(self):
        defs = schema()['$defs']
        request = defs['loop_report_request']
        self.assertTrue(request['description'].startswith('Local change'))
        self.assertEqual(sorted(request['required']), ['kind', 'phase', 'planned', 'suite', 'v'])
        self.assertEqual(request['properties']['kind']['enum'], ['restart', 'session'])
        self.assertEqual(request['properties']['phase']['enum'], ['checking', 'settling', 'running', 'cooling', 'sending', 'countdown', 'restarting', 'paused', 'ended'])
        self.assertIn('outcome_reason', request['properties'])
        self.assertIn('outcome_reason', pin())
        self.assertEqual(defs['loop_report_response']['required'], ['cancel'])
        suite = defs['suites_response']['properties']['suites']['items']
        self.assertNotIn('loop', suite['required'])
        self.assertTrue(suite['properties']['loop']['description'].startswith('Local change'))

    def test_the_loop_start_fields_are_in_the_schema(self):
        defs = schema()['$defs']
        self.assertEqual(defs['job']['properties']['kind']['enum'], ['schedule', 'loop_start'])
        self.assertNotIn('minItems', defs['job']['properties']['tests'])
        # only a loop_start job may name no test: the oneOf is a loop_start job, or a schedule job with at least one test
        one_of = defs['job']['oneOf']
        self.assertEqual(len(one_of), 2)
        self.assertEqual(one_of[0]['properties']['kind'], {'const': 'loop_start'})
        self.assertEqual(one_of[1]['properties'], {'kind': {'const': 'schedule'}, 'tests': {'minItems': 1}})
        self.assertIn('for `loop_start` only', pin())
        self.assertNotIn('loop_start', defs['job']['required'])
        self.assertEqual(defs['job']['properties']['loop_start']['required'], ['suite_id', 'revision'])
        self.assertTrue({'loop_started', 'refused'} <= set(defs['end_request']['properties']['status']['enum']))
        for name, field in (('hello_request', 'may_restart'), ('end_request', 'loop'), ('loop_report_request', 'start_job')):
            self.assertNotIn(field, defs[name]['required'])
            self.assertTrue(defs[name]['properties'][field]['description'].startswith('Local change'))
        self.assertIn('server_loop_start_v1', defs['engine']['properties']['capabilities']['description'])

    def test_the_local_fields_are_the_amendment_rows_and_no_others(self):
        local = {tuple(re.sub(r'^\$defs\.|\.properties', '', p).rsplit('.', 1)) for _, p in re.findall(r'^local-field: (\S+) (\S+)$', pin(), re.M)}
        self.assertEqual({('hello_request.engine' if a == 'engine' else a, b) for a, b in local}, AMENDMENT_ROWS)

    def test_the_capability_words_are_named_in_pin_and_in_the_schema(self):
        description = schema()['$defs']['engine']['properties']['capabilities']['description']
        for word in CAPABILITY_WORDS + ('catalog_v1', 'account_suites_v1'):
            self.assertIn(word, description)
        for word in CAPABILITY_WORDS:
            self.assertIn(word, pin())

    def test_the_catalog_fields_and_codes_the_engine_pins_are_here(self):
        defs = schema()['$defs']
        self.assertIn('catalog', defs['hello_response']['properties'])
        self.assertIn('version', defs['job_test']['properties'])
        for name in ('v2.schema.json', 'result-v1.schema.json'):
            with open(os.path.join(STATIC, name)) as f:
                text = f.read()
            self.assertIn('catalog_refused', text, name)
            self.assertIn('catalog_state_corrupt', text, name)

    def test_the_local_fields_have_the_shapes_of_the_amendment_and_are_all_optional(self):
        defs = schema()['$defs']
        admin = defs['catalogue_test']['properties']['admin']
        self.assertEqual(set(admin['properties']), {'elevated_run', 'machine_install', 'accepted_versions', 'installed'})
        self.assertEqual(defs['poll_request']['properties']['ready_for_approval']['required'], ['schedule_id'])
        self.assertEqual(set(defs['poll_response']['properties']['hold_detail']['properties']), {'kind', 'tests', 'fix'})
        self.assertNotIn('ready_for_approval', defs['poll_request']['required'])
        self.assertNotIn('hold_detail', defs['poll_response']['required'])
        self.assertNotIn('deferred_kind', defs['end_request']['required'])
        self.assertIn('deferred_kind', defs['end_request']['properties'])


if __name__ == '__main__':
    unittest.main()
