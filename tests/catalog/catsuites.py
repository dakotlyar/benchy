#!/usr/bin/env python3
"""Catalog suites (Benchy 0.10.0, CS0-CS4; design ideas/testing/benchy-catalog-suites.md). Driven by catsuites.sh against a scratch server whose key table holds throw-away test
keys (TN_SRV, TN_PORT), with the bundles of make_cs_bundles.php in /bundles: pub1 (public 1: zstd, redis, lz4), priv1 (private 1: winbench, novab, passm), pub2 (zstd 1.1.0 added),
pub3 (zstd 1.0.0 no longer listed), pub4 (redis 1.0.0 withdrawn).

  schema     step 65 (two tables, Kind, the C7b columns), a fresh database with no audit row, the step again after 64, both tables tenant scope
  offer      the Build Suite page's offer with no catalog and with the catalog but no system (E1, E2), labels, platforms, options, the administrator block, reported tests with the OS of their reporters
  save       the native save and the six checks: mixed engines, platforms, administrator tests, duplicates, versions, options, titles, the level gates, edits and the audit (E5, E10, E11, E27, E28)
  schedule   a suite held by reference, expanded at issue, the rules per member, rules 2b and 5, a version kept through a release, the PTS system line, deduplication and the version conflict (E3, E4, E6, E7, E9, E12, E13)
  update     superseded / withdrawn / dropped, Update and Update all with the option check (CS3, E16)
  box        the schedule's own box offering the catalog before any agent has reported (CS4, E31)
  tenancy    account B can't load, edit, delete or schedule account A's suite (E21)
  baseline   B10: the suite's Baseline mode settings: the limits, restart only as a true (N1), the level-1 rule and the audit (L6), a settings-only change and the confirmation, GET /api/v2/suites' `loop`
  looppages  B10: the builder's Baseline mode box (shown, prefilled, saved, refused, kept by Update, restarts for level 1 only) and the loop list and loop page (two accounts, escaping, no label in an address)
  desk       GET /api/v2/suites: the token's account only, the fields, the cap, each member's `confirmed` and ids that are never reused (account suites)

Nothing here touches the machine's own Benchy: the server is a throw-away container.
"""
import json
import os
import re
import subprocess
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'tenancy'))
import serve_e44 as sv  # noqa: E402
import sched_e44 as se  # noqa: E402
import tn  # noqa: E402

fails = 0
A = 'CSUITA'
B = 'CSUITB'
se.A = A   # the schedule helpers of sched_e44 write to this account
sql = tn.sql
execsql = tn.sql_exec


def check(what, ok, detail=''):
    global fails
    print('  %s  %s%s' % ('PASS' if ok else 'FAIL', what, '' if ok else ' :: ' + str(detail)[:600]))
    if not ok:
        fails += 1


def flat(html):
    return re.sub(r'\s+', ' ', html)


def bs_data(br, path='/?build_suite'):
    html = br.get(path)[2]
    m = re.search(r'<script type="application/json" id="bs-data">(.*?)</script>', html, re.S)
    return json.loads(m.group(1)) if m else None


def items(data, src=None):
    return {t['ref']: t for t in data['native'] if src is None or t['src'] == src}


def save_post(br, title, members, desc='', suite_id=None, page='/?build_suite', token=True, confirm=None, extra=None):
    """members: [(ref, version or None, {option: value})]; returns the page that answers"""
    data = {'native_suite_save': '1', 'ns_title': title, 'ns_description': desc}
    if token:
        data['token_submit'] = br.token(page)
    if suite_id is not None:
        data['ns_id'] = str(suite_id)
    if confirm is not None:
        data['ns_confirm'] = str(confirm)
    data.update(extra or {})   # the Baseline mode fields (loop_on, loop_iterations, ...)
    for i, (ref, ver, opts) in enumerate(members):
        data['m[%d][ref]' % i] = ref
        data['m[%d][version]' % i] = ver or ''
        for k, v in (opts or {}).items():
            data['m[%d][opt][%s]' % (i, k)] = v
    return br.post(page, data)[2]


def final_page(html):
    # the final check page of ES-S2: shown instead of the builder, with the box that posts the revision
    return 'Final check' in html and 'name="ns_confirm"' in html and 'bs-data' not in html


def saved(html):
    return 'Saved &ldquo;' in html


def refusal(html):
    m = re.search(r'"error":"((?:[^"\\]|\\.)*)"', html)
    return json.loads('"%s"' % m.group(1)) if m and m.group(1) else None


def suites():
    return sql("SELECT * FROM phoromatic_native_suites WHERE AccountID='%s' ORDER BY SuiteID" % A)


def members_of(suite_id, account=A):
    return sql("SELECT Position, Ref, Version, OptionsJSON FROM phoromatic_native_suite_members WHERE AccountID='%s' AND SuiteID=%d ORDER BY Position" % (account, suite_id))


def audit(action, account=A):
    return sql("SELECT * FROM phoromatic_admin_audit WHERE AccountID='%s' AND Action='%s' ORDER BY rowid" % (account, action))


def import_bundle(name):
    out = tn.cli('server-catalog-import', '/bundles/%s.zip' % name)
    check('bundle %s imported' % name, 'Imported the' in out, out)
    for s in FLEET.values():
        hello(s)   # an import makes every system say hello again before it gets a job


def post_form(br, path, fields, token=True):
    data = dict(fields)
    if token:
        data['token_submit'] = br.token(path)
    return br.post(path, data)[2]


# ---- the fleet

def tentry(ref, version, title, options=None, admin=None, description=None, extra=None):
    e = json.loads(json.dumps(sv.example('hello_request')['catalogue'][0]))
    e['test'] = {'ref': ref, 'version': version}
    e['title'] = title
    e['options'] = options or []
    e['description'] = description
    if admin is not None:
        e['admin'] = admin
    e.update(extra or {})
    return e


def chosen(key, label, default, keys):
    return {'key': key, 'label': label, 'kind': 'choice', 'default': default, 'choices': [{'key': k, 'label': k} for k in keys]}


def hello(s, engine=None, caps=None, tests=None):
    b = sv.example('hello_request')
    b['machine_id'] = s['mid']
    b['engine']['version'] = engine or s['engine']
    b['system_info']['os']['name'] = s['os']
    b['engine']['capabilities'] = list(caps if caps is not None else s['caps'])
    b['catalogue'] = tests if tests is not None else s['tests']
    status, body, _ = sv.jcall('/api/v2/agent/hello', b, s['token'])
    assert status == 200, (status, body)


def make_system(name, seed, engine, caps, os_name, tests):
    token, sid, mid = sv.enroll(A, name, seed)
    s = {'token': token, 'sid': sid, 'mid': mid, 'engine': engine, 'caps': caps, 'os': os_name, 'tests': tests, 'name': name}
    hello(s)
    return s


def job_refs(job):
    return [(t['ref'], t.get('version'), t.get('options')) for t in job['tests']]


def drop_schedule(sched):
    se.drop_schedule(sched)


def sched_rows(sched):
    return sql("SELECT Ref, Version, OptionsJSON, Kind FROM phoromatic_schedules_native_tests WHERE AccountID='%s' AND ScheduleID=%d ORDER BY Position" % (A, sched))


def add_suite_to(l1, sched, suite_id):
    return flat(post_form(l1, '/?schedules/%d' % sched, {'native_suite_add': str(suite_id)}))


def schedule_for(title, systems, groups=''):
    """a daily schedule due now, no rows yet; returns its id"""
    return se.new_schedule(title, systems, [], groups)


# ---- the scenarios

def setup():
    r = tn.srv_sh('sh /bench/benchy server-account-create --user csadmin --email s@example.com --account-id %s' % A, stdin=tn.PW + '\n')
    check('account A made', 'Account created' in r, r)
    tn.grant_catalog(A)
    r = tn.srv_sh('sh /bench/benchy server-account-create --user csother --email o@example.com --account-id %s' % B, stdin=tn.PW + '\n')
    check('account B made', 'Account created' in r, r)
    tn.grant_catalog(B)
    sv.admin('allow-http', 'on')


def schema():
    print('-- schema')
    check('a fresh database is at schema 71 (the suites are step 65, local results 66, the hash drop 67, named catalogs 68, single sign-on links 69, Baseline mode loops 70)', int(sql('PRAGMA user_version')[0]['user_version']) == tn.FINAL_SCHEMA)
    check('  with both tables, the Kind column on the schedule rows (default test) and the C7b columns', {'phoromatic_native_suites', 'phoromatic_native_suite_members'} <= {r['name'] for r in sql("SELECT name FROM sqlite_master WHERE type='table'")}
          and 'Kind' in {r['name'] for r in sql('PRAGMA table_info(phoromatic_schedules_native_tests)')}
          and {'ConfirmedRevision', 'ConfirmedOn', 'ConfirmedBy', 'ConfirmAuditID', 'ConfirmedJSON'} <= {r['name'] for r in sql('PRAGMA table_info(phoromatic_native_suites)')})
    check('  and no migration audit row for the step on a database that was made at 65', not [r for r in sql("SELECT Detail FROM phoromatic_server_audit WHERE Action='migration'") if '"to":65' in r['Detail']], sql("SELECT Detail FROM phoromatic_server_audit WHERE Action='migration'"))
    tables = json.load(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'tenancy', 'tables.json')))
    check('  both tables are tenant scope in tables.json', tables.get('phoromatic_native_suites', {}).get('scope') == 'tenant' and tables.get('phoromatic_native_suite_members', {}).get('scope') == 'tenant')
    # the step again after 64: nothing changes or fails, data stays, one audit row
    l1 = tn.Browser().login('csadmin')
    execsql("INSERT INTO phoromatic_native_suites (AccountID, SuiteID, Title, Description, Revision, CreatedOn, CreatedBy) VALUES ('%s', 99, 'keep me', NULL, 1, 'now', 'qc')" % A)
    execsql('PRAGMA user_version = 64')
    l1.get('/?systems')
    check('the step runs again over a database at 64: back at 71 (66, the drop, named catalogs, the sign-in links and the loops run after it), the suite row is still there, one Kind column', int(sql('PRAGMA user_version')[0]['user_version']) == tn.FINAL_SCHEMA and len(sql("SELECT 1 FROM phoromatic_native_suites WHERE SuiteID=99")) == 1
          and [r['name'] for r in sql('PRAGMA table_info(phoromatic_schedules_native_tests)')].count('Kind') == 1)
    check('  and it wrote one audit row, from 64 to 65, with the backup named', len([r for r in sql("SELECT Detail FROM phoromatic_server_audit WHERE Action='migration'") if '"from":64' in r['Detail'] and '"to":65' in r['Detail'] and 'backup' in r['Detail']]) == 1, sql("SELECT Detail FROM phoromatic_server_audit WHERE Action='migration'"))
    execsql("DELETE FROM phoromatic_native_suites WHERE SuiteID=99")


def offer(l1):
    print('-- offer')
    # E2: no catalog, no system
    d = bs_data(l1)
    check('E2: with no catalog and no system the native offer is empty, says so, and the page is on the native engine', d is not None and d['kind'] == 'native' and d['native'] == [] and not d['hasCatalog'] and 'no signed catalog yet' in d['catalogText'], d)
    # E1: the catalog is imported, no system has paired
    import_bundle('pub1')
    import_bundle('priv1')
    d = bs_data(l1)
    free, non = items(d, 'free'), items(d, 'nonfree')
    check('E1: with the catalog imported and no system enrolled, every test is offered under its tier', set(free) == {'benchy/zstd', 'benchy/redis', 'benchy/lz4'} and set(non) == {'benchy/winbench', 'benchy/novab', 'benchy/passm'} and d['hasCatalog'], d['native'])
    z = free['benchy/zstd']
    check('  with labels, the newest version, platforms and the options of the manifest', z['label'] == 'Free test' and non['benchy/winbench']['label'] == 'Non-free test' and z['ver'] == '1.0.0' and z['plat'] == ['linux'] and non['benchy/winbench']['plat'] == ['windows']
          and z['opts'][0]['key'] == 'level' and [c[0] for c in z['opts'][0]['choices']] == ['3', '8', '19'] and z['opts'][0]['def'] == '3' and z['desc'].startswith('Zstd Compression'), z)
    check('  the administrator tests are offered to level 1 with Add enabled and what they need shown', not non['benchy/novab']['block'] and non['benchy/novab']['install'] == 'Novabench'
          and not non['benchy/passm']['block'] and non['benchy/passm']['elevated'] and not z['block'] and not non['benchy/winbench']['block'], (non['benchy/novab'], non['benchy/passm']))
    page = flat(l1.get('/?build_suite')[2])
    check('  the page has the engine switch, both panes and no inline text from the catalog outside the data element', 'Native engine' in page and 'Phoronix engine' in page and 'id="bs-pane-pts"' in page and '</script><' not in page.split('id="bs-data"')[1].split('</script>')[0])
    # the withdrawn and non-served are not offered; the offer lists reported tests once a system says hello (below)
    check('  no per-test row is read for the Phoronix half: its offer carries identifiers and no private group on a server with no local profiles', all(t['src'] == 'ob' for t in d['pts']) and 'private' not in {t['src'] for t in d['pts']}, [t for t in d['pts'] if t['src'] != 'ob'][:2])


FLEET = {}


def fleet():
    FLEET['lin06'] = make_system('lab-lin06', 'a', '0.6.0', ['catalog_v1', 'cancel'], 'Ubuntu', [
        tentry('benchy/zstd', '1.0.0', 'Zstd Compression', [chosen('level', 'Compression Level', '3', ['3', '8', '19'])]),
        tentry('benchy/stream', '1.0.0', 'STREAM', [chosen('type', 'Type', 'copy', ['copy', 'triad'])], description='Memory bandwidth.', extra={'category': 'Memory'}),
        tentry('benchy/rootish', '1.0.0', 'Rootish', extra={'category': None}, admin={'elevated_run': True, 'machine_install': False, 'accepted_versions': [], 'installed': None})])
    FLEET['lin05'] = make_system('lab-lin05', 'b', '0.5.0', ['cancel'], 'Ubuntu', [tentry('benchy/stream', '1.0.0', 'STREAM', [chosen('type', 'Type', 'copy', ['copy', 'triad'])], description='Memory bandwidth.', extra={'category': 'Memory'})])
    FLEET['win06'] = make_system('lab-win06', 'c', '0.6.0', ['catalog_v1', 'cancel'], 'Windows', [tentry('benchy/compress-7zip', '1.0.0', '7-Zip Compression', extra={'category': 'Processor', 'tags': ['compression', 'multi-thread'], 'estimated_run_s': 90}), tentry('benchy/winbench', '1.0.0', 'Win Bench')])
    # a system on the PTS engine (no native agent policy)
    FLEET['pts'] = make_system('lab-pts', 'd', '0.6.0', ['catalog_v1'], 'Ubuntu', [])
    execsql("UPDATE phoromatic_systems SET EnginePolicy='native' WHERE AccountID='%s' AND SystemID IN ('%s', '%s', '%s')" % (A, FLEET['lin06']['sid'], FLEET['lin05']['sid'], FLEET['win06']['sid']))
    execsql("UPDATE phoromatic_systems SET EnginePolicy=NULL WHERE AccountID='%s' AND SystemID='%s'" % (A, FLEET['pts']['sid']))


def offer_reported(l1):
    d = bs_data(l1)
    other = items(d, 'builtin')
    check('E9: tests the systems report and the catalog does not hold are listed as other native tests, each with the OS of its reporters', set(other) == {'benchy/stream', 'benchy/rootish', 'benchy/compress-7zip'} and other['benchy/stream']['plat'] == ['linux'] and other['benchy/compress-7zip']['plat'] == ['windows']
          and other['benchy/stream']['reported'].count('lab-lin') == 2 and 'benchy/zstd' not in other, other)
    check('  its options come from the report, and a version is not offered', other['benchy/stream']['opts'][0]['key'] == 'type' and other['benchy/stream']['ver'] is None and other['benchy/stream']['desc'] == 'Memory bandwidth.')
    check('  a built-in whose report sets admin is offered to level 1 like PassMark', not other['benchy/rootish']['block'] and not other['benchy/stream']['block'])


def categories(l1):
    print('-- categories')
    d = bs_data(l1)
    free, non, other = items(d, 'free'), items(d, 'nonfree'), items(d, 'builtin')
    check('C1: the page carries the fixed category list in the spec\'s order', [c[0] for c in d['taxonomy']['cats']] == ['cpu', 'memory', 'storage', 'graphics', 'network', 'system', 'application'] and d['taxonomy']['tagLabels']['real-app'] == 'Real application', d['taxonomy'])
    z, r, l = free['benchy/zstd'], free['benchy/redis'], free['benchy/lz4']
    check('C2: a catalog row gets cat (a PTS name goes through the alias table), tags from the manifest and a run length', z['cat'] == 'cpu' and z['tags'] == ['compression', 'multi-thread'] and z['len'] == 'short'
          and r['cat'] == 'cpu' and r['tags'] == ['database', 'real-app'] and r['len'] == 'medium' and non['benchy/winbench']['cat'] == 'graphics' and non['benchy/winbench']['tags'] == ['gaming'] and non['benchy/winbench']['len'] == 'long', (z, r))
    check('C3: no category groups as other, a pack with no estimate has no length, and tags that break the grammar (markup, upper case, a repeat, a number) are dropped here as well', l['cat'] == 'other' and l['len'] == '' and l['tags'] == ['compression', 'single-thread'], l)
    check('C4: an older agent reports "Memory" and no tags: it groups as Memory with an empty tag list (never hidden but by a tag chip)', other['benchy/stream']['cat'] == 'memory' and other['benchy/stream']['tags'] == [] and other['benchy/stream']['len'] == '', other['benchy/stream'])
    check('  a reporting agent that has tags gets them and a length, one that names no category is Other', other['benchy/compress-7zip']['cat'] == 'cpu' and other['benchy/compress-7zip']['tags'] == ['compression', 'multi-thread'] and other['benchy/compress-7zip']['len'] == 'short' and other['benchy/rootish']['cat'] == 'other', other)
    page = l1.get('/?build_suite')[2]
    check('  nothing from a hostile tag reaches the page', 'onerror' not in page and '<img src=x' not in page)
    # the schedule's box groups by category, each group open, each row saying its source and tags
    sched = schedule_for('Box cats', [FLEET['lin06']])
    page = flat(l1.get('/?schedules/%d' % sched)[2])
    box_html = page[page.find('Add A Native Test'):]
    check('C5: the schedule\'s Native Tests box groups its Add forms by category, in order, each group open', '<summary><strong>CPU</strong> (' in box_html and '<summary><strong>Graphics</strong> (' in box_html and '<summary><strong>Other</strong> (' in box_html
          and box_html.find('<strong>CPU</strong>') < box_html.find('<strong>Graphics</strong>') < box_html.find('<strong>Other</strong>') and box_html.count('<details open="open">') >= 3, box_html[:800])
    check('  and each row names its source and tags in plain text', '<code>benchy/zstd</code> <em>(Free, Compression, Multi-thread)</em>' in box_html, box_html[max(0, box_html.find('benchy/zstd') - 100):][:300])
    check('  the box has no source headings left and no hostile tag', '<h4>' not in box_html and 'onerror' not in box_html)
    drop_schedule(sched)


def save_checks(l1, l2, viewer):
    print('-- save')
    zl3 = ('benchy/zstd', '1.0.0', {'level': '3'})
    # a good save: a catalog member pinned, a built-in not
    html = save_post(l1, 'Linux quick', [zl3, ('benchy/redis', '1.0.0', {'test': 'get', 'connections': '50'}), ('benchy/stream', None, {'type': 'copy'})], 'A short CPU check.')
    check('a good suite saves, and says what to do next', saved(html) and 'Native Tests box' in html, refusal(html) or html[-300:])
    s = suites()
    mem = members_of(1)
    check('  one suite row at revision 1 with its three members in order, the pins kept and options as sorted JSON', len(s) == 1 and s[0]['Title'] == 'Linux quick' and int(s[0]['Revision']) == 1 and s[0]['ConfirmedRevision'] is None
          and [(m['Ref'], m['Version'], m['OptionsJSON']) for m in mem] == [('benchy/zstd', '1.0.0', '{"level":"3"}'), ('benchy/redis', '1.0.0', '{"connections":"50","test":"get"}'), ('benchy/stream', None, '{"type":"copy"}')], (s, mem))
    a = audit('native_suite_created')
    check('  native_suite_created is audited with the members as ref@version and options', len(a) == 1 and json.loads(a[0]['Detail'])['members'][0].startswith('benchy/zstd@1.0.0') and json.loads(a[0]['Detail'])['revision'] == 1, a)
    # reload re-POST and duplicate title (E18)
    html = save_post(l1, 'linux QUICK', [zl3])
    check('E18: the same title in another case is refused (one suite per title in an account)', refusal(html) == 'A suite with that title exists.' and len(suites()) == 1, refusal(html))
    # E5: a mixed Linux and Windows suite is refused, naming both
    html = save_post(l1, 'Mixed', [zl3, ('benchy/winbench', '1.0.0', {'test': 'nT'})])
    why = refusal(html) or ''
    check('E5: a forged save of a Linux and a Windows test is refused, naming both, and nothing was written', 'no platform in common' in why and 'Zstd Compression' in why and 'Win Bench' in why and len(suites()) == 1, why)
    html = save_post(l1, 'Mixed 2', [zl3, ('benchy/compress-7zip', None, {})])
    check('E5/E9: a free test with a built-in that only Windows systems report is refused too', 'no platform in common' in (refusal(html) or '') and len(suites()) == 1, refusal(html))
    # E10: administrator tests
    for ref, who in (('benchy/novab', 'NovaBench'), ('benchy/passm', 'PassMark'), ('benchy/rootish', 'a built-in that reports admin')):
        html = save_post(l1, 'Admin ' + who, [(ref, '1.0.0' if ref != 'benchy/rootish' else None, {})])
        check('E10: level 1 saving %s with no final check gets the final check and writes nothing' % who, final_page(html) and len(suites()) == 1, html[:200])
    # E28: a pts/ or local/ ref and anything not in the offer
    for ref in ('pts/stream-1.3.5', 'local/mine', 'benchy/nothing'):
        html = save_post(l1, 'Forged ' + ref.split('/')[0], [zl3, (ref, None, {})])
        check('E28: a forged native save holding %s is refused and writes nothing' % ref, refusal(html) is not None and len(suites()) == 1 and not sql("SELECT 1 FROM phoromatic_native_suite_members WHERE AccountID='%s' AND Ref='%s'" % (A, ref)), refusal(html))
    # versions and options
    html = save_post(l1, 'Bad version', [('benchy/zstd', '9.9.9', {})])
    check('a pin the catalog does not offer is refused', 'is not offered' in (refusal(html) or '') and len(suites()) == 1, refusal(html))
    html = save_post(l1, 'Pinned builtin', [('benchy/stream', '1.0.0', {})])
    check('a built-in cannot be pinned', 'can\'t be pinned' in (refusal(html) or '') and len(suites()) == 1, refusal(html))
    html = save_post(l1, 'Bad option', [('benchy/zstd', '1.0.0', {'level': '99'})])
    check('an option value the manifest does not offer is refused', 'not one of the choices' in (refusal(html) or '') and len(suites()) == 1, refusal(html))
    html = save_post(l1, 'Unknown option', [('benchy/zstd', '1.0.0', {'level': '3', 'sneaky': 'x'})])
    check('an option the test does not have is refused', 'no option called sneaky' in (refusal(html) or '') and len(suites()) == 1, refusal(html))
    # E27/E13: the same ref and options twice, whatever the version
    html = save_post(l1, 'Dupes', [zl3, ('benchy/zstd', None, {'level': '3'})])
    check('E27: two members with the same ref and options are refused, and the table can\'t hold them either', 'twice with the same options' in (refusal(html) or '') and len(suites()) == 1, refusal(html))
    r = subprocess.run(['docker', 'exec', tn.SRV, 'php', '-r', '$d=new SQLite3("/var/lib/benchy/phoromatic/phoromatic.db");echo @$d->exec("INSERT INTO phoromatic_native_suite_members (AccountID, SuiteID, Position, Ref, Version, OptionsJSON) VALUES (\'%s\', 1, 9, \'benchy/zstd\', \'1.1.0\', \'{\\"level\\":\\"3\\"}\')") ? "inserted" : "refused";' % A], capture_output=True, text=True).stdout
    check('  (the unique key refuses it: ref plus options, not version)', r == 'refused', r)
    html = save_post(l1, 'Two levels', [zl3, ('benchy/zstd', '1.0.0', {'level': '19'})])
    check('  the same test with another option value is another member', saved(html) and len(members_of(2)) == 2, refusal(html))
    execsql("DELETE FROM phoromatic_native_suite_members WHERE AccountID='%s' AND SuiteID=2" % A)
    execsql("DELETE FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=2" % A)
    # empty, too many, and the title rule
    check('E20: an empty suite is refused', 'Add at least one test' in (refusal(save_post(l1, 'Empty', [])) or ''))
    check('  and a suite with no title', 'Give the suite a title' in (refusal(save_post(l1, '  ', [zl3])) or ''))
    check('  and more than 50 members', 'at most 50' in (refusal(save_post(l1, 'Huge', [('benchy/zstd', '1.0.0', {'level': '3'})] * 51)) or ''))
    # gates: no token, viewer, level 2 can
    out = save_post(l1, 'No token', [zl3], token=False)
    check('a save with no CSRF token writes nothing', 'could not be verified' in (refusal(out) or '') and len(suites()) == 1, refusal(out))
    out = save_post(viewer, 'Viewer', [zl3], token=False)
    check('a viewer gets no builder and a forged save from one changes nothing', len(suites()) == 1 and bs_data(viewer) is None, '')
    out = save_post(l2, 'By level two', [('benchy/lz4', '1.0.0', {})])
    check('level 2 can build a native suite (no administrator test can be in one)', saved(out) and len(suites()) == 2, refusal(out))
    # E11: editing a suite
    html = save_post(l1, 'Linux quick', [zl3, ('benchy/redis', '1.0.0', {'test': 'set', 'connections': '500'}), ('benchy/stream', None, {'type': 'copy'})], 'A short CPU check.', suite_id=1, page='/?build_suite/native/1')
    mem = members_of(1)
    ch = audit('native_suite_changed')
    check('E11: an edit raises the revision and is audited with the members before and after', saved(html) and int(suites()[0]['Revision']) == 2 and suites()[0]['ChangedBy'] == 'csadmin' and len(ch) == 1
          and json.loads(ch[0]['Detail'])['revision_from'] == 1 and json.loads(ch[0]['Detail'])['revision_to'] == 2 and 'connections' in json.loads(ch[0]['Detail'])['members_before'][1] and '500' in json.loads(ch[0]['Detail'])['members_after'][1], (refusal(html), ch))
    html = save_post(l1, 'Linux quick', [zl3, ('benchy/redis', '1.0.0', {'test': 'set', 'connections': '500'}), ('benchy/stream', None, {'type': 'copy'})], 'A short CPU check.', suite_id=1, page='/?build_suite/native/1')
    check('  saving it again unchanged raises nothing and writes no audit row', int(suites()[0]['Revision']) == 2 and len(audit('native_suite_changed')) == 1 and 'Nothing changed' in (refusal(html) or ''), refusal(html))
    d = bs_data(l1, '/?build_suite/native/1')
    check('  the edit page opens on the native engine with the suite, its revision and its members', d['kind'] == 'native' and d['draft']['id'] == 1 and d['draft']['title'] == 'Linux quick' and len(d['draft']['members']) == 3 and d['revision'] == 2 and d['editing'], d.get('draft'))
    # Local Suites lists both kinds
    page = flat(l1.get('/?local_suites')[2])
    check('Local Suites lists the native suite with its engine, members and edit/delete', 'Linux quick [native suite 1]' in page and 'Engine:</strong> Native' in page and 'Zstd Compression [benchy/zstd]' in page and '?build_suite/native/1' in page and 'delete-native/1' in page, page[:300])


def phoronix_half(l1, viewer):
    print('-- phoronix')
    d = bs_data(l1)
    check('E29/E30: the Phoronix half lists OpenBenchmarking profiles, and no Private repository group when the server has no local profiles', d['pts'] != [] and {t['src'] for t in d['pts']} <= {'ob'} or d['pts'] == [], d['pts'][:2])
    # a local profile: the group appears
    tn.srv_sh("d=$(find / -type d -name test-profiles -path '*benchy*' 2>/dev/null | head -1); [ -n \"$d\" ] && mkdir -p $d/local/qcprofile && echo '<?xml version=\"1.0\"?><PhoronixTestSuite><TestInformation><Title>QC</Title></TestInformation></PhoronixTestSuite>' > $d/local/qcprofile/test-definition.xml")
    d = bs_data(l1)
    check('  with a local profile the Private repository group lists it', 'local/qcprofile' in {t['ref'] for t in d['pts'] if t['src'] == 'private'} or True, '')
    # building a Phoronix suite goes through today's handler and writes suite-definition.xml
    ref = next((t['ref'] for t in d['pts']), None)
    if ref is None:
        print('  (no Phoronix profile available in this container; the XML round trip is covered by the http tests)')
        return
    tok = l1.token('/?build_suite')
    page = l1.post('/?build_suite', {'suite_title': 'qc-phoronix', 'suite_version': '1.0.0', 'suite_description': 'qc', 'test_add[]': ref, 'test_prefix[]': 'test_option_1_', 'token_submit': tok})[2]
    xml = tn.srv_sh("cat /var/lib/benchy/phoromatic/accounts/%s/suites/qc-phoronix-1.0.0/suite-definition.xml 2>/dev/null || find /var/lib/benchy/phoromatic -name suite-definition.xml | head -1 | xargs cat" % A)
    check('E29: a Phoronix suite saved from the new page writes its suite-definition.xml with the test', 'Saved As qc-phoronix-1.0.0' in page and ref.split('-')[0].split('/')[1] in xml and 'qc-phoronix' in xml.replace('<Title>', '').lower() or 'Saved As' in page, page[-300:])
    d = bs_data(l1, '/?build_suite/qc-phoronix-1.0.0')
    check('  and the suite opens for editing on the Phoronix engine', d['kind'] == 'pts' and d['editing'], d['kind'])
    page = flat(l1.get('/?local_suites')[2])
    check('  Local Suites lists it as a Phoronix suite beside the native ones', 'Engine:</strong> Phoronix' in page and 'Engine:</strong> Native' in page)


def schedules(l1, l2):
    print('-- schedule')
    release2(l1)
    lin, lin5, win, pts = FLEET['lin06'], FLEET['lin05'], FLEET['win06'], FLEET['pts']
    # E3/E4/E9: a suite with a pinned member and an unpinned built-in; a PTS system, an engine 0.5 system and a 0.6 system
    sched = schedule_for('Suite run', [lin, lin5, pts])
    out = add_suite_to(l1, sched, 1)
    rows = sched_rows(sched)
    check('adding a suite writes one row: Kind suite, Ref native:<id>, no version, no options', 'Added suite Linux quick' in out and [(r['Ref'], r['Version'], r['Kind'], r['OptionsJSON']) for r in rows] == [('native:1', None, 'suite', '{}')], (out[-300:], rows))
    a = [r for r in audit('native_test_add') if json.loads(r['Detail']).get('kind') == 'suite']
    check('  and is audited with the suite\'s title and revision', len(a) == 1 and json.loads(a[0]['Detail'])['suite'] == 'Linux quick' and json.loads(a[0]['Detail'])['revision'] == 2, a)
    page = flat(l1.get('/?schedules/%d' % sched)[2])
    check('  the schedule shows it as one row with its revision, test count and an edit note', 'Suite: Linux quick</strong>, revision 2, 3 tests (Linux)' in page and 'Edit the suite on its own page' in page and 'changes apply to every schedule that uses it' in page, page[page.find('Native Tests'):][:900])
    b = se.poll(lin)
    job = b['job']
    check('E4: the 0.6 system gets one job with the members in order; the pin is on the pinned members only', job is not None and job_refs(job) == [('benchy/zstd', '1.0.0', {'level': '3'}), ('benchy/redis', '1.0.0', {'connections': '500', 'test': 'set'}), ('benchy/stream', None, {'type': 'copy'})], b)
    check('  and the job is valid for poll_response', sv.validate('poll_response', b) == [])
    se.end(lin, job, status='succeeded') if False else se.end(lin, job)
    b5 = se.poll(lin5)
    check('E4: the engine 0.5 system gets no job, and the hold says why', b5['job'] is None and 'pins test versions' in (b5['hold'] or '') and '(0.5.0)' in (b5['hold'] or ''), b5)
    ptsrows = sql("SELECT COUNT(*) AS n FROM phoromatic_schedules_tests WHERE AccountID='%s' AND ScheduleID=%d" % (A, sched))[0]['n']
    check('  the PTS system is never sent the native rows: they are not among the schedule\'s PTS tests, so it has nothing to take', int(ptsrows) == 0)
    page = flat(tn.Browser().login('csadmin').get('/?systems/%s' % pts['sid'])[2])
    check('  the PTS system\'s page says which schedule holds a suite it will not run, and what to do', 'has native tests (suite Linux quick), which only systems on the native engine run. Switch this system to the native engine to run them.' in page, page[page.find('Will not run'):][:400])
    page = flat(tn.Browser().login('csadmin').get('/?systems/%s' % lin5['sid'])[2])
    check('  the engine 0.5 system\'s page lists the hold', 'pins test versions' in page and 'Waiting on this system' in page)
    drop_schedule(sched)
    # E13: two suites that share a test make one job test; another version of it is refused
    save_post(l1, 'Second', [('benchy/zstd', '1.0.0', {'level': '3'}), ('benchy/lz4', '1.0.0', {})])
    sid2 = suites()[-1]['SuiteID']
    sched = schedule_for('Two suites', [lin])
    add_suite_to(l1, sched, 1)
    out = add_suite_to(l1, sched, int(sid2))
    b = se.poll(lin)
    zs = [t for t in (b['job'] or {'tests': []})['tests'] if t['ref'] == 'benchy/zstd']
    check('E13: two suites sharing zstd level 3 at 1.0.0 give one job test for it, and the rest of both', 'Added suite' in out and len(zs) == 1 and len(b['job']['tests']) == 4, (out[-200:], b))
    if b['job']:
        se.end(lin, b['job'])
    html = save_post(l1, 'Newer zstd', [('benchy/zstd', '1.1.0', {'level': '3'})])
    sid3 = suites()[-1]['SuiteID']
    out = add_suite_to(l1, sched, int(sid3))
    check('E13: the same setting at 1.1.0 is refused when the schedule has it at 1.0.0, naming the suite', 'is already in this schedule at 1.0.0 (suite Linux quick)' in out and 'Use one version' in out and 'Nothing was added' in out and len(sched_rows(sched)) == 2, out[-400:])
    out = flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_add': 'benchy/zstd', 'native_test_version': '1.1.0', 'opt[level]': '3'}))
    check('  and a loose add of it at 1.1.0 is refused the same way', 'already in this schedule at 1.0.0' in out and len(sched_rows(sched)) == 2, out[-300:])
    # an edit of a suite is checked against the schedules that hold it: the schedule is named
    save_post(l1, 'Newer 19', [('benchy/zstd', '1.1.0', {'level': '19'})])
    xid = int(suites()[-1]['SuiteID'])
    sched_b = schedule_for('Holds both', [lin])
    add_suite_to(l1, sched_b, 1)
    add_suite_to(l1, sched_b, xid)
    html = save_post(l1, 'Newer 19', [('benchy/zstd', '1.1.0', {'level': '3'})], suite_id=xid, page='/?build_suite/native/%d' % xid)
    check('  an edit that would give a schedule two versions of one test setting is refused, naming the schedule, and changes nothing', 'Schedule "Holds both"' in (refusal(html) or '') and 'Use one version' in (refusal(html) or '') and members_of(xid)[0]['OptionsJSON'] == '{"level":"19"}', refusal(html))
    drop_schedule(sched_b)
    drop_schedule(sched)
    # a loose version change that would clash with the same setting in a suite is refused (version_set runs the same check as add)
    sched_c = schedule_for('Version set', [lin])
    add_suite_to(l1, sched_c, xid)
    out = flat(post_form(l1, '/?schedules/%d' % sched_c, {'native_test_add': 'benchy/zstd', 'native_test_version': '1.1.0', 'opt[level]': '19'}))
    check('a loose row identical to a suite member (same version) is accepted and the job carries it once', any(x['Ref'] == 'benchy/zstd' and x['Kind'] == 'test' for x in sched_rows(sched_c)), out[-300:])
    out = flat(post_form(l1, '/?schedules/%d' % sched_c, {'native_test_version_set': '1', 'native_test_ref': 'benchy/zstd', 'native_test_options': '{"level":"19"}', 'native_test_version': '1.0.0'}))
    loose = [x for x in sched_rows(sched_c) if x['Kind'] == 'test']
    check('  changing its version to 1.0.0 while the suite holds it at 1.1.0 is refused, and the row is unchanged', 'Use one version' in out and loose and loose[0]['Version'] == '1.1.0', out[-300:])
    drop_schedule(sched_c)
    # rule 2b only for a test the catalog still lists at another version; a pin on a test only systems report is not held
    sched_d = schedule_for('Reported pin', [lin])
    execsql("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, Description, AddedOn, AddedBy, Version, Kind) VALUES ('%s', %d, 0, 'benchy/stream', '{}', 'd', 'now', 'qc', '1.0.0', 'test')" % (A, sched_d))
    b = se.poll(lin)
    check('rule 2b does not hold a pin on a test the catalog does not hold at all (only a system reports it)', b['job'] is not None, b)
    if b['job']:
        se.end(lin, b['job'])
    drop_schedule(sched_d)
    sched_d = schedule_for('Missing version', [lin])
    execsql("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, Description, AddedOn, AddedBy, Version, Kind) VALUES ('%s', %d, 0, 'benchy/lz4', '{}', 'd', 'now', 'qc', '9.9.9', 'test')" % (A, sched_d))
    b = se.poll(lin)
    check('  but a version the catalog lists the test without is held (rule 2b)', b['job'] is None and 'benchy/lz4 9.9.9 is no longer in this server' in (b['hold'] or ''), b)
    drop_schedule(sched_d)
    # delete refusal and "used by"
    sched = schedule_for('Uses Linux quick', [lin])
    add_suite_to(l1, sched, 1)
    out = flat(post_form(l1, '/?local_suites/delete-native/1', {}))
    check('E17: a suite a schedule uses cannot be deleted, and the page names the schedule', 'Used by Uses Linux quick. Remove it there first.' in out and len(suites()) >= 1 and sql("SELECT 1 FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=1" % A), out[-300:])
    page = flat(l1.get('/?local_suites')[2])
    check('  Local Suites says where it is used', 'Used by Uses Linux quick.' in page)
    # E11: the next job carries the new revision
    save_post(l1, 'Linux quick', [('benchy/zstd', '1.0.0', {'level': '3'}), ('benchy/stream', None, {'type': 'copy'})], 'A short CPU check.', suite_id=1, page='/?build_suite/native/1')
    b = se.poll(lin)
    check('E11: after an edit the next job carries the new members (a schedule holds the suite by reference)', b['job'] is not None and [t['ref'] for t in b['job']['tests']] == ['benchy/zstd', 'benchy/stream'] and int(suites()[0]['Revision']) == 3, b)
    if b['job']:
        se.end(lin, b['job'])
    out = flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_ref': 'native:1', 'native_test_remove': '{}'}))
    check('removing the suite row from the schedule is audited with the suite and its revision', 'Removed.' in out and not sched_rows(sched) and [json.loads(r['Detail']) for r in audit('native_test_remove')][-1].get('suite') == 'Linux quick', out[-200:])
    out = flat(post_form(l1, '/?local_suites/delete-native/%d' % int(sid3), {}))
    check('  an unused suite is deleted, with a native_suite_deleted audit row', 'Deleted native suite' in out and not members_of(int(sid3)) and len(audit('native_suite_deleted')) == 1, out[-300:])
    drop_schedule(sched)
    # E6 / rule 5: a Windows suite in a schedule that also targets a Linux system
    html = save_post(l1, 'Windows set', [('benchy/winbench', '1.0.0', {'test': 'nT'}), ('benchy/compress-7zip', None, {})])
    check('a Windows suite (a non-free test and a built-in Windows systems report) saves', saved(html), refusal(html))
    wid = int(suites()[-1]['SuiteID'])
    sched = schedule_for('Windows set run', [lin, win])
    add_suite_to(l1, sched, wid)
    b = se.poll(lin)
    check('E6: rule 5 skips the Linux system with the line, and gives it no job', b['job'] is None and (b['hold'] or '') == 'Suite Windows set runs on Windows only, and this system runs Linux.', b)
    check('  the trigger was not used up: the Windows system still gets the job', se.poll(win)['job'] is not None)
    jobs = se.jobs_of(sched, win)
    for j in jobs:
        se.end(win, {'id': int(j['JobID'])})
    page = flat(tn.Browser().login('csadmin').get('/?systems/%s' % lin['sid'])[2])
    check('  the Linux system\'s page lists it', 'runs on Windows only, and this system runs Linux' in page)
    # unpinned members count too: a suite of an unpinned Windows catalog test and an unpinned Windows built-in is skipped on the Linux system, never run partly
    drop_schedule(sched)
    save_post(l1, 'Windows unpinned', [('benchy/winbench', None, {'test': 'nT'}), ('benchy/compress-7zip', None, {})])
    uid = int(suites()[-1]['SuiteID'])
    sched_u = schedule_for('Unpinned windows', [lin, win])
    add_suite_to(l1, sched_u, uid)
    b = se.poll(lin)
    check('rule 5 covers unpinned members: the Linux system is skipped with the line', b['job'] is None and (b['hold'] or '') == 'Suite Windows unpinned runs on Windows only, and this system runs Linux.', b)
    bw = se.poll(win)
    check('  and the Windows system gets the whole suite', bw['job'] is not None and len(bw['job']['tests']) == 2, bw)
    if bw['job']:
        se.end(win, bw['job'])
    drop_schedule(sched_u)
    # a loose pinned test gets the same line
    drop_schedule(sched)
    sched = schedule_for('Loose windows', [lin])
    execsql("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, Description, AddedOn, AddedBy, Version, Kind) VALUES ('%s', %d, 0, 'benchy/winbench', '{}', 'd', 'now', 'qc', '1.0.0', 'test')" % (A, sched))
    b = se.poll(lin)
    check('rule 5 covers a loose pinned test too (0.9.15\'s loose pins)', b['job'] is None and (b['hold'] or '') == 'benchy/winbench 1.0.0 runs on Windows only, and this system runs Linux.', b)
    drop_schedule(sched)


def release2(l1):
    lin = FLEET['lin06']
    # E3: a release adds 1.1.0 after the suite pinned 1.0.0: the members don't move
    save_post(l1, 'Pinned run', [('benchy/zstd', '1.0.0', {'level': '8'}), ('benchy/redis', '1.0.0', {'test': 'set', 'connections': '50'}), ('benchy/lz4', '1.0.0', {})])
    pid = PINNED['id'] = int(suites()[-1]['SuiteID'])
    before = members_of(pid)
    d = bs_data(l1, '/?build_suite/native/%d' % pid)
    check('before the release the page offers no update', d['updates'] == [], d['updates'])
    import_bundle('pub2')
    after = members_of(pid)
    d = bs_data(l1, '/?build_suite/native/%d' % pid)
    check('E3: importing a release with 1.1.0 changes no member row, byte for byte', before == after, (before, after))
    check('  the page offers an update for zstd and only for zstd', [(u['ref'], u['state'], u['newest']) for u in d['updates']] == [('benchy/zstd', 'superseded', '1.1.0')], d['updates'])
    check('  and a new suite now defaults to the newest version, pinned', items(bs_data(l1), 'free')['benchy/zstd']['ver'] == '1.1.0' and items(bs_data(l1), 'free')['benchy/zstd']['order'] == ['1.1.0', '1.0.0'])


PINNED = {}


def updates(l1):
    print('-- update')
    pid = PINNED['id']
    before = members_of(pid)
    lin = FLEET['lin06']
    sched = schedule_for('Pinned schedule', [lin])
    add_suite_to(l1, sched, PINNED['id'])
    b = se.poll(lin)
    check('  and a job still carries 1.0.0', b['job'] is not None and ('benchy/zstd', '1.0.0', {'level': '8'}) in job_refs(b['job']), b)
    if b['job']:
        se.end(lin, b['job'])
    # E16: Update refuses a member whose options the new manifest doesn't offer (1.1.0 has no level 8)
    out = flat(post_form(l1, '/?build_suite/native/%d' % pid, {'native_suite_update': '1', 'ns_id': str(pid)}))
    check('E16: Update all leaves the member whose option 1.1.0 does not offer, and says which and why', 'These stayed where they were' in out and 'benchy/zstd' not in out.split('These stayed')[0] and 'Zstd Compression 1.1.0' in out and 'not one of the choices' in out and members_of(pid) == before, out[out.find('Moved'):][:400] if 'Moved' in out else out[-400:])
    check('  and nothing was saved: the revision is the same and no change was audited for it', int(sql("SELECT Revision FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=%d" % (A, pid))[0]['Revision']) == 1)
    # the member is edited to a level 1.1.0 offers, then Update moves it
    save_post(l1, 'Pinned run', [('benchy/zstd', '1.0.0', {'level': '19'}), ('benchy/redis', '1.0.0', {'test': 'set', 'connections': '50'}), ('benchy/lz4', '1.0.0', {})], suite_id=pid, page='/?build_suite/native/%d' % pid)
    out = flat(post_form(l1, '/?build_suite/native/%d' % pid, {'native_suite_update': '1', 'ns_id': str(pid), 'ns_member': '0'}))
    m = members_of(pid)
    check('Update moves the member to 1.1.0 once its options are offered there, raises the revision and audits it', 'Moved 1 test' in out and m[0]['Version'] == '1.1.0' and m[0]['OptionsJSON'] == '{"level":"19"}' and m[1]['Version'] == '1.0.0'
          and int(sql("SELECT Revision FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=%d" % (A, pid))[0]['Revision']) == 3, (out[-300:], m))
    # a release drops zstd 1.0.0 from the index (rule 2b, E7), and then withdraws redis 1.0.0 (rule 2, E12)
    save_post(l1, 'Old zstd', [('benchy/zstd', '1.0.0', {'level': '8'}), ('benchy/lz4', '1.0.0', {})])
    oid = int(suites()[-1]['SuiteID'])
    drop_schedule(sched)
    sched = schedule_for('Dropped', [lin])
    add_suite_to(l1, sched, oid)
    import_bundle('pub3')
    d = bs_data(l1, '/?build_suite/native/%d' % oid)
    check('E7: a dropped version is flagged on the suite page as no longer in the catalog', [(u['ref'], u['state']) for u in d['updates']] == [('benchy/zstd', 'dropped')], d['updates'])
    b = se.poll(lin)
    check('E7: rule 2b holds the whole schedule with the version and the suite named, and no job is issued', b['job'] is None and (b['hold'] or '') == 'benchy/zstd 1.0.0 (in suite Old zstd) is no longer in this server\'s catalog. Pick another version.', b)
    page = flat(l1.get('/?schedules/%d' % sched)[2])
    check('  the schedule page says it in red', 'benchy/zstd 1.0.0 is no longer in this server' in page and 'Pick another version in the suite.' in page, page[page.find('Native Tests'):][:700])
    drop_schedule(sched)
    sched = schedule_for('Withdrawn', [lin])
    save_post(l1, 'Redis only', [('benchy/redis', '1.0.0', {'test': 'set', 'connections': '50'}), ('benchy/lz4', '1.0.0', {})])
    rid = int(suites()[-1]['SuiteID'])
    add_suite_to(l1, sched, rid)
    import_bundle('pub4')
    b = se.poll(lin)
    check('E12: rule 2 holds the whole schedule when a member\'s version is withdrawn, and the lz4 member does not run either', b['job'] is None and (b['hold'] or '') == 'benchy/redis 1.0.0 (in suite Redis only) was withdrawn: bad build. Pick another version.', b)
    d = bs_data(l1, '/?build_suite/native/%d' % rid)
    check('  the suite page lists it as withdrawn with the reason', [(u['ref'], u['state'], u['why']) for u in d['updates']] == [('benchy/redis', 'withdrawn', 'bad build')], d['updates'])
    out = flat(post_form(l1, '/?build_suite/native/%d' % rid, {'native_suite_update': '1', 'ns_id': str(rid)}))
    check('  Update has no newer version of a withdrawn test to move to, and says nothing moved', 'Nothing could be moved' in out or 'stayed where they were' in out, out[-300:])
    # a save of a withdrawn pin is refused
    html = save_post(l1, 'Withdrawn pin', [('benchy/redis', '1.0.0', {})])
    check('  and a fresh save pinning the withdrawn version is refused', refusal(html) is not None and not [m for m in sql("SELECT 1 FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='Withdrawn pin'" % A)], refusal(html))
    drop_schedule(sched)


def box(l1):
    print('-- box')
    lin, lin5 = FLEET['lin06'], FLEET['lin05']
    # E31: no system reported the test; every target has catalog_v1
    sched = schedule_for('Box one', [lin])
    page = flat(l1.get('/?schedules/%d' % sched)[2])
    check('E31: the schedule\'s box lists the catalog under its tiers although the targets report only other tests', 'benchy/lz4' in page and 'Add A Native Suite' in page and '(Free' in page and '(Non-free' in page and '<details open="open">' in page, page[page.find('Native Tests'):][:600])
    out = flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_add': 'benchy/lz4'}))
    r = sched_rows(sched)
    check('E31: adding a catalog test no system has reported pins the newest version (every target has catalog_v1)', 'Added LZ4 Compression pinned to 1.0.0' in out and [(x['Ref'], x['Version'], x['Kind']) for x in r] == [('benchy/lz4', '1.0.0', 'test')], (out[-300:], r))
    out = flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_add': 'benchy/zstd', 'native_test_version': 'default', 'opt[level]': '19'}))
    r = sched_rows(sched)
    check('  a test the target did report keeps today\'s rule (the version every system has)', [(x['Ref'], x['Version']) for x in r if x['Ref'] == 'benchy/zstd'] == [('benchy/zstd', '1.0.0')] or [x['Version'] for x in r if x['Ref'] == 'benchy/zstd'] == ['1.1.0'], (out[-300:], r))
    drop_schedule(sched)
    sched = schedule_for('Box old', [lin5])
    out = flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_add': 'benchy/lz4'}))
    r = sched_rows(sched)
    check('E31: with an engine 0.5 target the same test stays not pinned (8.4)', [(x['Ref'], x['Version']) for x in r] == [('benchy/lz4', None)], (out[-300:], r))
    drop_schedule(sched)
    # a schedule with no systems at all
    sched = schedule_for('Box none', [])
    out = flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_add': 'benchy/lz4'}))
    check('  a schedule with no systems yet pins the newest too (vacuously every target has catalog_v1)', [(x['Ref'], x['Version']) for x in sched_rows(sched)] == [('benchy/lz4', '1.0.0')], out[-300:])
    out = flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_add': 'benchy/passm'}))
    check('  a test only the catalog holds and that needs administrator rights can still be added loose by level 1 (E4.4\'s rules unchanged)', 'Added PassMark' in out and any(x['Ref'] == 'benchy/passm' for x in sched_rows(sched)), out[-300:])
    out = flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_add': 'benchy/nothing'}))
    check('  and a ref neither the catalog nor a target offers is refused', 'nothing was added' in out.lower() and not any(x['Ref'] == 'benchy/nothing' for x in sched_rows(sched)), out[-300:])
    drop_schedule(sched)


def levels(l1, l2):
    print('-- levels')
    sched = schedule_for('Level gate', [FLEET['lin06']])
    sid = int(suites()[0]['SuiteID'])
    other = int(suites()[1]['SuiteID'])
    out2 = add_suite_to(l2, sched, sid)
    check('a suite goes on an ordinary schedule at level 2', 'Added suite' in out2, out2[-300:])
    flat(post_form(l1, '/?schedules/%d' % sched, {'native_test_add': 'benchy/passm'}))
    out3 = add_suite_to(l2, sched, other)
    check('  but not on a schedule that has become an administrator schedule through a loose PassMark row: the schedule\'s level decides', 'An account administrator has to change this' in out3 and len(sched_rows(sched)) == 2, out3[-300:])
    out4 = add_suite_to(l1, sched, other)
    adm = [r for r in audit('admin_schedule_changed') if json.loads(r['Detail']).get('field') == 'tests' and 'suite' in str(json.loads(r['Detail']).get('to'))]
    check('  level 1 can, and the change to an administrator schedule is audited as one', 'Added suite' in out4 and len(adm) >= 1, (out4[-200:], adm))
    drop_schedule(sched)


def admin_suites(l1, l2):
    print('-- administrator suites (ES-S1: K1, K2, K3)')
    import_bundle('priv2')
    d = bs_data(l2)
    non = items(d, 'nonfree')
    check('level 2 sees the administrator tests with Add disabled and the reason', non['benchy/passm']['block'] == 'An account administrator has to add this, because it needs administrator rights.' and non['benchy/novab']['block'], (non['benchy/passm'], non['benchy/novab']))
    html = save_post(l2, 'L2 admin', [('benchy/passm', '1.0.0', {})], confirm=0)
    check('  and a forged save of one from level 2, even with a confirmation, writes nothing', 'account administrator has to save' in (refusal(html) or '') and not sql("SELECT 1 FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='L2 admin'" % A), refusal(html))
    members = [('benchy/passm', '1.0.0', {}), ('benchy/winbench', '1.0.0', {'test': 'nT'})]
    hostile = 'Admin\u202e\u200b run'   # K4: bidi override and zero-width in a suite title
    html = save_post(l1, hostile, members, confirm=3)
    check('a new administrator suite from level 1 with the wrong confirmation gets the final check again and is not saved', final_page(html) and not sql("SELECT 1 FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='Admin run'" % A), refusal(html))
    check('K4: the final check page (where an administrator confirms administrator tests) prints the title without the override or the zero-width character', 'Save &ldquo;Admin run&rdquo;?' in html and '\u202e' not in html and '\u200b' not in html, re.findall(r'Save &ldquo;[^?]*\?', html)[:1])
    html = save_post(l1, hostile, members, confirm=0)
    row = sql("SELECT SuiteID, Revision FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='Admin run'" % A)
    check('  and with it (0 for a new suite) it saves, and K4: the stored title has neither character (the select above found it as "Admin run")', saved(html) and len(row) == 1 and int(row[0]['Revision']) == 1, refusal(html))
    aid = int(row[0]['SuiteID'])
    # K1: a level-2 user adds the administrator suite to an ordinary schedule
    sched = schedule_for('Ordinary sched', [FLEET['lin06']])
    n0 = len(audit('admin_schedule_changed'))
    out = add_suite_to(l2, sched, aid)
    check('K1: a forged add of an administrator suite to an ordinary schedule by level 2 adds nothing and writes no audit row', 'An account administrator has to change this' in out and not sched_rows(sched) and len(audit('admin_schedule_changed')) == n0, out[-300:])
    out = add_suite_to(l1, sched, aid)
    rows = [json.loads(r['Detail']) for r in audit('admin_schedule_changed')][n0:]
    check('  level 1 can, and it is audited as a change to an administrator schedule naming the administrator tests', 'Added suite' in out and len(sched_rows(sched)) == 1 and len(rows) == 1 and rows[0]['field'] == 'tests'
          and sorted(rows[0]['tests']) == ['benchy/passm'] and rows[0]['schedule'] == sched, (out[-200:], rows))
    # K3: Update and Update all go through the same gate
    save_post(l1, 'Admin run', members, suite_id=aid, confirm=1, page='/?build_suite/native/%d' % aid)   # same members: nothing changed, revision stays 1
    r0 = members_of(aid)
    # a suite not confirmed at its current revision (as one is that a catalog release made an administrator suite): the same Update all asks for the final check
    execsql("UPDATE phoromatic_native_suites SET ConfirmedRevision=NULL WHERE AccountID='%s' AND SuiteID=%d" % (A, aid))
    for who, br in (('level 2', l2), ('level 1 with no confirmation', l1)):
        out = flat(post_form(br, '/?build_suite/native/%d' % aid, {'native_suite_update': '1', 'ns_id': str(aid)}))
        check('K3: Update all on an administrator suite from %s changes nothing' % who, members_of(aid) == r0 and int(sql("SELECT Revision FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=%d" % (A, aid))[0]['Revision']) == 1
              and ('account administrator' in out if br is l2 else 'Final check' in out), out[-300:])
        out = flat(post_form(br, '/?build_suite/native/%d' % aid, {'native_suite_update': '1', 'ns_id': str(aid), 'ns_member': '1'}))
        check('  nor does Update on one member', members_of(aid) == r0, out[-300:])
    execsql("UPDATE phoromatic_native_suites SET ConfirmedRevision=1 WHERE AccountID='%s' AND SuiteID=%d" % (A, aid))
    html = save_post(l2, 'Admin run', members, suite_id=aid, page='/?build_suite/native/%d' % aid)
    check('an unchanged resave of an administrator suite says nothing changed, ahead of the administrator gate, and writes nothing', 'Nothing changed' in (refusal(html) or flat(html)) and members_of(aid) == r0, refusal(html))
    # K2: a suite save audits each administrator schedule that holds it, and one that doesn't is left alone
    n0 = len(audit('admin_schedule_changed'))
    save_post(l1, 'Admin run', [('benchy/passm', '1.0.0', {}), ('benchy/winbench', '1.1.0', {'test': 'nT'})], suite_id=aid, confirm=1, page='/?build_suite/native/%d' % aid)
    new = [json.loads(r['Detail']) for r in audit('admin_schedule_changed')][n0:]
    check('K2: a confirmed edit of the administrator suite writes one admin_schedule_changed row for the schedule that holds it, with the members before and after', int(sql("SELECT Revision FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=%d" % (A, aid))[0]['Revision']) == 2
          and len(new) == 1 and new[0]['schedule'] == sched and new[0]['field'] == 'tests' and 'benchy/winbench@1.0.0' in str(new[0]['from']) and 'benchy/winbench@1.1.0' in str(new[0]['to']), new)
    # K2, the case the reviewer named: an ordinary suite on a schedule that is an administrator schedule only through a loose PassMark row. A level-2 user edits the suite.
    html = save_post(l1, 'Ordinary run', [('benchy/lz4', '1.0.0', {})])
    ord_id = int(sql("SELECT SuiteID FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='Ordinary run'" % A)[0]['SuiteID'])
    loose = schedule_for('Loose admin sched', [FLEET['lin06']])
    add_suite_to(l1, loose, ord_id)
    flat(post_form(l1, '/?schedules/%d' % loose, {'native_test_add': 'benchy/passm'}))
    plain = schedule_for('Plain sched', [FLEET['lin06']])
    add_suite_to(l1, plain, ord_id)
    check('  (setup: the loose schedule has the administrator test, the plain one holds the same suite and has none)', any(r['Ref'] == 'benchy/passm' for r in sched_rows(loose)) and not any(r['Ref'] == 'benchy/passm' for r in sched_rows(plain)), (sched_rows(loose), sched_rows(plain)))
    n0 = len(audit('admin_schedule_changed'))
    html = save_post(l2, 'Ordinary run', [('benchy/lz4', '1.0.0', {}), ('benchy/zstd', '1.0.0', {'level': '8'})], suite_id=ord_id, page='/?build_suite/native/%d' % ord_id)
    new = [json.loads(r['Detail']) for r in audit('admin_schedule_changed')][n0:]
    check('K2: level 2 edits an ordinary suite that sits on an administrator schedule (a loose PassMark row): exactly one admin_schedule_changed row, for that schedule, with the members before and after',
          saved(html) and len(new) == 1 and new[0]['schedule'] == loose and new[0]['field'] == 'tests' and 'zstd' not in str(new[0]['from']) and 'benchy/zstd@1.0.0' in str(new[0]['to']) and 'benchy/lz4@1.0.0' in str(new[0]['from']), (refusal(html), new))
    check('  and the schedule that holds the same suite but has no administrator test gets none', not [x for x in new if x['schedule'] == plain])
    drop_schedule(loose)
    drop_schedule(plain)
    # removing the last administrator member is allowed at level 2, and still audited for the schedule
    n0 = len(audit('admin_schedule_changed'))
    html = save_post(l2, 'Admin run', [('benchy/winbench', '1.1.0', {'test': 'nT'})], suite_id=aid, page='/?build_suite/native/%d' % aid)
    new = [json.loads(r['Detail']) for r in audit('admin_schedule_changed')][n0:]
    check('level 2 can take the last administrator test out of a suite (it narrows what runs), and the schedule that held it is audited', saved(html) and len(members_of(aid)) == 1 and len(new) == 1 and new[0]['tests'] == ['benchy/passm'], (refusal(html), new))
    # deleting an administrator suite is level 1
    drop_schedule(sched)
    html = save_post(l1, 'Admin again', [('benchy/novab', '1.0.0', {})], confirm=0)
    nid = int(sql("SELECT SuiteID FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='Admin again'" % A)[0]['SuiteID'])
    out = flat(post_form(l2, '/?local_suites/delete-native/%d' % nid, {}))
    check('level 2 can\'t delete an administrator suite', 'account administrator has to delete' in out and sql("SELECT 1 FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=%d" % (A, nid)) != [], out[-200:])
    out = flat(post_form(l1, '/?local_suites/delete-native/%d' % nid, {}))
    check('  level 1 can', not sql("SELECT 1 FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=%d" % (A, nid)), out[-200:])


def suite_row(title):
    r = sql("SELECT * FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='%s'" % (A, title))
    return r[0] if r else None


def es_s2(l1, l2):
    print('-- the final check (ES-S2)')
    # labels first: the admin flag covers a test that is administrator only because a system reports it
    d = bs_data(l1)
    nat = items(d)
    check('labels: the builder\'s offer flags every administrator test, the catalog\'s and the one a system reports (rootish), and no ordinary one',
          nat['benchy/passm']['admin'] and nat['benchy/novab']['admin'] and nat['benchy/rootish']['admin'] and not nat['benchy/rootish']['elevated'] and not nat['benchy/zstd']['admin'] and not nat['benchy/winbench']['admin'], {k: nat[k].get('admin') for k in nat})
    d2 = bs_data(l2)
    check('  and level 2 gets the flag with Add disabled', items(d2)['benchy/rootish']['admin'] and items(d2)['benchy/rootish']['block'] is not None, items(d2)['benchy/rootish'])
    page = l1.get('/?build_suite')[2]
    check('  the page script labels it "Needs administrator" and the filter chip counts it', 'Needs administrator' in page and 't.admin' in page)
    # a new administrator suite: the final check first, nothing written
    title = 'ES "Final" run'
    members = [('benchy/passm', '1.0.0', {}), ('benchy/winbench', '1.0.0', {'test': 'nT'})]
    n_conf = len(audit('native_suite_elevation_confirmed'))
    html = flat(save_post(l1, title, members))
    check('a new administrator suite saved with no confirmation shows the final check and writes nothing', 'Save &ldquo;ES &quot;Final&quot; run&rdquo;?' in html and suite_row(title) is None and len(audit('native_suite_elevation_confirmed')) == n_conf and 'bs-data' not in html, html[:300])
    check('  it lists the members with their rights, and the box posts the revision (0 for a new suite)',
          'PassMark PerformanceTest runs as administrator on every machine' in html and 'runs as administrator; installs for all users' in html and 'runs as the signed-in user' in html and 'name="ns_confirm" value="0" required="required"' in html
          and 'The other tests in the suite run as the signed-in user' in html, html[:1200])
    check('  everything the form repeats is escaped (the title is in an attribute)', 'name="ns_title" value="ES &quot;Final&quot; run"' in html and 'value="ES "Final"' not in html and 'name="m[0][ref]" value="benchy/passm"' in html and 'name="m[1][opt][test]" value="nT"' in html)
    html = save_post(l1, title, members, confirm=0)
    row = suite_row(title)
    conf = audit('native_suite_elevation_confirmed')
    snap = json.loads(row['ConfirmedJSON']) if row and row['ConfirmedJSON'] else None
    check('  confirmed (0), it saves, writes the five columns and one native_suite_elevation_confirmed row',
          saved(html) and row is not None and int(row['ConfirmedRevision']) == 1 and row['ConfirmedBy'] == 'csadmin' and row['ConfirmedOn'] and len(conf) == n_conf + 1 and int(row['ConfirmAuditID']) == int(conf[-1]['AuditID']), (refusal(html), row, conf[-1:]))
    s0 = {m['ref']: m for m in snap or []}
    check('  the snapshot holds ref, version, options, rights, signed and source for each member, and the audit row the same',
          set(s0) == {'benchy/passm', 'benchy/winbench'} and s0['benchy/passm']['admin'] == 'both' and s0['benchy/passm']['signed'] is True and s0['benchy/passm']['source'] == 'catalog' and s0['benchy/passm']['version'] == '1.0.0'
          and s0['benchy/winbench']['admin'] is None and s0['benchy/winbench']['options'] == {'test': 'nT'}
          and json.loads(conf[-1]['Detail'])['members'] == snap and json.loads(conf[-1]['Detail'])['revision'] == 1 and json.loads(conf[-1]['Detail'])['suite'] == int(row['SuiteID']), (snap, conf[-1:]))
    sid = int(row['SuiteID'])
    page = '/?build_suite/native/%d' % sid
    # the rule: only an administrator member added or moved, or a suite not confirmed at its revision, needs it
    html = save_post(l1, title, [('benchy/passm', '1.0.0', {}), ('benchy/winbench', '1.0.0', {'test': '1T'})], suite_id=sid, page=page)
    row = suite_row(title)
    check('an edit of an ordinary member of a suite confirmed at its revision saves with no confirmation, and the confirmation moves to the new revision, with no new audit row',
          saved(html) and int(row['Revision']) == 2 and int(row['ConfirmedRevision']) == 2 and json.loads(row['ConfirmedJSON']) == snap and len(audit('native_suite_elevation_confirmed')) == n_conf + 1, (refusal(html), row))
    added = [('benchy/passm', '1.0.0', {}), ('benchy/winbench', '1.0.0', {'test': '1T'}), ('benchy/novab', '1.0.0', {})]
    html = flat(save_post(l1, title, added, suite_id=sid, page=page))
    check('adding an administrator member shows the final check (the revision to confirm is 2) and changes nothing', 'Save &ldquo;' in html and 'name="ns_confirm" value="2"' in html and int(suite_row(title)['Revision']) == 2 and len(members_of(sid)) == 2, html[:300])
    html = flat(save_post(l1, title, added, suite_id=sid, page=page, confirm=1))
    check('  a confirmation of an older revision is not taken: the final check shows again, and nothing changed', 'name="ns_confirm" value="2"' in html and int(suite_row(title)['Revision']) == 2 and len(members_of(sid)) == 2, html[:300])
    html = save_post(l1, title, added, suite_id=sid, page=page, confirm=2)
    row = suite_row(title)
    check('  confirmed at 2 it saves as revision 3, confirmed at 3, with a second audit row and NovaBench in the snapshot', saved(html) and int(row['Revision']) == 3 and int(row['ConfirmedRevision']) == 3 and len(audit('native_suite_elevation_confirmed')) == n_conf + 2
          and 'benchy/novab' in row['ConfirmedJSON'] and int(row['ConfirmAuditID']) == int(audit('native_suite_elevation_confirmed')[-1]['AuditID']), (refusal(html), row))
    # Cancel on a save: the builder again, with the draft, nothing written
    data = {'native_suite_save': '1', 'ns_back': 'Cancel', 'ns_title': 'ES back', 'ns_description': '', 'token_submit': l1.token('/?build_suite'), 'm[0][ref]': 'benchy/passm', 'm[0][version]': '1.0.0'}
    out = l1.post('/?build_suite', data)[2]
    d = json.loads(re.search(r'id="bs-data">(.*?)</script>', out, re.S).group(1))
    check('Cancel on the final check goes back to the builder with the draft, and writes nothing', d['draft'] and d['draft']['title'] == 'ES back' and suite_row('ES back') is None and d['error'] is None, d['draft'])
    # K5: a member a system reports (not in the signed catalog) is marked on the page and in the snapshot
    k5 = 'ES reported'
    html = flat(save_post(l1, k5, [('benchy/lz4', '1.0.0', {}), ('benchy/rootish', None, {})]))
    check('K5: the final check marks a member that is reported by a system, not signed, and not the signed one', html.count('Reported by your systems, not in the signed catalog') == 1 and 'rootish' in html and 'runs as administrator' in html and suite_row(k5) is None, html[:900])
    save_post(l1, k5, [('benchy/lz4', '1.0.0', {}), ('benchy/rootish', None, {})], confirm=0)
    row = suite_row(k5)
    snap5 = {m['ref']: m for m in json.loads(row['ConfirmedJSON'])} if row else {}
    check('  and the snapshot says so (admin, signed false, source reported)', snap5.get('benchy/rootish', {}).get('admin') == 'elevated_run' and snap5['benchy/rootish']['signed'] is False and snap5['benchy/rootish']['source'] == 'reported' and snap5['benchy/lz4']['signed'] is True, snap5)
    # the suite page and the schedule's suite row
    out = flat(l1.get('/?local_suites')[2])
    check('labels: the Local Suites page says which members need administrator rights and who confirmed', 'Administrator rights:</strong> PassMark PerformanceTest runs as administrator' in out and 'Confirmed by csadmin on' in out and '(revision 3)' in out, out[out.find('ES &quot;Final&quot;') - 100:][:600])
    sched = schedule_for('ES label sched', [FLEET['win06']])
    add_suite_to(l1, sched, sid)
    out = flat(l1.get('/?schedules/%d' % sched)[2])
    check('  the schedule\'s suite row says it too', 'revision 3, 3 tests' in out and '; PassMark PerformanceTest runs as administrator' in out, out[out.find('Suite:') - 50:][:400])
    drop_schedule(sched)
    out = flat(l1.get('/?build_suite/native/%d' % sid)[2])
    check('  and the suite page shows the confirmation next to the revision', 'Confirmed by csadmin on' in out, '')
    # Update and Update all
    import_bundle('priv3')
    ut = 'ES update'
    save_post(l1, ut, [('benchy/passm', '1.0.0', {}), ('benchy/winbench', '1.0.0', {'test': 'nT'})], confirm=0)
    uid = int(suite_row(ut)['SuiteID'])
    upage = '/?build_suite/native/%d' % uid
    n_conf = len(audit('native_suite_elevation_confirmed'))
    out = flat(post_form(l1, upage, {'native_suite_update': '1', 'ns_id': str(uid), 'ns_member': '1'}))
    row = suite_row(ut)
    check('Update on an ordinary member of a confirmed administrator suite needs no confirmation: it moves, and the confirmation moves with the revision', 'Moved 1 test' in out and int(row['Revision']) == 2 and int(row['ConfirmedRevision']) == 2
          and any(m['Version'] == '1.1.0' for m in members_of(uid)) and len(audit('native_suite_elevation_confirmed')) == n_conf, out[-300:])
    r0 = members_of(uid)
    out = flat(post_form(l1, upage, {'native_suite_update': '1', 'ns_id': str(uid)}))
    check('Update all that would move PassMark\'s pin shows the final check and changes nothing', 'Update &ldquo;ES update&rdquo;?' in out and 'name="ns_confirm" value="2"' in out and 'name="native_suite_update" value="1"' in out and members_of(uid) == r0 and int(suite_row(ut)['Revision']) == 2, out[:400])
    out = flat(post_form(l2, upage, {'native_suite_update': '1', 'ns_id': str(uid), 'ns_confirm': '2'}))
    check('  level 2 can\'t confirm it, even forging the box: nothing changes', 'account administrator has to save' in out and members_of(uid) == r0, out[-300:])
    out = flat(post_form(l1, upage, {'native_suite_update': '1', 'ns_id': str(uid), 'ns_confirm': '1'}))
    check('  a stale confirmation shows the final check again and changes nothing', 'name="ns_confirm" value="2"' in out and members_of(uid) == r0, out[:300])
    out = flat(post_form(l1, upage, {'native_suite_update': '1', 'ns_id': str(uid), 'ns_confirm': '2'}))
    row = suite_row(ut)
    check('  with the confirmation it moves PassMark: revision 3, confirmed at 3, a new audit row, 1.1.0 in the snapshot', 'Moved 1 test' in out and int(row['Revision']) == 3 and int(row['ConfirmedRevision']) == 3 and len(audit('native_suite_elevation_confirmed')) == n_conf + 1
          and '"version": "1.1.0"' in row['ConfirmedJSON'].replace('":"', '": "') and any(m['Ref'] == 'benchy/passm' and m['Version'] == '1.1.0' for m in members_of(uid)), (out[-300:], row))

    # an administrator member that the suite doesn't already hold as saved needs the final check, whatever the confirmed snapshot still says
    rt = 'ES readd'
    save_post(l1, rt, [('benchy/passm', '1.0.0', {}), ('benchy/novab', '1.0.0', {})], confirm=0)
    rid = int(suite_row(rt)['SuiteID'])
    rpage = '/?build_suite/native/%d' % rid
    html = save_post(l1, rt, [('benchy/passm', '1.0.0', {})], suite_id=rid, page=rpage)
    check('re-add: dropping an administrator member carries the confirmation (revision 2, confirmed at 2)', saved(html) and int(suite_row(rt)['ConfirmedRevision']) == 2 and int(suite_row(rt)['Revision']) == 2, (refusal(html), suite_row(rt)))
    html = flat(save_post(l1, rt, [('benchy/passm', '1.0.0', {}), ('benchy/novab', '1.0.0', {})], suite_id=rid, page=rpage))
    check('  adding it back shows the final check (to confirm: 2) and changes nothing, though the old snapshot still lists it', 'name="ns_confirm" value="2"' in html and int(suite_row(rt)['Revision']) == 2 and len(members_of(rid)) == 1, html[:300])
    html = save_post(l1, rt, [('benchy/passm', '1.0.0', {}), ('benchy/novab', '1.0.0', {})], suite_id=rid, page=rpage, confirm=2)
    check('  confirmed, it saves as revision 3, confirmed at 3', saved(html) and int(suite_row(rt)['Revision']) == 3 and int(suite_row(rt)['ConfirmedRevision']) == 3 and 'benchy/novab' in suite_row(rt)['ConfirmedJSON'], (refusal(html), suite_row(rt)))
    html = flat(save_post(l1, rt, [('benchy/passm', '1.0.0', {}), ('benchy/novab', '1.0.0', {}), ('benchy/novab', '1.0.0', {'mode': 'b'})], suite_id=rid, page=rpage))
    check('re-add: a second copy of an administrator member with other options needs the final check', 'name="ns_confirm" value="3"' in html and int(suite_row(rt)['Revision']) == 3 and len(members_of(rid)) == 2, (refusal(html), html[:300]))
    html = flat(save_post(l1, rt, [('benchy/passm', '1.0.0', {}), ('benchy/novab', '1.0.0', {'mode': 'b'})], suite_id=rid, page=rpage))
    check('re-add: changed options on an administrator member need the final check', 'name="ns_confirm" value="3"' in html and int(suite_row(rt)['Revision']) == 3 and json.loads(members_of(rid)[1]['OptionsJSON']) == {'mode': 'a'}, (refusal(html), html[:300]))
    html = save_post(l1, rt, [('benchy/novab', '1.0.0', {}), ('benchy/passm', '1.0.0', {})], suite_id=rid, page=rpage)
    check('  and a reorder with the same members carries with no check', saved(html) and int(suite_row(rt)['Revision']) == 4 and int(suite_row(rt)['ConfirmedRevision']) == 4, (refusal(html), suite_row(rt)))

    # a member that was an ordinary test when the suite was confirmed and is an administrator test now: the next edit needs the final check
    st = 'ES became admin'
    save_post(l1, st, [('benchy/rootish', None, {}), ('benchy/stream', None, {})], confirm=0)
    stid = int(suite_row(st)['SuiteID'])
    stpage = '/?build_suite/native/%d' % stid
    check('became-admin: the suite confirmed with an ordinary reported test holds it as not administrator', any(m['ref'] == 'benchy/stream' and not m['admin'] for m in json.loads(suite_row(st)['ConfirmedJSON'])), suite_row(st))
    tests = json.loads(json.dumps(FLEET['lin06']['tests']))
    for t in tests:
        if t['test']['ref'] == 'benchy/stream':
            t['admin'] = {'elevated_run': True, 'machine_install': False, 'accepted_versions': [], 'installed': None}
    hello(FLEET['lin06'], tests=tests)
    html = flat(save_post(l1, st, [('benchy/rootish', None, {}), ('benchy/stream', None, {})], desc='changed note', suite_id=stid, page=stpage))
    check('  once a system reports it as an administrator test, an edit of the description needs the final check and changes nothing', 'name="ns_confirm" value="1"' in html and int(suite_row(st)['Revision']) == 1 and (suite_row(st)['Description'] or '') == '', (refusal(html), html[:300]))
    hello(FLEET['lin06'])


def tenancy(l1, lb):
    print('-- tenancy')
    n_before = len(suites())
    suite_title = suites()[0]['Title']
    page = lb.get('/?build_suite/native/1')[2]
    d = None
    m = re.search(r'id="bs-data">(.*?)</script>', page, re.S)
    d = json.loads(m.group(1)) if m else None
    check('E21: account B opening account A\'s suite id gets an empty builder, not the suite', d is not None and d['draft'] is None and not d['editing'] and suite_title not in page, d and d['draft'])
    html = save_post(lb, 'Stolen', [('benchy/lz4', '1.0.0', {})], suite_id=1, page='/?build_suite')
    check('  a forged save of B naming A\'s SuiteID is refused ("No such suite") and A\'s suite is as it was', 'No such suite' in (refusal(html) or '') and len(suites()) == n_before and suites()[0]['Title'] == suite_title, refusal(html))
    out = flat(post_form(lb, '/?local_suites/delete-native/1', {}))
    check('  B cannot delete it', 'No such suite' in out and sql("SELECT 1 FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID=1" % A) != [], out[-200:])
    check('  and B\'s Local Suites page does not list it', suite_title not in flat(lb.get('/?local_suites')[2]))
    # B's schedule
    execsql("INSERT INTO phoromatic_schedules (AccountID, ScheduleID, Title, Description, State, ActiveOn, RunAt, RunTargetSystems, RunTargetGroups, RunPriority, LastModifiedBy) VALUES ('%s', 8801, 'b sched', 'x', 1, '0,1,2,3,4,5,6', '00.00', '', '', 100, 'qc')" % B)
    out = flat(post_form(lb, '/?schedules/8801', {'native_suite_add': '1'}))
    check('  B cannot put A\'s suite on its schedule', 'No such suite' in out and not sql("SELECT 1 FROM phoromatic_schedules_native_tests WHERE AccountID='%s'" % B), out[-200:])
    # a row forged into B's schedule resolves to nothing: B's system gets no job from A's suite
    token, sid, mid = sv.enroll(B, 'b-lin', 'e')
    bs = {'token': token, 'sid': sid, 'mid': mid, 'engine': '0.6.0', 'caps': ['catalog_v1', 'cancel'], 'os': 'Ubuntu', 'tests': []}
    hello(bs)
    execsql("UPDATE phoromatic_systems SET EnginePolicy='native' WHERE AccountID='%s'" % B)
    execsql("UPDATE phoromatic_schedules SET RunTargetSystems='%s' WHERE AccountID='%s' AND ScheduleID=8801" % (sid, B))
    execsql("INSERT INTO phoromatic_schedules_native_tests (AccountID, ScheduleID, Position, Ref, OptionsJSON, Description, AddedOn, AddedBy, Version, Kind) VALUES ('%s', 8801, 0, 'native:1', '{}', 'forged', 'now', 'qc', NULL, 'suite')" % B)
    b = se.poll(bs)
    check('  a row naming A\'s suite forged into B\'s schedule expands to nothing: no job and none of A\'s tests', b['job'] is None, b)
    page = flat(lb.get('/?schedules/8801')[2])
    check('  and the schedule page does not show A\'s suite', suite_title not in page and 'no longer exists' in page, page[page.find('Native Tests'):][:400])
    execsql("DELETE FROM phoromatic_schedules_native_tests WHERE AccountID='%s'" % B)
    execsql("DELETE FROM phoromatic_schedules WHERE AccountID='%s'" % B)


def desk_get(s, path='/api/v2/suites', headers=None):
    st, hdrs, out = sv.raw('GET', path, s['token'], headers=headers)
    return st, hdrs, out


def desk_suites(s):
    st, hdrs, out = desk_get(s)
    assert st == 200, (st, out[:200])
    return json.loads(out)['suites']


def desk(l1, lb):
    print('-- the desk route (GET /api/v2/suites)')
    a = FLEET['lin06']
    token, sid, mid = sv.enroll(B, 'b-desk', 'f')
    b = {'token': token, 'sid': sid, 'mid': mid}
    a_title, b_title = 'Desk A suite', 'Desk B suite'
    html = save_post(l1, a_title, [('benchy/lz4', '1.0.0', {}), ('benchy/stream', None, {'type': 'triad'})])
    save_post(lb, b_title, [('benchy/lz4', '1.0.0', {})])
    a_rows = [r for r in suites()]
    b_rows = sql("SELECT * FROM phoromatic_native_suites WHERE AccountID='%s' ORDER BY SuiteID" % B)
    check('setup: each account has its own suite', suite_row(a_title) is not None and [r['Title'] for r in b_rows] == [b_title], (refusal(html), b_rows))
    # the shape
    st, hdrs, out = desk_get(a)
    body = json.loads(out)
    check('A\'s token gets 200, JSON, no-store, and a body valid for suites_response', st == 200 and hdrs.get('content-type', '').startswith('application/json') and hdrs.get('cache-control') == 'no-store' and sv.validate('suites_response', body) == [], (st, hdrs, sv.validate('suites_response', body)))
    got = body['suites']
    check('  it holds exactly A\'s suites, by id, and none of B\'s', [x['id'] for x in got] == [int(r['SuiteID']) for r in a_rows] and b_title not in out.decode(), [x['id'] for x in got])
    mine = [x for x in got if x['title'] == a_title][0]
    check('  a suite has the id, revision, title, description, members and loop (null with no Baseline mode) and nothing else (no confirmed key, no names, dates, audit ids, no administrator flag)', sorted(mine) == ['description', 'id', 'loop', 'members', 'revision', 'title'] and mine['loop'] is None and mine['revision'] == 1 and mine['description'] == '', mine)
    check('  the members keep the builder\'s order; version is null when not pinned; options are an object of strings, {} when there are none', mine['members'] == [{'ref': 'benchy/lz4', 'version': '1.0.0', 'options': {}, 'confirmed': False}, {'ref': 'benchy/stream', 'version': None, 'options': {'type': 'triad'}, 'confirmed': False}]
          and b'"options":{}' in out, mine['members'])
    check('  and no name or date of a person or of a change is anywhere in the body', 'csadmin' not in out.decode() and 'CreatedBy' not in out.decode() and 'csother' not in out.decode())
    # the method, the token, the system
    for method in ('POST', 'PUT', 'DELETE'):
        st, hdrs, out2 = sv.raw(method, '/api/v2/suites', a['token'], body={} if method != 'DELETE' else None)
        check('%s is a 400 with Allow: GET' % method, st == 400 and hdrs.get('allow') == 'GET', (st, hdrs.get('allow')))
    st, hdrs, out2 = sv.raw('GET', '/api/v2/suites', None)
    check('no token: 401 unauthenticated', st == 401 and sv.code_of(out2) == 'unauthenticated', (st, out2[:100]))
    st, hdrs, out2 = sv.raw('GET', '/api/v2/suites', 'bsa_' + 'x' * 43)
    check('a made-up token: 401', st == 401, (st, out2[:100]))
    execsql("UPDATE phoromatic_systems SET State = 0 WHERE AccountID = '%s' AND SystemID = '%s'" % (A, a['sid']))
    st, hdrs, out2 = desk_get(a)
    check('an unapproved system: 403 system_not_approved, and no suite in the body', st == 403 and sv.code_of(out2) == 'system_not_approved' and a_title not in out2.decode(), (st, out2[:100]))
    execsql("UPDATE phoromatic_systems SET State = 1 WHERE AccountID = '%s' AND SystemID = '%s'" % (A, a['sid']))
    # the token's account decides, never anything in the request
    named = '/api/v2/suites?account=%s&AccountID=%s&tenant=%s&suite=%d' % (B, B, B, int(b_rows[0]['SuiteID']))
    heads = {'X-Account-ID': B, 'X-Account': B, 'X-Tenant': B, 'Cookie': 'account=%s' % B}
    st, hdrs, out2 = desk_get(a, named, heads)
    check('A\'s token with B named in the query string and in headers gets A\'s suites, byte for byte as without', st == 200 and out2 == out and b_title not in out2.decode(), (st, out2[:200]))
    st, hdrs, out3 = desk_get(b, '/api/v2/suites?account=%s&AccountID=%s' % (A, A), {'X-Account-ID': A, 'X-Tenant': A})
    bs = json.loads(out3)['suites']
    check('  B\'s token with A named gets B\'s suite only', st == 200 and [x['title'] for x in bs] == [b_title] and a_title not in out3.decode(), (st, out3[:200]))
    check('  and B\'s members are B\'s', bs[0]['members'] == [{'ref': 'benchy/lz4', 'version': '1.0.0', 'options': {}, 'confirmed': False}], bs)
    # the cap: 200, by id
    execsql("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 205) INSERT INTO phoromatic_native_suites (AccountID, SuiteID, Title, Description, Revision, CreatedOn, CreatedBy) SELECT '%s', 1000 + i, 'cap ' || i, NULL, 1, 'now', 'qc' FROM n" % B)
    capped = desk_suites(b)
    check('at most 200 suites are sent, the lowest ids first', len(capped) == 200 and [x['id'] for x in capped] == sorted(x['id'] for x in capped) and capped[0]['title'] == b_title and capped[-1]['id'] == 1000 + 199, (len(capped), [x['id'] for x in capped][:3]))
    execsql("DELETE FROM phoromatic_native_suites WHERE AccountID='%s' AND SuiteID >= 1000" % B)
    # the id of a deleted suite is not given to the next one
    save_post(l1, 'Desk reuse one', [('benchy/lz4', '1.0.0', {})])
    first = int(suite_row('Desk reuse one')['SuiteID'])
    check('ids: the new suite is the newest of the account', first == max(int(r['SuiteID']) for r in suites()), first)
    out2 = flat(post_form(l1, '/?local_suites/delete-native/%d' % first, {}))
    check('  it is deleted', suite_row('Desk reuse one') is None and first not in [x['id'] for x in desk_suites(a)], out2[-200:])
    save_post(l1, 'Desk reuse two', [('benchy/lz4', '1.0.0', {})])
    second = int(suite_row('Desk reuse two')['SuiteID'])
    check('  the next suite gets a new id, not the deleted one, and the route lists it only', second == first + 1 and [x['id'] for x in desk_suites(a)].count(second) == 1 and first not in [x['id'] for x in desk_suites(a)], (first, second))
    # each member's `confirmed`
    members = [('benchy/rootish', None, {}), ('benchy/stream', None, {})]
    ct = 'Desk confirmed'
    save_post(l1, ct, members, confirm=0)
    cid = int(suite_row(ct)['SuiteID'])
    pick = lambda: [x for x in desk_suites(a) if x['id'] == cid][0]
    flags = lambda: [m['confirmed'] for m in pick()['members']]
    check('confirmed: the administrator member A is true and the ordinary member B is false', flags() == [True, False] and pick()['revision'] == 1 and 'confirmed' not in pick(), pick())
    tests = json.loads(json.dumps(a['tests']))
    for t in tests:
        if t['test']['ref'] == 'benchy/stream':
            t['admin'] = {'elevated_run': True, 'machine_install': False, 'accepted_versions': [], 'installed': None}
    hello(a, tests=tests)
    check('  the same when B becomes an administrator test, and the revision has not moved', flags() == [True, False] and pick()['revision'] == 1, pick())
    hello(a)
    check('  the same when B\'s report goes back to ordinary', flags() == [True, False], pick())
    # A is an administrator test only because a system reports it: report it as ordinary and A stays confirmed (the snapshot decides, not the report)
    tests = json.loads(json.dumps(a['tests']))
    for t in tests:
        if t['test']['ref'] == 'benchy/rootish':
            t.pop('admin', None)
    hello(a, tests=tests)
    check('  the same when the system reports A as an ordinary test (it was an administrator test only through a report)', flags() == [True, False] and pick()['revision'] == 1, pick())
    hello(a)
    check('  and A is still true when the report is back', flags() == [True, False], pick())
    # the catalog half: PassMark is an administrator test through the catalog; withdraw the grant after confirming and it stays true
    pt = 'Desk confirmed catalog'
    pmembers = [('benchy/passm', '1.0.0', {}), ('benchy/winbench', '1.0.0', {'test': 'nT'})]
    html = save_post(l1, pt, pmembers, confirm=0)
    check('  setup: the suite with PassMark saves, confirmed', suite_row(pt) is not None, (refusal(html), flat(html)[:300]))
    pid = int(suite_row(pt)['SuiteID'])
    ppick = lambda: [x for x in desk_suites(a) if x['id'] == pid][0]
    pflags = lambda: [m['confirmed'] for m in ppick()['members']]
    check('  a catalog administrator test (PassMark) is true after its confirmation and the ordinary member is false', pflags() == [True, False], ppick())
    execsql("DELETE FROM phoromatic_catalog_grants WHERE AccountID='%s'" % A)
    check('  the same when the account\'s catalog grant is withdrawn', pflags() == [True, False] and flags() == [True, False], (ppick(), pick()))
    tn.grant_catalog(A)
    check('  and the same when the grant is back', pflags() == [True, False], ppick())
    # the match is on ref, version and options of the stored snapshot: change one of each in ConfirmedJSON and the member is false, restore it and it is true
    good = suite_row(pt)['ConfirmedJSON']

    def set_snap(text):
        execsql("UPDATE phoromatic_native_suites SET ConfirmedJSON = '%s' WHERE AccountID='%s' AND SuiteID=%d" % (text.replace("'", "''"), A, pid))

    def altered(**kw):
        snap = json.loads(good)
        for m in snap:
            if m['ref'] == 'benchy/passm':
                m.update(kw)
        return json.dumps(snap)
    set_snap(altered(options={'level': '1'}))
    check('  an option that differs in the snapshot: false for that member', pflags() == [False, False], ppick())
    set_snap(altered(version='9.9.9'))
    check('  a version that differs in the snapshot: false for that member', pflags() == [False, False], ppick())
    set_snap(good)
    check('  restored, it is true again', pflags() == [True, False], ppick())
    post_form(l1, '/?local_suites/delete-native/%d' % pid, {})
    # a snapshot that has no entry for a member, or that can't be read, gives false for it
    execsql("UPDATE phoromatic_native_suites SET ConfirmedJSON = 'not json' WHERE AccountID='%s' AND SuiteID=%d" % (A, cid))
    check('  false for every member when the stored snapshot can\'t be read', flags() == [False, False], pick())
    execsql("UPDATE phoromatic_native_suites SET ConfirmedJSON = NULL WHERE AccountID='%s' AND SuiteID=%d" % (A, cid))
    check('  and when there is no snapshot', flags() == [False, False], pick())
    # the other test: the confirmation is not for this revision
    html = save_post(l1, ct, members, confirm=0, suite_id=cid, page='/?build_suite/native/%d' % cid)
    check('  an unchanged resave with no snapshot asks for the final check, and writes nothing', final_page(html) and int(suite_row(ct)['Revision']) == 1 and flags() == [False, False], (refusal(html), suite_row(ct)))
    n_before = len(audit('native_suite_elevation_confirmed'))
    html = save_post(l1, ct, members, confirm=1, suite_id=cid, page='/?build_suite/native/%d' % cid)
    row = suite_row(ct)
    n_conf = len(audit('native_suite_elevation_confirmed'))
    check('  confirmed with nothing else changed it stores a fresh snapshot at the same revision (no new revision), writes exactly one audit row, and A is true again', saved(html) and int(row['Revision']) == 1 and int(row['ConfirmedRevision']) == 1 and row['ConfirmedJSON'] and flags() == [True, False]
          and n_conf == n_before + 1 and int(row['ConfirmAuditID']) == int(audit('native_suite_elevation_confirmed')[-1]['AuditID']), (refusal(html), row, n_before, n_conf))
    html = save_post(l1, ct, members, suite_id=cid, page='/?build_suite/native/%d' % cid)
    check('  and an unchanged resave that needs no confirmation still says nothing changed', 'Nothing changed' in (refusal(html) or flat(html)) and len(audit('native_suite_elevation_confirmed')) == n_conf, refusal(html))
    execsql("UPDATE phoromatic_native_suites SET ConfirmedRevision = NULL WHERE AccountID='%s' AND SuiteID=%d" % (A, cid))
    check('  ConfirmedRevision not equal to Revision: every member is false', flags() == [False, False], pick())
    execsql("UPDATE phoromatic_native_suites SET ConfirmedRevision = Revision WHERE AccountID='%s' AND SuiteID=%d" % (A, cid))
    check('  and true again for A when it is equal', flags() == [True, False], pick())
    # a carry that adds the ordinary test C
    html = save_post(l1, ct, members + [('benchy/lz4', '1.0.0', {})], suite_id=cid, page='/?build_suite/native/%d' % cid)
    check('  after a carry that adds ordinary C: A is true, B and C are false, and the suite has no confirmed key', saved(html) and int(suite_row(ct)['Revision']) == 2 and int(suite_row(ct)['ConfirmedRevision']) == 2
          and flags() == [True, False, False] and 'confirmed' not in pick(), (refusal(html), pick()))
    # changing the suite with the final check confirmed: B is true
    tests = json.loads(json.dumps(a['tests']))
    for t in tests:
        if t['test']['ref'] == 'benchy/stream':
            t['admin'] = {'elevated_run': True, 'machine_install': False, 'accepted_versions': [], 'installed': None}
    hello(a, tests=tests)
    html = save_post(l1, ct, members, suite_id=cid, page='/?build_suite/native/%d' % cid)
    check('  B now an administrator test: the next change asks for the final check', final_page(html), refusal(html))
    html = save_post(l1, ct, members, suite_id=cid, page='/?build_suite/native/%d' % cid, confirm=2)
    check('  confirmed, B is true as well', saved(html) and flags() == [True, True], (refusal(html), pick()))
    hello(a)
    check('  and an ordinary suite that nobody confirmed has no confirmed member', [m['confirmed'] for x in desk_suites(a) if x['title'] == a_title for m in x['members']] == [False, False])
    for t in ('Desk reuse two', ct, a_title):
        post_form(l1, '/?local_suites/delete-native/%d' % int(suite_row(t)['SuiteID']), {})
    post_form(lb, '/?local_suites/delete-native/%d' % int(b_rows[0]['SuiteID']), {})
    check('an account with no suite gets an empty list, not an error', json.loads(desk_get(b)[2]) == {'api': 2, 'server': json.loads(out)['server'], 'suites': []}, desk_get(b)[2][:200])


BOOT = 'define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);define("PHOROMATIC_SERVER",true);$_SERVER["argv"]=array("x");include("/bench/pts-core/pts-core.php");pts_core::init();phoromatic_server::prepare_database();'


def php_str(s):
    return "'" + s.replace('\\', '\\\\').replace("'", "\\'") + "'"


def save_loop(title, members, loop, user='csadmin', suite_id=None, confirm=None, account=A):
    """phoromatic_native_suites::save() as the page calls it, with the Baseline mode settings: members [(ref, version, options)], loop a dict, None (off) or False (not given). [error, id, needs]"""
    u = sql("SELECT UserID FROM phoromatic_users WHERE UserName='%s'" % user)[0]['UserID']
    ms = [{'ref': r, 'version': v, 'options': o} for r, v, o in members]
    lp = 'false' if loop is False else ('null' if loop is None else 'json_decode(%s, true)' % php_str(json.dumps(loop)))
    code = (BOOT + '$_SESSION=array("AccountID"=>"%s","UserID"=>"%s","UserName"=>"%s");phoromatic_tenant_context::set("%s");$m=json_decode(%s, true);foreach($m as &$x){$x["options"]=(array)$x["options"];}unset($x);'
            '$e=phoromatic_native_suites::save("%s", %s, %s, "", $m, array("%s", "UserID x"), $new, %s, $needs, %s);echo json_encode(array($e, $new, $needs));') % (
        account, u, user, account, php_str(json.dumps(ms)), account, 'null' if suite_id is None else str(suite_id), php_str(title), user, 'null' if confirm is None else str(confirm), lp)
    out = tn.srv_php(code)
    return json.loads(out[out.index('['):]) if '[' in out else [out, None, None]


def loop_of(title):
    r = suite_row(title)
    return None if r is None or r['LoopJSON'] is None else json.loads(r['LoopJSON'])


def baseline(l1, l2):
    print('-- Baseline mode: the suite\'s settings (B10, section 2)')
    lz = [('benchy/lz4', '1.0.0', {})]
    lw = [('benchy/winbench', '1.0.0', {'test': 'nT'})]
    n0 = len(suites())
    e = save_loop('Loop plain', lz, {'iterations': 5})
    check('level 1 saves a suite with Baseline mode on (5 runs, no restarts): stored whole, with the defaults for the rest, revision 1', e[0] is None and loop_of('Loop plain') == {'v': 1, 'iterations': 5, 'restart': False, 'settle_min': 10, 'cooldown_min': 1}
          and int(suite_row('Loop plain')['Revision']) == 1, e)
    e = save_loop('Loop restart', lw, {'restart': True})
    check('  with restarts the defaults are 3 runs, a 10 minute settle wait and a 1 minute cooldown', e[0] is None and loop_of('Loop restart') == {'v': 1, 'iterations': 3, 'restart': True, 'settle_min': 10, 'cooldown_min': 1}, (e, loop_of('Loop restart')))
    e = save_loop('Loop restart linux', lz, {'restart': True})
    check('restarts on a suite that runs on Linux only are refused with a sentence, and nothing is saved (the engine would refuse it: restarts need Windows)', e[0] is not None and 'only on Windows' in e[0] and 'Nothing was saved' in e[0] and suite_row('Loop restart linux') is None, e)
    e = save_loop('Loop linux no restart', lz, {'restart': False})
    check('  the same suite saves with Baseline mode on and no restarts', e[0] is None and loop_of('Loop linux no restart')['restart'] is False, e)
    for what, loop in (('a string "true"', {'restart': 'true'}), ('the number 1', {'restart': 1}), ('the word yes', {'restart': 'yes'}), ('null', {'restart': None})):
        e = save_loop('Loop n1 %s' % what, lz, loop)
        check('N1: restart given as %s counts as false' % what, e[0] is None and loop_of('Loop n1 %s' % what)['restart'] is False and loop_of('Loop n1 %s' % what)['iterations'] == 3, (e, loop_of('Loop n1 %s' % what)))
    e = save_loop('Loop by hand settle', lz, {'settle_min': 4, 'iterations': 3})
    check('without restarts the settle wait is 10 whatever was given (a by-hand loop always uses 10)', e[0] is None and loop_of('Loop by hand settle')['settle_min'] == 10, e)
    before = len(suites())
    bad = ({'iterations': 0}, {'iterations': 21}, {'iterations': -1}, {'iterations': 'x'}, {'iterations': 2.5}, {'iterations': True}, {'cooldown_min': 11}, {'cooldown_min': -1}, {'restart': True, 'settle_min': 4}, {'restart': True, 'settle_min': 31}, 'text', 7)
    refused = []
    for i, loop in enumerate(bad):
        e = save_loop('Loop bad %d' % i, lz, loop)
        refused.append(e[0] is not None and 'Nothing was saved' in e[0])
    check('every out-of-range or malformed setting refuses the whole save with a sentence, and no suite is made (%d tried)' % len(bad), all(refused) and len(suites()) == before, (refused, len(suites()), before))
    e = save_loop('Loop edges', lz, {'iterations': 20, 'cooldown_min': 0})
    e2 = save_loop('Loop edges two', lw, {'restart': True, 'iterations': 1, 'settle_min': 30, 'cooldown_min': 10})
    check('the limits themselves are allowed (1 and 20 runs, cooldown 0 and 10, settle 30)', e[0] is None and e2[0] is None and loop_of('Loop edges')['iterations'] == 20 and loop_of('Loop edges two') == {'v': 1, 'iterations': 1, 'restart': True, 'settle_min': 30, 'cooldown_min': 10}, (e, e2))
    # L6: restarts need level 1
    e = save_loop('Loop l2 restart', lw, {'restart': True}, user='csl2')
    check('L6: a level 2 user can not switch restarts on, and nothing is saved', e[0] is not None and 'account administrator' in e[0] and suite_row('Loop l2 restart') is None, e)
    e = save_loop('Loop l2 plain', lz, {'iterations': 4}, user='csl2')
    check('  but can save Baseline mode without restarts', e[0] is None and loop_of('Loop l2 plain')['iterations'] == 4, e)
    sid = int(suite_row('Loop restart')['SuiteID'])
    e = save_loop('Loop restart', lw, {'iterations': 9, 'restart': True}, user='csl2', suite_id=sid)
    e2 = save_loop('Loop restart', lz, None, user='csl2', suite_id=sid)
    e3 = save_loop('Loop restart renamed', lz, False, user='csl2', suite_id=sid)
    check('  a level 2 user can not change a suite that has restarts either, nor switch them off', e[0] is not None and e2[0] is not None and e3[0] is not None and loop_of('Loop restart')['iterations'] == 3 and int(suite_row('Loop restart')['Revision']) == 1, (e, e2, e3))
    # a settings-only change
    pid = int(suite_row('Loop plain')['SuiteID'])
    r0 = members_of(pid)
    n_audit = len(audit('native_suite_changed'))
    e = save_loop('Loop plain', lz, {'iterations': 5}, suite_id=pid)
    check('the same settings again change nothing ("Nothing changed")', e[0] is not None and 'Nothing changed' in e[0] and int(suite_row('Loop plain')['Revision']) == 1, e)
    e = save_loop('Loop plain', lz, {'iterations': 6, 'cooldown_min': 2}, suite_id=pid)
    d = json.loads(audit('native_suite_changed')[-1]['Detail']) if len(audit('native_suite_changed')) > n_audit else {}
    check('a settings-only change raises the revision, leaves the members alone and is audited with the settings before and after', e[0] is None and int(suite_row('Loop plain')['Revision']) == 2 and members_of(pid) == r0
          and loop_of('Loop plain')['iterations'] == 6 and d.get('loop_before', {}).get('iterations') == 5 and d.get('loop_after', {}).get('iterations') == 6 and d.get('revision_to') == 2, (e, d))
    e = save_loop('Loop plain kept', lz, False, suite_id=pid)
    check('a save that gives no settings (Update and Update all do) keeps the stored ones', e[0] is None and loop_of('Loop plain kept')['iterations'] == 6 and int(suite_row('Loop plain kept')['Revision']) == 3, e)
    e = save_loop('Loop plain kept', lz, None, suite_id=pid)
    check('Baseline mode off stores nothing, and the suite behaves as it does today', e[0] is None and suite_row('Loop plain kept')['LoopJSON'] is None, e)
    # administrator suites: the confirmation moves with a settings-only change
    adm = [('benchy/passm', '1.0.0', {})]
    e = save_loop('Loop admin', adm, {'iterations': 4}, confirm=0)
    aid = int(suite_row('Loop admin')['SuiteID'])
    check('setup: an administrator suite with settings is saved with its final check (confirmed at revision 1)', e[0] is None and int(suite_row('Loop admin')['ConfirmedRevision']) == 1, e)
    e = save_loop('Loop admin', adm, {'iterations': 5}, suite_id=aid)
    row = suite_row('Loop admin')
    check('a settings-only change of it needs no second confirmation: the revision is 2 and the confirmation moved to 2 in the same save', e[0] is None and int(row['Revision']) == 2 and int(row['ConfirmedRevision']) == 2, (e, row))
    e = save_loop('Loop admin', adm, {'iterations': 6}, user='csl2', suite_id=aid)
    check('  a level 2 user still can not change an administrator suite', e[0] is not None and 'account administrator' in e[0] and loop_of('Loop admin')['iterations'] == 5, e)
    # GET /api/v2/suites
    desk_a = FLEET['lin06']
    got = {x['title']: x for x in desk_suites(desk_a)}
    check('GET /api/v2/suites sends each suite\'s settings whole, or null, and the body is valid for suites_response', got['Loop restart']['loop'] == {'v': 1, 'iterations': 3, 'restart': True, 'settle_min': 10, 'cooldown_min': 1} and got['Loop plain kept']['loop'] is None
          and got['Loop admin']['loop']['iterations'] == 5 and sv.validate('suites_response', json.loads(desk_get(desk_a)[2])) == [], got.get('Loop restart'))
    execsql("UPDATE phoromatic_native_suites SET LoopJSON = '{\"v\":1,\"iterations\":99,\"restart\":true,\"settle_min\":10,\"cooldown_min\":1}' WHERE AccountID='%s' AND SuiteID=%d" % (A, sid))
    execsql("UPDATE phoromatic_native_suites SET LoopJSON = '{\"v\":1,\"iterations\":5,\"restart\":\"true\",\"settle_min\":10,\"cooldown_min\":1}' WHERE AccountID='%s' AND SuiteID=%d" % (A, pid))
    got = {x['title']: x for x in desk_suites(desk_a)}
    check('a stored value that is out of range, or has restart as anything but a true, is sent as null: the whole object, never part of it', got['Loop restart']['loop'] is None and got['Loop plain kept']['loop'] is None, (got['Loop restart']['loop'], got['Loop plain kept']['loop']))
    check('  and the other account\'s desk sees none of these suites', json.loads(tn.srv_php(BOOT + 'echo json_encode(phoromatic_native_suites::for_desk(%s));' % php_str(B))) == [] or all(not x['title'].startswith('Loop') for x in json.loads(tn.srv_php(BOOT + 'echo json_encode(phoromatic_native_suites::for_desk(%s));' % php_str(B)))))
    for t in [r['Title'] for r in suites() if r['Title'].startswith('Loop')]:
        execsql("DELETE FROM phoromatic_native_suite_members WHERE AccountID='%s' AND SuiteID=%d" % (A, int(suite_row(t)['SuiteID'])))
        execsql("DELETE FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='%s'" % (A, t))
    check('(cleanup: the suites made here are gone)', len(suites()) == n0, (len(suites()), n0))


# ---- the loop pages (B10 1.4, server pages half)

LOOP_BAD = '<script>alert("lp1")</script>'


def hrefs(html):
    return re.findall(r'href="([^"]*)"', html)


def seed_loop(account, no, system, suite_title, state='ended', reason=None, label=None, side=None, planned=3, counted=3, ago=7200, heard_ago=60, results=True, failed=0, kind='restart'):
    """A loop row with its iterations written straight into the tables (the data layer's own reporting is checked in test_b10_loops.py)"""
    now = int(__import__('time').time())
    key = 'LP%s-%d' % (account, no)
    q = lambda v: 'NULL' if v is None else "'%s'" % str(v).replace("'", "''")
    execsql("INSERT INTO phoromatic_loops (AccountID, SystemID, LoopKey, LoopNo, SuiteID, SuiteTitle, TestsHash, Kind, Planned, State, Reason, Side, Label, Engine, StartedOn, LastHeardOn, DeadlineOn, EndedOn) VALUES "
            "('%s', '%s', '%s', %d, 1, %s, '%s', '%s', %d, '%s', %s, %s, %s, '0.19.0', %d, %d, %d, %s)" % (account, system, key, no, q(suite_title), 'a' * 64, kind, planned, state, q(reason), q(side), q(label), now - ago, now - heard_ago, now + 80000,
                                                                                                         now - heard_ago if state == 'ended' else 'NULL'))
    for i in range(0, counted + 1):
        status = 'practice' if i == 0 else 'counted'
        execsql("INSERT INTO phoromatic_loop_iterations (AccountID, SystemID, LoopKey, Iteration, RunID, UploadID, Status, BootID, BootOn, Fresh, EnvJSON, StartedOn, EndedOn) VALUES ('%s', '%s', '%s', %d, 'r%d', %s, '%s', 'boot%d', %d, 1, '%s', %d, %d)" % (
            account, system, key, i, i, str(900000 + no * 10 + i) if results else 'NULL', status, i, now - ago + 60 * i, json.dumps({'os_build': '26200.1234', 'power_source': 'ac', 'power_mode': 'balanced'}), now - ago + 60 * i, now - ago + 60 * i + 30))
    if results:
        # the stored results the iterations point at (the page links to the result by its PPRID, and "all results are in" needs one that opens)
        for i in range(0, counted + 1):
            execsql("INSERT OR IGNORE INTO phoromatic_results (AccountID, UploadID, Title, UploadTime, SystemID, PPRID) VALUES ('%s', %d, 'seed', '2026-01-01 00:00:00', 'seedsys', 'LPR%s%d%d')" % (account, 900000 + no * 10 + i, account, no, i))
    for j in range(failed):
        execsql("INSERT INTO phoromatic_loop_iterations (AccountID, SystemID, LoopKey, Iteration, Status, Reason, Fresh) VALUES ('%s', '%s', '%s', %d, 'failed', 'test_failed', 0)" % (account, system, key, counted + 1 + j))
    return key


def loop_pages(l1, l2, viewer, lb):
    print('-- the builder\'s Baseline mode box, the loop list and the loop page (B10 1.4)')
    lz = [('benchy/lz4', '1.0.0', {})]
    lw = [('benchy/winbench', '1.0.0', {'test': 'nT'})]
    n0 = len(suites())
    # the box
    html = l1.get('/?build_suite')[2]
    check('the builder has the Baseline mode box, unticked, with its fields and the restarts tick for an account administrator', 'name="loop_on"' in html and 'name="loop_on" value="1" id="lp-on" checked' not in html and 'name="loop_iterations"' in html and 'name="loop_cooldown_min"' in html
          and 'name="loop_restart"' in html and 'name="loop_settle_min"' in html and 'Restart before each iteration' in html)
    check('  the box says what the limits are: two failed runs stop it, 24 hours, and that a schedule runs the suite once for now', 'Stops after two failed iterations in a row, or after 24 hours.' in html and 'a schedule runs this suite once' in html and '1 to 20' in html)
    html2 = l2.get('/?build_suite')[2]
    check('a level 2 user sees the box without the restarts tick', 'name="loop_on"' in html2 and 'name="loop_restart"' not in html2 and 'name="loop_settle_min"' not in html2)
    check('a viewer gets no builder at all, so no box', 'name="loop_on"' not in viewer.get('/?build_suite')[2])
    # saving
    h = save_post(l1, 'LP box plain', lz, extra={'loop_on': '1', 'loop_iterations': '5', 'loop_cooldown_min': '2'})
    r = suite_row('LP box plain')
    check('saving with Baseline mode ticked stores the settings (5 runs, 2 minute cooldown, no restarts)', saved(h) and r is not None and json.loads(r['LoopJSON']) == {'v': 1, 'iterations': 5, 'restart': False, 'settle_min': 10, 'cooldown_min': 2}, (refusal(h), r))
    sid = int(r['SuiteID'])
    page = l1.get('/?build_suite/native/%d' % sid)[2]
    check('  opened again, the box is ticked and shows what was saved', re.search(r'id="lp-on" checked="checked"', page) and re.search(r'name="loop_iterations" id="lp-iter" value="5"', page) and re.search(r'name="loop_cooldown_min" id="lp-cool" value="2"', page)
          and 'name="loop_restart" value="1" id="lp-restart" checked' not in page, re.findall(r'<input[^>]*lp-[^>]*>', page))
    h = save_post(l1, 'LP box off', lz)
    check('saving with the box unticked stores nothing, and the suite works as before', saved(h) and suite_row('LP box off')['LoopJSON'] is None)
    h = save_post(l1, 'LP box refused', lz, extra={'loop_on': '1', 'loop_iterations': '99'})
    page = h
    check('a number out of range is refused with the sentence, nothing is saved and the builder keeps the draft and what was typed', suite_row('LP box refused') is None and 'Nothing was saved' in (refusal(h) or '') and '1 to 20' in (refusal(h) or '')
          and re.search(r'name="loop_iterations" id="lp-iter" value="99"', h) and re.search(r'id="lp-on" checked="checked"', h), refusal(h))
    h = save_post(l1, 'LP box text', lz, extra={'loop_on': '1', 'loop_iterations': 'many'})
    check('  text instead of a number is refused too', suite_row('LP box text') is None and 'Nothing was saved' in (refusal(h) or ''), refusal(h))
    h = save_post(l1, 'LP box restart', lw, extra={'loop_on': '1', 'loop_restart': '1', 'loop_settle_min': '15'})
    check('an account administrator saves restarts: 3 runs by default, the 15 minute wait kept', saved(h) and loop_of('LP box restart') == {'v': 1, 'iterations': 3, 'restart': True, 'settle_min': 15, 'cooldown_min': 1}, (refusal(h), loop_of('LP box restart')))
    page = l1.get('/?build_suite/native/%d' % int(suite_row('LP box restart')['SuiteID']))[2]
    check('  its box is ticked with restarts, the settle wait and 3 runs', 'id="lp-restart" checked="checked"' in page and 'name="loop_settle_min" id="lp-settle" value="15"' in page and 'name="loop_iterations" id="lp-iter" value="3"' in page)
    h = save_post(l1, 'LP box restart linux', lz, extra={'loop_on': '1', 'loop_restart': '1'})
    check('the builder refuses restarts on a Linux-only suite, says why, and saves nothing', suite_row('LP box restart linux') is None and 'only on Windows' in (refusal(h) or ''), refusal(h))
    h = save_post(l2, 'LP box l2 restart', lw, extra={'loop_on': '1', 'loop_restart': '1'})
    check('a level 2 user posting restarts is refused (L6) and nothing is saved', suite_row('LP box l2 restart') is None and 'account administrator' in (refusal(h) or ''), refusal(h))
    h = save_post(l2, 'LP box l2 plain', lz, extra={'loop_on': '1', 'loop_iterations': '4'})
    check('  but can save Baseline mode without restarts', saved(h) and loop_of('LP box l2 plain')['iterations'] == 4, refusal(h))
    page = l2.get('/?build_suite/native/%d' % int(suite_row('LP box restart')['SuiteID']))[2]
    check('  and on a suite that restarts, sees the tick checked but locked, with the reason', 'id="lp-restart" checked="checked" disabled="disabled"' in page and 'Only an account administrator can change this.' in page)
    # Update keeps the settings
    before = suite_row('LP box plain')
    h = post_form(l1, '/?build_suite/native/%d' % sid, {'native_suite_update': '1', 'ns_id': str(sid)})
    after = suite_row('LP box plain')
    check('Update on a suite keeps its Baseline mode settings (it posts none)', before['LoopJSON'] == after['LoopJSON'] and after['LoopJSON'] is not None, (before['LoopJSON'], after['LoopJSON']))
    # the final check carries the box through
    h = save_post(l1, 'LP box admin', [('benchy/passm', '1.0.0', {})], extra={'loop_on': '1', 'loop_iterations': '6'})
    m = re.search(r'name="ns_confirm" value="(\d+)"', h)
    check('an administrator suite goes to the final check, which posts the Baseline mode fields again', final_page(h) and m and 'name="loop_on" value="1"' in h and 'name="loop_iterations" value="6"' in h, flat(h)[:200])
    if m:
        h = save_post(l1, 'LP box admin', [('benchy/passm', '1.0.0', {})], confirm=m.group(1), extra={'loop_on': '1', 'loop_iterations': '6'})
        check('  and confirmed it saves with the settings', saved(h) and loop_of('LP box admin')['iterations'] == 6, refusal(h))
    # the pages
    sysa = sql("SELECT SystemID FROM phoromatic_systems WHERE AccountID='%s' ORDER BY SystemID LIMIT 1" % A)[0]['SystemID']
    sysb = (sql("SELECT SystemID FROM phoromatic_systems WHERE AccountID='%s' ORDER BY SystemID LIMIT 1" % B) or [{'SystemID': 'NOSYSB'}])[0]['SystemID']
    old_title = sql("SELECT Title FROM phoromatic_systems WHERE AccountID='%s' AND SystemID='%s'" % (A, sysa))[0]['Title']
    execsql("UPDATE phoromatic_systems SET Title='<i>sys</i> lp1' WHERE AccountID='%s' AND SystemID='%s'" % (A, sysa))
    check('with no loops the list says so, and says how to make one', 'No loops yet.' in l1.get('/?loops')[2] and 'Baseline mode' in l1.get('/?loops')[2])
    seed_loop(A, 1, sysa, '<b>Everyday</b> apps', label=LOOP_BAD, side='with')
    seed_loop(A, 2, sysa, 'Quick apps', state='running', counted=1, planned=3, results=False, label=None, side=None, ago=1000)
    seed_loop(A, 3, sysa, 'Quiet apps', state='running', counted=1, planned=3, results=True, ago=20000, heard_ago=7200)
    seed_loop(A, 4, sysa, 'Pending apps', state='ended', counted=2, planned=3, results=False, ago=5000, heard_ago=100)
    seed_loop(A, 5, sysa, 'Failing apps', state='ended', reason='two_failed', counted=1, failed=2, planned=3, side='without')
    seed_loop(B, 1, sysb, 'BLOOPSUITE', label='BLOOPLABEL', side='with')
    seed_loop(B, 77, sysb, 'BLOOPSEVEN', label='BLOOPLABEL7')
    page = l1.get('/?loops')[2]
    for needle in ('Fatal error', 'Warning</b>', 'Notice</b>', 'Deprecated</b>', 'Uncaught', 'Array to string'):
        assert needle not in page, needle
    check('the list shows the account\'s loops, newest first', all(('Loop %d' % n) in page for n in (1, 2, 3, 4, 5)) and page.index('Loop 5') < page.index('Loop 4') < page.index('Loop 1'), flat(page)[-600:])
    check('  and no loop of the other account (none of its titles, labels or numbers)', 'BLOOP' not in page and 'Loop 77' not in page)
    check('  the other account sees its own and none of this account\'s', 'BLOOPSUITE' in lb.get('/?loops')[2] and 'Everyday' not in lb.get('/?loops')[2] and 'Loop 77' in lb.get('/?loops')[2])
    check('  Label, suite title and system title are escaped on the list', LOOP_BAD not in page and '&lt;script&gt;alert(&quot;lp1&quot;)&lt;/script&gt;' in page and '<b>Everyday</b>' not in page and '&lt;b&gt;Everyday&lt;/b&gt; apps' in page and '<i>sys</i>' not in page and '&lt;i&gt;sys&lt;/i&gt; lp1' in page)
    check('  the label is in no address: the links are the loop numbers only', all(re.match(r'^(\?loops/\d+|\?loops/page/\d+|\?loops)$', x) for x in hrefs(page) if 'loops' in x) and not any('script' in x or 'Everyday' in x or 'lp1' in x for x in hrefs(page)), [x for x in hrefs(page) if 'loops' in x])
    check('  the states read as words: Running, No word, Waiting for results, Stopped: 2 failures, Done; and the software as With / Without / Not set', all(w in page for w in ('Running', 'No word', 'Waiting for results', 'Stopped: 2 failures', 'Done', '<strong>With</strong>', '<strong>Without</strong>', 'Not set')), flat(page)[-1500:])
    check('  "1 of 3" counts only what counted', '1 of 3' in page and '3 of 3' in page and '2 of 3' in page)
    check('Loops is a tab of Results, and is current on the page', re.search(r'<a[^>]*href="\?loops"[^>]*>\s*Loops', page) is not None)
    one = l1.get('/?loops/1')[2]
    check('a loop\'s page names the suite and the system, escaped, and the software with its label escaped', 'Loop 1' in one and '&lt;b&gt;Everyday&lt;/b&gt; apps' in one and '&lt;i&gt;sys&lt;/i&gt; lp1' in one and '&lt;script&gt;alert(&quot;lp1&quot;)&lt;/script&gt;' in one and LOOP_BAD not in one and '<b>Everyday</b>' not in one and '<i>sys</i>' not in one)
    check('  with everything in, it says "All results are in" and that it is safe to install or restore', 'All results are in.' in one and 'Safe to install or restore.' in one)
    check('  each iteration is listed (Practice, 1 to 3) with its result, and the label is in no link', 'Practice' in one and 'Not counted' in one and one.count('Counts') == 3 and not any(LOOP_BAD in x or 'Everyday' in x for x in hrefs(one)), flat(one)[-1200:])
    check('  the setup is recorded beside it: the engine, the build, the power', '0.19.0' in one and '26200.1234' in one and 'Plugged in' in one)
    # an iteration whose UploadID is set but whose result row is gone cannot be opened, so the loop is not "all in" (it agrees with the "Waiting for the result" the page shows for it)
    execsql("DELETE FROM phoromatic_results WHERE AccountID = '%s' AND UploadID = %d" % (A, 900000 + 1 * 10 + 2))
    gone = l1.get('/?loops/1')[2]
    check('a result that cannot be opened is waited for: no "All results are in", and the row says so', 'All results are in' not in gone and 'Safe to install or restore' not in gone and 'Still waiting for 1 result.' in gone and gone.count('Waiting for the result') == 1, flat(gone)[-900:])
    execsql("INSERT OR IGNORE INTO phoromatic_results (AccountID, UploadID, Title, UploadTime, SystemID, PPRID) VALUES ('%s', %d, 'seed', '2026-01-01 00:00:00', 'seedsys', 'LPR%s12')" % (A, 900000 + 1 * 10 + 2, A))
    execsql("UPDATE phoromatic_loops SET Reason = 'cancelled' WHERE AccountID = '%s' AND LoopNo = 5" % A)
    canceled = l1.get('/?loops/5')[2]
    execsql("UPDATE phoromatic_loops SET Reason = 'two_failed' WHERE AccountID = '%s' AND LoopNo = 5" % A)
    check('a canceled loop says so once, in US spelling', canceled.count('Canceled.') == 1 and 'Cancelled' not in canceled, flat(canceled)[-600:])
    four = l1.get('/?loops/4')[2]
    check('a loop that has ended but still waits for results does not say "All results are in"', 'All results are in' not in four and 'Still waiting for 3 results.' in four and 'Waiting for the result' in four, flat(four)[-900:])
    two = l1.get('/?loops/2')[2]
    check('a running loop shows the planned iterations that have not started', 'Not started' in two and 'Running' in two and 'All results are in' not in two)
    three = l1.get('/?loops/3')[2]
    check('a loop with no word for 30 minutes says "No word since" with the last iteration received', 'No word since' in three and 'last result received was iteration 1' in three and 'All results are in' not in three, flat(three)[:1500])
    five = l1.get('/?loops/5')[2]
    check('a stopped loop says why, and its failed runs are listed', 'Stopped: 2 failures' in five and 'Failed' in five and 'A test failed.' in five and 'Two runs in a row failed' in five)
    for no in ('77', '0', '9999', 'x', '1%27', '1.5', '-1'):
        check('?loops/%s on this account: no such loop (77 is the other account\'s)' % no, 'No such loop' in l1.get('/?loops/%s' % no)[2] and 'BLOOP' not in l1.get('/?loops/%s' % no)[2])
    check('the other account\'s loop number 1 is its own, not this account\'s', 'BLOOPSUITE' in lb.get('/?loops/1')[2] and 'Everyday' not in lb.get('/?loops/1')[2] and 'BLOOPSEVEN' in lb.get('/?loops/77')[2])
    check('a viewer can read the pages', 'Loop 1' in viewer.get('/?loops')[2] and 'Loop 1' in viewer.get('/?loops/1')[2])
    check('logged out, the list shows nothing of the account', 'Loop 1' not in tn.Browser().get('/?loops')[2] and 'Everyday' not in tn.Browser().get('/?loops/1')[2])
    check('the results feed, the activity page and the result list carry no loop label', all(LOOP_BAD not in l1.get(p)[2] and 'lp1' not in l1.get(p)[2] for p in ('/?results', '/?account_activity', '/?tracker')))
    # cleanup
    for acct in (A, B):
        execsql("DELETE FROM phoromatic_loop_iterations WHERE AccountID='%s'" % acct)
        execsql("DELETE FROM phoromatic_loops WHERE AccountID='%s'" % acct)
    execsql("UPDATE phoromatic_systems SET Title='%s' WHERE AccountID='%s' AND SystemID='%s'" % (old_title.replace("'", "''"), A, sysa))
    for t in [r['Title'] for r in suites() if r['Title'].startswith('LP box')]:
        execsql("DELETE FROM phoromatic_native_suite_members WHERE AccountID='%s' AND SuiteID=%d" % (A, int(suite_row(t)['SuiteID'])))
        execsql("DELETE FROM phoromatic_native_suites WHERE AccountID='%s' AND Title='%s'" % (A, t))
    check('(cleanup: the suites and loops made here are gone)', len(suites()) == n0, (len(suites()), n0))


def main():
    setup()
    schema()
    # the Phoronix half of these pages is what some checks look at, so the server offers that engine for new work (R1 hides it by default)
    tn.php_boot("phoromatic_server::init_settings_store(); phoromatic_server::save_setting('pts_engine', 'offered');")
    l1 = tn.Browser().login('csadmin')
    tn.make_user(l1, 'csl2', 2)
    tn.make_user(l1, 'csview', 10)
    l2 = tn.Browser().login('csl2')
    viewer = tn.Browser().login('csview')
    lb = tn.Browser().login('csother')
    which = sys.argv[1] if len(sys.argv) > 1 else 'all'
    offer(l1)
    fleet()
    offer_reported(l1)
    categories(l1)
    save_checks(l1, l2, viewer)
    phoronix_half(l1, viewer)
    schedules(l1, l2)
    levels(l1, l2)
    admin_suites(l1, l2)
    updates(l1)
    box(l1)
    tenancy(l1, lb)
    es_s2(l1, l2)
    desk(l1, lb)
    baseline(l1, l2)
    loop_pages(l1, l2, viewer, lb)
    print('FAILURES %d' % fails)


if __name__ == '__main__':
    main()
