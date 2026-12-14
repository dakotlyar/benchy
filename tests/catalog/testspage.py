#!/usr/bin/env python3
"""The Tests page (R1b part 1, design ideas/developing/benchy-native-tests-and-tickets.md). Driven by testspage.sh against a scratch server whose key table holds throw-away test
keys, with the bundles of make_page_bundles.php. Account A has the public and private catalogs; account B also has Games.

  T6  nothing imported: the empty state, the import link for a server administrator only
  T1  a catalog an account isn't granted is nowhere on its pages: list, filter, test page
  T4  an old PHP profile address still answers, so does ?tests_classic, and the link to it is always at the foot
  also: a title or ref from a signed catalog or a system's hello is shown as text, unknown refs are a 404, filters come from fixed lists, recent results are the account's own

Nothing here touches the machine's own Benchy: the server is a throw-away container.
"""
import os
import re
import sys
import urllib.parse

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'tenancy'))
import serve_e44 as sv  # noqa: E402
import tn  # noqa: E402

fails = 0
A = 'TPAGEA'
B = 'TPAGEB'
sql = tn.sql
execsql = tn.sql_exec


def check(what, ok, detail=''):
    global fails
    print('  %s  %s%s' % ('PASS' if ok else 'FAIL', what, '' if ok else ' :: ' + str(detail)[:600]))
    if not ok:
        fails += 1


def get(br, path):
    status, _, html = br.get(path)
    return status, html


def main_part(html):
    return html[html.find('<div class="bx-page">'):]


def titles(html):
    return re.findall(r'<td class="bx-testname">(?:<a [^>]*>)?(.*?)(?:</a>)?<div', html)


def setup():
    for user, aid in (('tpadmin', A), ('tpother', B)):
        r = tn.srv_sh('sh /bench/benchy server-account-create --user %s --email %s@example.com --account-id %s' % (user, user, aid), stdin=tn.PW + '\n')
        check('account %s made' % aid, 'Account created' in r, r)
    tn.grant_catalog(A)
    tn.grant_catalog(B)
    sv.admin('allow-http', 'on')


def empty(a, b):
    print('-- T6: no catalog')
    status, page = get(a, '/?tests')
    check('the page says no catalog is imported, and links the server administrator to the import', status == 200 and 'No test catalog is imported on this server yet' in page and 'href="?server_catalog"' in main_part(page), page[-900:])
    page = get(b, '/?tests')[1]
    check('another account is told to ask the server administrator, with no link', 'Ask your server administrator' in page and 'href="?server_catalog"' not in main_part(page), page[-900:])
    check('the Classic link is at the foot here too', 'href="?tests_classic"' in main_part(page))


def imports():
    for name in ('pub1', 'priv1', 'game1'):
        out = tn.cli('server-catalog-import', '/bundles/%s.zip' % name)
        check('bundle %s imported' % name, 'Imported the' in out, out)
    tn.grant_catalog(B, 'gaming')


def tenancy(a, b):
    print('-- T1: the grant')
    pa, pb = get(a, '/?tests')[1], get(b, '/?tests')[1]
    check('account B (Games granted) lists the game', 'Secret Game Bench' in pb and 'href="?tests/benchy/game"' in pb, titles(pb))
    check('account A does not, and no word of that catalog is on its page', 'Secret Game Bench' not in pa and 'benchy/game' not in pa and 'Games' not in main_part(pa), titles(pa))
    status, page = get(a, '/?tests/benchy/game')
    nothing = get(a, '/?tests/benchy/no-such-test')
    check('A\'s address for it is a 404 with the same page as a test that does not exist', status == 404 and nothing[0] == 404 and main_part(page) == main_part(nothing[1]) and 'Secret Game' not in page, (status, nothing[0]))
    check('B\'s shows it', get(b, '/?tests/benchy/game')[0] == 200 and 'Secret Game Bench' in get(b, '/?tests/benchy/game')[1])
    page = get(a, '/?tests&catalog=gaming')[1]
    check('A\'s catalog=gaming is ignored: the whole list, no filter in effect', titles(page) == titles(pa) and 'Clear filters' not in page, titles(page))
    check('B\'s catalog=gaming lists only the game', titles(get(b, '/?tests&catalog=gaming')[1]) == ['Secret Game Bench'])


def listing(a, viewer):
    print('-- the list and the filters')
    page = get(a, '/?tests')[1]
    check('rows are grouped by category in the fixed order', re.findall(r'scope="rowgroup">([^<]+)<', page) == ['CPU', 'Memory', 'Whole system'], re.findall(r'scope="rowgroup">([^<]+)<', page))
    check('a row has the newest version and the older count, platforms, licence and catalog', all(x in page for x in ('1.1.0', '+1 older', 'Linux, Windows', 'MIT', 'Free', 'Non-free', 'Needs administrator', 'Short')))
    check('titles and descriptions from a signed catalog are text', '<script>alert' not in page and '&lt;script&gt;alert' in page and '<img src=x' not in page)
    cases = [('cat=system', ['PassMark PerformanceTest']), ('os=linux&cat=system', []), ('admin=only', ['PassMark PerformanceTest']), ('len=short', ['Zstd Compression']),
             ('catalog=private', ['PassMark PerformanceTest']), ('q=zstd+compression', ['Zstd Compression'])]
    for query, want in cases:
        got = titles(get(a, '/?tests&' + query)[1])
        check('?tests&%s lists %s' % (query, want), got == want, got)
    check('  and with nothing left it says so', 'No tests match' in get(a, '/?tests&os=linux&cat=system')[1])
    check('a value outside the fixed lists is ignored', titles(get(a, '/?tests&cat=%27%3E%3Cb%3E&os=beos&admin=x&len=y&cat%5B%5D=cpu')[1]) == titles(page))
    out = get(a, '/?tests=&q=%22%3E%3Cscript%3Ex%3C%2Fscript%3E')[1]
    check('the search form\'s address works, and q comes back escaped', '<script>x' not in out and 'value="&quot;&gt;&lt;script&gt;x' in out and 'No tests match' in out, out[-900:])
    check('a viewer gets the list without the Build a suite and Run a benchmark buttons', 'Zstd Compression' in get(viewer, '/?tests')[1] and 'href="?benchmark">Run a benchmark' not in main_part(get(viewer, '/?tests')[1])
          and 'href="?benchmark">Run a benchmark</a>' in main_part(page))


def detail(a, b):
    print('-- a test\'s page')
    page = get(a, '/?tests/benchy/zstd')[1]
    check('both versions with their options and engine', 'Version 1.1.0' in page and 'Version 1.0.0' in page and 'Compression Level' in page and 'engine 0.6.0 or later' in page and 'What benchy/zstd measures.' in page)
    check('the administrator test says what it installs', 'installs PassMark PerformanceTest for all users' in get(a, '/?tests/benchy/passm')[1])
    check('an address with more segments is not the test', get(a, '/?tests/benchy/zstd/extra')[0] == 404)
    cur = [r for r in sql('PRAGMA table_info(phoromatic_results)')]
    for aid, title, profile in ((A, 'A run of zstd', 'benchy/zstd-1.0.0'), (B, 'B run of zstd', 'benchy/zstd-1.0.0'), (A, 'A run of another', 'benchy/zstd-fast-1.0.0')):
        upload = abs(hash(title)) % 100000
        execsql("INSERT INTO phoromatic_results (AccountID, ScheduleID, UploadID, SystemID, Title, UploadTime, PPRID) VALUES ('%s', 0, %d, 'x', '%s', '2026-12-14 10:00:00', 'PPR%d')" % (aid, upload, title, upload))
        execsql("INSERT INTO phoromatic_results_results (AccountID, UploadID, AbstractID, TestProfile, ComparisonHash) VALUES ('%s', %d, 1, '%s', 'h')" % (aid, upload, profile))
    page = get(a, '/?tests/benchy/zstd')[1]
    check('recent results: this account\'s, of this test only', 'A run of zstd' in page and 'B run of zstd' not in page and 'A run of another' not in page and len(cur) > 0, page[-700:])


def hello_names(a, b):
    print('-- names from a system\'s hello')
    token, sid, mid = sv.enroll(A, 'tp-lin', 'a')
    h = sv.example('hello_request')
    base = h['catalogue'][0]
    tests = []
    for ref, title in (('local/plain', 'Plain <b>bold</b> "title"'), ('local/<svg onload=x>', 'Hostile ref'), ('local/a b?c#d&e', 'Odd ref')):
        e = dict(base, test={'ref': ref, 'version': '1.0.0'}, title=title, description='<i>d</i>', options=[{'key': '<k>', 'label': '<l>', 'kind': 'choice', 'default': '<d>', 'choices': [{'key': '<c>', 'label': '<c>'}]}])
        tests.append(e)
    h['machine_id'] = mid
    h['system_info']['os']['name'] = 'Ubuntu'
    accepted = []
    for e in tests:
        status, body, _ = sv.jcall('/api/v2/agent/hello', dict(h, catalogue=accepted + [e]), token)
        if status == 200:
            accepted.append(e)
    refs = [e['test']['ref'] for e in accepted]
    check('the server took at least the plain one (%s)' % refs, 'local/plain' in refs, status)
    sv.jcall('/api/v2/agent/hello', dict(h, catalogue=accepted), token)
    page = get(a, '/?tests')[1]
    check('the reported section lists it with the system, and no markup from a hello is live', 'Reported by your systems' in page and 'Plain &lt;b&gt;bold&lt;/b&gt;' in page and 'tp-lin' in page
          and not any(x in page for x in ('<b>bold', '<svg onload', '<i>d</i>')), page[-1500:])
    check('another account does not see it', 'local/plain' not in get(b, '/?tests')[1])
    for ref in refs:
        parts = ref.split('/')
        href = '?tests/' + '/'.join(urllib.parse.quote(p, safe='') for p in parts)
        if len(parts) != 2:
            continue
        check('%r is linked with each segment encoded, and that address shows it' % ref, 'href="%s"' % href in page, re.findall(r'href="\?tests/local[^"]*"', page))
        status, out = get(a, '/' + href)
        check('  its page is text too', status == 200 and not any(x in out for x in ('<b>bold', '<svg onload', '<i>d</i>', '<k>', '<l>', '<d>', '<c>')), (status, out[-900:]))

    # hello refuses most hostile refs; the page doesn't rely on that. One put straight into the table the report is kept in:
    ref = 'local/a b?c#"<x>&d'
    execsql("INSERT INTO phoromatic_system_catalogue (AccountID, SystemID, Ref, Version, TestJSON, ReportedOn) VALUES ('%s', '%s', '%s', '1.0.0', '{\"title\":\"Seeded <u>ref</u>\"}', '2026-12-14 10:00:00')" % (A, sid, ref))
    page = get(a, '/?tests')[1]
    href = '?tests/local/' + urllib.parse.quote(ref.split('/')[1], safe='')
    check('a hostile ref is text, and its link is encoded', 'href="%s"' % href in page and '<x>' not in page and '<u>ref' not in page, re.findall(r'href="\?tests/local[^"]*"', page))
    status, out = get(a, '/' + href)
    check('  and that address shows its page, as text', status == 200 and 'Seeded &lt;u&gt;ref' in out and '<x>' not in out and '<u>ref' not in out, (status, out[-900:]))


def classic(a):
    print('-- T4: the Classic page')
    status, page = get(a, '/?tests_classic')
    check('?tests_classic answers with its heading', status == 200 and 'Classic (PHP) tests' in page, status)
    execsql("UPDATE phoromatic_systems SET CoreVersion=NULL")
    check('the link stays at the foot with PTS hidden and not in use', 'href="?tests_classic"' in main_part(get(a, '/?tests')[1]))
    d = tn.srv_sh("mkdir -p /var/lib/benchy/test-profiles/local/tp-qc && printf '<?xml version=\"1.0\"?><PhoronixTestSuite><TestInformation><Title>TP QC Classic</Title></TestInformation><TestProfile><Version>1.0.0</Version></TestProfile></PhoronixTestSuite>' > /var/lib/benchy/test-profiles/local/tp-qc/test-definition.xml && echo ok")
    status, page = get(a, '/?tests/local/tp-qc')
    check('an old profile address (?tests/<repo>/<name>) still shows the PHP profile', status == 200 and 'TP QC Classic' in page, (d, status, page[-600:]))


def main():
    setup()
    a = tn.Browser().login('tpadmin')
    b = tn.Browser().login('tpother')
    tn.make_user(a, 'tpviewer', 10)
    viewer = tn.Browser().login('tpviewer')
    empty(a, b)
    imports()
    tenancy(a, b)
    listing(a, viewer)
    detail(a, b)
    hello_names(a, b)
    classic(a)
    print('FAILURES %d' % fails)


main()
