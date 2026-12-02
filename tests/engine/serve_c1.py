#!/usr/bin/env python3
"""Runtime component updates, R1, the server side over HTTP: the two routes (auth matrix, 404 before an import, exact bytes after one, an unlisted hash) and the page upload (no
form token, a non-admin). Driven by serve.sh right after serve_u1.py, against the same scratch server; the account and its admin login already exist. Bundles c1 and c1-rogue are
in /bundles (tests/engine/make_bundles.php).
"""
import hashlib
import os
import re
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'catalog'))
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'tenancy'))
import tn  # noqa: E402
import serve_e44 as s  # noqa: E402

A = s.A
check = s.check
PHP, CLIENT = b'php zip 8.5.13', b'client zip 0.15.0'
SHA_PHP, SHA_CLIENT = hashlib.sha256(PHP).hexdigest(), hashlib.sha256(CLIENT).hexdigest()
IDX, FILE = '/api/v2/components/index.signed', '/api/v2/components/files/'
LIDX, LFILE = '/api/v2/components/linux-x64/index.signed', '/api/v2/components/linux-x64/files/'
TREE, DEB, APP = b'tree tarball 0.18.0', b'deb 0.18.0', b'appimage 0.18.0'
SHA_TREE, SHA_DEB, SHA_APP = hashlib.sha256(TREE).hexdigest(), hashlib.sha256(DEB).hexdigest(), hashlib.sha256(APP).hexdigest()


def main():
    token, sid, mid = s.enroll(A, 'comp-a', 'd')
    # ---- 404 before any import
    status, hdrs, out = s.raw('GET', IDX, token)
    check('no components imported: the index is a 404 not_found', status == 404 and s.code_of(out) == 'not_found', (status, out[:100]))
    check('  and so is a file', s.raw('GET', FILE + SHA_PHP, token)[0] == 404)

    # ---- the auth matrix
    tn.sql_exec('DELETE FROM phoromatic_v2_failures')
    for what, tok in (('no token', None), ('an unknown bsa_ token', 'bsa_' + 'A' * 43), ('a bench token (bbt_)', 'bbt_' + 'A' * 43)):
        for path in (IDX, FILE + SHA_PHP):
            status, hdrs, out = s.raw('GET', path, tok)
            check('%s: 401 unauthenticated on %s' % (what, path[12:34]), status == 401 and s.code_of(out) == 'unauthenticated', (status, out[:100]))
    tn.sql_exec('DELETE FROM phoromatic_v2_failures')
    tn.sql_exec("UPDATE phoromatic_systems SET State = 0 WHERE AccountID = '%s' AND SystemID = '%s'" % (A, sid))
    for path in (IDX, FILE + SHA_PHP):
        status, hdrs, out = s.raw('GET', path, token)
        check('an unapproved system: 403 system_not_approved on %s' % path[12:34], status == 403 and s.code_of(out) == 'system_not_approved', (status, out[:100]))
    tn.sql_exec("UPDATE phoromatic_systems SET State = 1 WHERE AccountID = '%s' AND SystemID = '%s'" % (A, sid))

    # ---- import, then exact bytes
    out = tn.cli('server-component-import', '/bundles/c1.zip')
    check('c1 imports: client 0.15.0 and php 8.5.13', 'Imported the component index' in out and 'php 8.5.13' in out and 'client 0.15.0' in out, out)
    status, hdrs, idx = s.raw('GET', IDX, token)
    stored = tn.srv_sh('cat %s/components/state.json' % tn.STORAGE)
    sha_idx = re.search(r'"signed_sha256":"([0-9a-f]{64})"', stored)
    check('GET index.signed: 200, exactly the stored file, no-store, octet-stream, nosniff', status == 200 and sha_idx and hashlib.sha256(idx).hexdigest() == sha_idx.group(1)
          and hdrs.get('cache-control') == 'no-store' and hdrs.get('content-type') == 'application/octet-stream' and hdrs.get('x-content-type-options') == 'nosniff', (status, hdrs))
    for name, sha, body in (('php', SHA_PHP, PHP), ('client', SHA_CLIENT, CLIENT)):
        status, hdrs, out = s.raw('GET', FILE + sha, token)
        check('GET files/%s: 200 with exactly the bytes' % name, status == 200 and out == body and hdrs.get('cache-control') == 'private, max-age=86400', (status, out[:60]))
    for what, h in (('an unlisted hash', 'c' * 64), ('too short', 'a' * 63), ('upper case', SHA_PHP.upper()), ('an engine file hash route', '../engine/files/' + SHA_PHP)):
        check('files route, %s: 404' % what, s.raw('GET', FILE + h, token)[0] == 404)
    for method in ('POST', 'PUT', 'DELETE'):
        status, hdrs, out = s.raw(method, IDX, token, body={})
        check('%s index.signed: 400 with Allow: GET' % method, status == 400 and hdrs.get('allow') == 'GET', (status, hdrs.get('allow')))
    check('another path under /components/ is a 404', s.raw('GET', '/api/v2/components/other', token)[0] == 404)
    check('the engine routes do not serve a component file', s.raw('GET', '/api/v2/engine/files/' + SHA_PHP, token)[0] == 404)

    # ---- the Linux set (B1): 404 before an import, the auth matrix, then its own bytes; the Windows routes and state stay as they were
    for path in (LIDX, LFILE + SHA_APP):
        check('no Linux bundle imported: %s is a 404 not_found' % path[12:40], s.raw('GET', path, token)[0] == 404)
    tn.sql_exec('DELETE FROM phoromatic_v2_failures')
    for what, tok in (('no token', None), ('an unknown bsa_ token', 'bsa_' + 'A' * 43), ('a bench token (bbt_)', 'bbt_' + 'A' * 43)):
        for path in (LIDX, LFILE + SHA_APP):
            status, hdrs, out = s.raw('GET', path, tok)
            check('Linux, %s: 401 unauthenticated on %s' % (what, path[12:40]), status == 401 and s.code_of(out) == 'unauthenticated', (status, out[:100]))
    tn.sql_exec('DELETE FROM phoromatic_v2_failures')
    tn.sql_exec("UPDATE phoromatic_systems SET State = 0 WHERE AccountID = '%s' AND SystemID = '%s'" % (A, sid))
    for path in (LIDX, LFILE + SHA_APP):
        status, hdrs, out = s.raw('GET', path, token)
        check('Linux, an unapproved system: 403 system_not_approved on %s' % path[12:40], status == 403 and s.code_of(out) == 'system_not_approved', (status, out[:100]))
    tn.sql_exec("UPDATE phoromatic_systems SET State = 1 WHERE AccountID = '%s' AND SystemID = '%s'" % (A, sid))
    win_state = tn.srv_sh('cat %s/components/state.json' % tn.STORAGE)
    win_idx = s.raw('GET', IDX, token)[2]
    out = tn.cli('server-component-import', '/bundles/l1.zip')
    check('l1 imports through the same command, into the Linux store: tree, deb and client', 'Imported the Linux component index' in out and 'benchy 0.18.0' in out and 'client 0.18.0' in out, out)
    check('the Windows store did not change (state.json and the index it serves)', tn.srv_sh('cat %s/components/state.json' % tn.STORAGE) == win_state and s.raw('GET', IDX, token)[2] == win_idx)
    status, hdrs, idx = s.raw('GET', LIDX, token)
    lstored = tn.srv_sh('cat %s/components-linux-x64/state.json' % tn.STORAGE)
    lsha = re.search(r'"signed_sha256":"([0-9a-f]{64})"', lstored)
    check('GET linux-x64/index.signed: 200, exactly the stored file, no-store, octet-stream, nosniff', status == 200 and lsha and hashlib.sha256(idx).hexdigest() == lsha.group(1)
          and hdrs.get('cache-control') == 'no-store' and hdrs.get('content-type') == 'application/octet-stream' and hdrs.get('x-content-type-options') == 'nosniff', (status, hdrs))
    check('the Linux index is not the Windows index', idx != win_idx and b'"linux-x64"' in idx)
    for name, sha, body in (('tree', SHA_TREE, TREE), ('deb', SHA_DEB, DEB), ('AppImage', SHA_APP, APP)):
        status, hdrs, out = s.raw('GET', LFILE + sha, token)
        check('GET linux-x64/files/%s: 200 with exactly the bytes' % name, status == 200 and out == body and hdrs.get('cache-control') == 'private, max-age=86400', (status, out[:60]))
        check('  and the Windows route does not serve it', s.raw('GET', FILE + sha, token)[0] == 404)
    check('a Windows file is not served by the Linux route', s.raw('GET', LFILE + SHA_PHP, token)[0] == 404)
    for what, h in (('an unlisted hash', 'c' * 64), ('too short', 'a' * 63), ('upper case', SHA_APP.upper())):
        check('Linux files route, %s: 404' % what, s.raw('GET', LFILE + h, token)[0] == 404)
    for method in ('POST', 'PUT', 'DELETE'):
        status, hdrs, out = s.raw(method, LIDX, token, body={})
        check('%s linux-x64/index.signed: 400 with Allow: GET' % method, status == 400 and hdrs.get('allow') == 'GET', (status, hdrs.get('allow')))
    check('another path under linux-x64/ is a 404', s.raw('GET', '/api/v2/components/linux-x64/other', token)[0] == 404)
    out = tn.cli('server-component-import', '/bundles/c1.zip')
    check('importing the Windows bundle again is "already imported", and the Linux store is unchanged', 'already imported' in out and tn.srv_sh('cat %s/components-linux-x64/state.json' % tn.STORAGE) == lstored, out)

    # ---- the page
    bundles = os.environ.get('BUNDLES', '/bundles')
    rogue = open(os.path.join(bundles, 'c1-rogue.zip'), 'rb').read()
    tn.cli('server-admin-grant', 'serveadmin')
    root = tn.Browser().login('serveadmin')
    page = root.get('/?server_catalog')[2]
    check('the page lists the components with their versions', 'Runtime component updates' in page and '<td>php</td><td>8.5</td><td>8.5.13</td><td>Offered</td>' in page and 'server-component-import' in page, re.sub(r'\s+', ' ', page)[-300:])
    hdr = {'Origin': 'http://127.0.0.1:%s' % tn.PORT}
    st_, _, page = root.multipart('/?server_catalog', {'components_import': '1', 'token_submit': 'wrong'}, {'components_bundle': ('c1-rogue.zip', rogue)}, headers=hdr)
    check('an upload without the form token is refused', 'form expired' in page and 'Refused' not in page, re.sub(r'\s+', ' ', page)[-200:])
    tok = root.token('/?server_catalog')
    st_, _, page = root.multipart('/?server_catalog', {'components_import': '1', 'token_submit': tok}, {'components_bundle': ('c1-rogue.zip', rogue)}, headers=hdr)
    check('a bundle signed by an unknown key is refused on the page', 'Refused (unknown_key)' in page, re.sub(r'\s+', ' ', page)[-200:])
    check('the page shows the Linux set, with each value from the bundle escaped', 'Linux components' in page and '<td>benchy-deb</td>' in page and '&lt;i&gt;&quot;x&quot;&lt;/i&gt; &amp; more' in page and '<i>"x"</i>' not in page, re.sub(r'\s+', ' ', page)[-400:])
    tok = root.token('/?server_catalog')
    l1 = open(os.path.join(bundles, 'l1.zip'), 'rb').read()
    st_, _, page = root.multipart('/?server_catalog', {'components_import': '1', 'token_submit': tok}, {'components_bundle': ('l1.zip', l1)}, headers=hdr)
    check('the page takes the Linux bundle too (here again: already imported, as the Linux set)', 'The Linux component index' in page and 'already imported' in page and 'Refused' not in page, re.sub(r'\s+', ' ', page)[-300:])
    tok = root.token('/?server_catalog')
    st_, _, page = root.multipart('/?server_catalog', {'components_import': '1', 'token_submit': tok}, {'components_bundle': ('l1-rogue.zip', open(os.path.join(bundles, 'l1-rogue.zip'), 'rb').read())}, headers=hdr)
    check('a Linux bundle signed by an unknown key is refused on the page', 'Refused (unknown_key)' in page, re.sub(r'\s+', ' ', page)[-200:])
    lbefore = tn.srv_sh('cat %s/components-linux-x64/state.json' % tn.STORAGE)
    before = tn.srv_sh('cat %s/components/state.json' % tn.STORAGE)
    tn.cli('server-admin-revoke', 'serveadmin')
    plain = tn.Browser().login('serveadmin')
    tok = plain.token('/?server_catalog')
    st_, _, page = plain.multipart('/?server_catalog', {'components_import': '1', 'token_submit': tok}, {'components_bundle': ('c1.zip', open(os.path.join(bundles, 'c1.zip'), 'rb').read())}, headers=hdr)
    check('a non-admin upload does nothing: no section, no import, no state change', 'Runtime component updates' not in page and tn.srv_sh('cat %s/components/state.json' % tn.STORAGE) == before and tn.srv_sh('cat %s/components-linux-x64/state.json' % tn.STORAGE) == lbefore)
    print('FAILURES %d' % s.fails)


if __name__ == '__main__':
    main()
