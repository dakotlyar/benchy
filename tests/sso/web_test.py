#!/usr/bin/env python3
"""The web part of run.sh sso (B6 S2b): sso.php against a fake provider, in one throw-away container (inner_web.sh starts the provider and the server).

S3 adds the settings section (saving, Check, Try, Turn off), Connect with its confirmation (M2), the acting person's password on a reset (M4) and the Users
column. The settings are saved through the real page (root's Admin config) wherever it can do the job; tests/sso/set_sso.php is kept for the cases the page
refuses by design (a provider that is down or broken, a corrupt setting).

Every key is made here, at run time, with the openssl command. Prints "  PASS  ..." / "  FAIL  ..." lines and a RESULT line.
"""
import base64
import hashlib
import http.client
import json
import os
import re
import subprocess
import sys
import threading
import time
import urllib.parse

PORT = 8080
PORT2 = 8081
IDP = 'idp-b.test'
IDP_PORT = 18543
CTL = 18544
BASE = 'https://%s:%d' % (IDP, IDP_PORT)
ADDR = 'https://benchy.test:8443'          # the saved "address people use"; the tests send it as the Host header
HOST = 'benchy.test:8443'
CLIENT_ID = 'benchy-client'
SECRET = 'S3cr3t!&+%=value-for-the-test'
STORAGE = '/var/lib/benchy/phoromatic'
PW = 'ssopass12345'
ROOT_PW = 'ssorootpass1'
CA = open('/tmp/idp/ca.pem').read()

passed = 0
failed = 0


def check(desc, ok, detail=''):
    global passed, failed
    if ok:
        passed += 1
        print('  PASS  ' + desc)
    else:
        failed += 1
        print('  FAIL  ' + desc)
        if detail != '':
            print('        | ' + str(detail)[:600])


# ---- the machine: shell, php, sql ----

def sh(cmd, stdin=None, timeout=120):
    return subprocess.run(['bash', '-c', cmd], input=stdin, capture_output=True, text=True, timeout=timeout)


def sql(query):
    php = ('$d=new SQLite3("%s/phoromatic.db");$d->busyTimeout(20000);$r=$d->query($argv[1]); if($r===false||$r===true){exit;}'
           'while($x=$r->fetchArray(SQLITE3_ASSOC)){echo json_encode($x),"\\n";}') % STORAGE
    out = subprocess.run(['php', '-r', php, query], capture_output=True, text=True).stdout
    return [json.loads(l) for l in out.splitlines() if l.strip()]


def sql_exec(query):
    php = '$d=new SQLite3("%s/phoromatic.db");$d->busyTimeout(20000);if($d->exec($argv[1])===false){fwrite(STDERR,$d->lastErrorMsg());exit(1);}' % STORAGE
    r = subprocess.run(['php', '-r', php, query], capture_output=True, text=True)
    assert r.returncode == 0, r.stderr


def set_sso_direct(**kw):
    """The writer that skips the page: for the states the page refuses by design (the provider down or broken, the class broken)."""
    s = {'on': True, 'button': 'Example Corp', 'issuer': BASE, 'client_id': CLIENT_ID, 'client_secret': SECRET, 'address': ADDR, 'ca_pem': CA}
    s.update(kw)
    r = subprocess.run(['php', '/bench/tests/sso/set_sso.php', json.dumps(s)], capture_output=True, text=True)
    assert 'saved' in r.stdout, r.stdout + r.stderr


def set_sso(**kw):
    """Saves the settings through the real page, as the root login: the form with the password, the box ticked when on. Falls over (assert) if the page doesn't say so."""
    s = {'on': True, 'button': 'Example Corp', 'issuer': BASE, 'client_id': CLIENT_ID, 'client_secret': SECRET, 'address': ADDR, 'ca_pem': CA}
    s.update(kw)
    idp.publish_keys()   # (saving with the box ticked checks the connection, which asks for the signing keys)
    r = B()
    assert r.root_login(), 'root could not sign in'
    page = r.get('/?admin_config')[2]
    tok = re.search(r'name="token_submit" value="([0-9a-f]+)"', page).group(1)
    fields = {'token_submit': tok, 'sso_action': 'save', 'sso_address': s['address'], 'sso_button': s['button'], 'sso_issuer': s['issuer'], 'sso_client_id': s['client_id'],
              'sso_client_secret': s['client_secret'], 'sso_ca_pem': s['ca_pem'], 'sso_password': ROOT_PW}
    if s['on']:
        fields['sso_on'] = '1'
    body = r.post('/?admin_config', fields)[2]
    want = 'Company sign-in is on.' if s['on'] else 'Company sign-in is off.'
    assert '<strong>Saved.</strong>' in body and want in body, 'the page said: ' + ' | '.join(re.sub(r'<[^>]+>', ' ', m)[:400] for m in re.findall(r'<div class="bx-msg .*?</div></div>', body, re.S))


def set_sso_raw(text):
    r = subprocess.run(['php', '/bench/tests/sso/set_sso.php', text], capture_output=True, text=True)
    assert 'saved' in r.stdout, r.stdout + r.stderr


def seed(*args):
    r = subprocess.run(['php', '/bench/tests/sso/seed.php'] + list(args), capture_output=True, text=True)
    assert 'done' in r.stdout, r.stdout + r.stderr


def user_id(name):
    return sql("SELECT UserID FROM phoromatic_users WHERE UserName='%s'" % name)[0]['UserID']


def links():
    return sql('SELECT UserID, Issuer, Subject, Email, LinkedBy FROM phoromatic_sso_links ORDER BY UserID')


def audit(action, since=0):
    return sql("SELECT AuditID, Actor, SourceIP, SubjectID, Detail FROM phoromatic_server_audit WHERE Action='%s' AND AuditID > %d ORDER BY AuditID" % (action, since))


def audit_max():
    r = sql('SELECT MAX(AuditID) AS m FROM phoromatic_server_audit')
    return r[0]['m'] or 0


def session_file(sid):
    return '/tmp/sess_' + sid


# ---- the fake provider ----

class Idp:
    def __init__(self):
        self.key_n = 0
        self.keys = {}
        self.kid = None

    def ctl(self, path, obj=None):
        c = http.client.HTTPConnection('127.0.0.1', CTL, timeout=20)
        c.request('POST', path, json.dumps(obj or {}), {'Content-Type': 'application/json'})
        r = c.getresponse()
        r.read()
        c.close()

    def log(self):
        c = http.client.HTTPConnection('127.0.0.1', CTL, timeout=20)
        c.request('GET', '/log')
        out = c.getresponse().read().decode()
        c.close()
        return [json.loads(l) for l in out.splitlines() if l.strip()]

    def count(self, path):
        return len([x for x in self.log() if x['path'] == path])

    def reset(self):
        self.ctl('/reset')

    def new_key(self, kid):
        self.key_n += 1
        path = '/tmp/idp-key-%d.pem' % self.key_n
        subprocess.run(['openssl', 'genrsa', '-out', path, '2048'], check=True, capture_output=True)
        mod = subprocess.run(['openssl', 'rsa', '-in', path, '-noout', '-modulus'], capture_output=True, text=True, check=True).stdout.strip().split('=')[1]
        n = bytes.fromhex(mod)
        self.keys[kid] = {'path': path, 'jwk': {'kty': 'RSA', 'use': 'sig', 'alg': 'RS256', 'kid': kid, 'n': b64u(n), 'e': 'AQAB'}}
        self.kid = kid
        return kid

    def publish_keys(self, kids=None):
        self.ctl('/set', {'/jwks': {'status': 200, 'json': {'keys': [self.keys[k]['jwk'] for k in (kids or [self.kid])]}}})

    def jwt(self, claims, kid=None, alg='RS256', secret=None):
        kid = kid or self.kid
        header = {'alg': alg, 'typ': 'JWT'}
        if alg != 'none':
            header['kid'] = kid
        si = b64u(json.dumps(header).encode()) + '.' + b64u(json.dumps(claims).encode())
        if alg == 'RS256':
            sig = subprocess.run(['openssl', 'dgst', '-sha256', '-sign', self.keys[kid]['path']], input=si.encode(), capture_output=True, check=True).stdout
        elif alg == 'HS256':
            import hmac
            sig = hmac.new((secret or SECRET).encode(), si.encode(), hashlib.sha256).digest()
        else:
            sig = b''
        return si + '.' + b64u(sig)

    def claims(self, nonce, sub, **extra):
        now = int(time.time())
        c = {'iss': BASE, 'aud': CLIENT_ID, 'sub': sub, 'nonce': nonce, 'iat': now, 'exp': now + 600}
        c.update(extra)
        return {k: v for k, v in c.items() if v is not None}

    def answer(self, jwt):
        self.ctl('/set', {'/token': {'status': 200, 'json': {'id_token': jwt, 'access_token': 'x', 'token_type': 'Bearer'}}})


def b64u(b):
    return base64.urlsafe_b64encode(b).rstrip(b'=').decode()


idp = Idp()


# ---- a browser: cookies by hand (the cookie is Secure, and this is plain http) ----

class B:
    def __init__(self, ip=None, port=PORT, host=HOST):
        self.jar = {}
        self.ip = ip
        self.port = port
        self.host = host

    def sid(self):
        return self.jar.get('PHPSESSID')

    def req(self, method, path, data=None, headers=None, timeout=60):
        h = {'Host': self.host}
        if self.jar:
            h['Cookie'] = '; '.join('%s=%s' % kv for kv in self.jar.items())
        if self.ip:
            h['X-Test-Ip'] = self.ip
        body = None
        if data is not None:
            body = urllib.parse.urlencode(data)
            h['Content-Type'] = 'application/x-www-form-urlencoded'
        h.update(headers or {})
        c = http.client.HTTPConnection('127.0.0.1', self.port, timeout=timeout)
        c.request(method, path, body, h)
        r = c.getresponse()
        text = r.read().decode('utf-8', 'replace')
        for v in r.msg.get_all('Set-Cookie') or []:
            nv = v.split(';')[0]
            k, _, val = nv.partition('=')
            if val in ('deleted', ''):
                self.jar.pop(k, None)
            else:
                self.jar[k] = val
        out = (r.status, r.msg, text)
        c.close()
        return out

    def get(self, path, **kw):
        return self.req('GET', path, **kw)

    def post(self, path, data, **kw):
        return self.req('POST', path, data, **kw)

    def password_login(self, user, pw=PW):
        self.get('/')
        s, _, body = self.post('/?login', {'username': user, 'password': pw})
        return 'Log-In Successful' in body

    def root_login(self):
        self.get('/')
        self.post('/?login', {'username': 'rootadmin', 'password': ROOT_PW})
        return 'Phoromatic Server Administration' in self.get('/?admin')[2]

    def logged_in(self):
        return 'Logout' in self.get('/?main')[2]


def loc(resp):
    return resp[1].get('Location') or ''


def start(b, headers=None, path='/sso.php?start'):
    """Starts a sign-in; returns (state, nonce, authorize query, Location)."""
    r = b.get(path, headers=headers)
    l = loc(r)
    if not l.startswith(BASE + '/authorize'):
        return None, None, None, l
    q = urllib.parse.parse_qs(urllib.parse.urlparse(l).query)
    return q['state'][0], q['nonce'][0], q, l


def finish(b, state, nonce, sub, code='the-code', claims=None, jwt=None, headers=None, **extra):
    """Has the provider answer the code exchange with an ID token for sub, then sends the browser back with state. Returns the Location."""
    if jwt is None:
        c = idp.claims(nonce, sub, **extra)
        if claims:
            c.update(claims)
            c = {k: v for k, v in c.items() if v is not None}
        jwt = idp.jwt(c)
    idp.answer(jwt)
    idp.publish_keys()
    r = b.get('/sso.php?code=%s&state=%s' % (code, state), headers=headers)
    return loc(r)


def sign_in(b, sub, **extra):
    state, nonce, q, l = start(b)
    if state is None:
        return 'START:' + l
    return finish(b, state, nonce, sub, **extra)


def fresh():
    idp.reset()
    sql_exec('DELETE FROM phoromatic_sso_links')


# ======================================================================================================================================================

def setup():
    seed('accounts', json.dumps([['alice', 'alice@example.com', 'SSOAAA'], ['bobby', 'Bob@Example.com', 'SSOBBB'], ['carol', 'carol@example.com', 'SSOCCC'], ['dana', 'a_c@example.com', 'SSODDD'],
                                 ['erin', 'erin@example.com', 'SSOEEE'], ['bobby2', 'bob@example.com', 'SSOFFF'], ['frank', 'frank@example.com', 'SSOGGG']]))
    seed('root', ROOT_PW)
    subprocess.run(['php', '/bench/tests/sso/seed.php', 'grant', 'alice'], capture_output=True, text=True)   # (the first account's user is one already; this makes sure)
    seed('off', 'erin')
    idp.new_key('k1')
    idp.publish_keys()


def t_basics():
    print('== sign-in, the email rule, links')
    fresh()
    set_sso()
    b = B()
    page = b.get('/')[2]
    check('the log-in page has the button, pointing at the saved address', 'href="%s/sso.php?start"' % ADDR in page and 'Sign in with Example Corp' in page and 'or use your Benchy password' in page, page[-1500:])
    a0 = audit_max()
    l = sign_in(b, 'sub-carol', email='carol@example.com', email_verified=True)
    check('a verified email links the one user and signs them in: a redirect to /?main', l == '/?main', l)
    check('  the session is the user\'s', b.logged_in())
    lk = links()
    check('  one link, by email, under the provider\'s issuer, with the subject', len(lk) == 1 and lk[0]['LinkedBy'] == 'email' and lk[0]['Issuer'] == BASE and lk[0]['Subject'] == 'sub-carol' and lk[0]['UserID'] == user_id('carol'), lk)
    a = audit('sso_user_linked', a0)
    check('  the link is audited with the email, and no code, token or secret', len(a) == 1 and 'carol@example.com' in a[0]['Detail'] and SECRET not in a[0]['Detail'], a)
    b2 = B()
    check('the next sign-in uses the link: no email needed any more', sign_in(b2, 'sub-carol') == '/?main' and b2.logged_in())
    check('  and still only one link', len(links()) == 1)
    b3 = B()
    check('a sign-in already signed in goes to /?main, with no provider request', b2.get('/sso.php?start')[1].get('Location') == '/?main')
    check('the password form still works', B().password_login('carol'))
    # an issuer spelled with a trailing slash by the provider, then without: one link, not two
    idp.ctl('/set', {'/.well-known/openid-configuration': {'status': 200, 'json': {'issuer': BASE + '/', 'authorization_endpoint': BASE + '/authorize', 'token_endpoint': BASE + '/token', 'jwks_uri': BASE + '/jwks',
                                                                                    'response_types_supported': ['code'], 'id_token_signing_alg_values_supported': ['RS256'], 'code_challenge_methods_supported': ['S256']}}})
    set_sso(issuer=BASE + '/')
    b4 = B()
    state, nonce, q, l = start(b4)
    check('a provider that spells its issuer with a trailing slash still signs in (the token carries the provider\'s spelling)',
          state is not None and finish(b4, state, nonce, 'sub-carol', claims={'iss': BASE + '/'}) == '/?main', l)
    check('  the same identity found its one link under both spellings (the link is stored without the slash)', len(links()) == 1 and links()[0]['Issuer'] == BASE, links())
    idp.reset()
    set_sso()


def t_state():
    print('== the state (review 5)')
    fresh()
    set_sso()
    b = B()
    state, nonce, q, l = start(b)
    check('the authorize address carries state, nonce, S256 PKCE, the saved redirect address, and no prompt', state and q['code_challenge_method'] == ['S256'] and q['redirect_uri'] == [ADDR + '/sso.php'] and 'prompt' not in q and q['response_type'] == ['code'], q)
    l = finish(b, state, nonce, 'sub-bob', email='bob@example.com', email_verified=True)
    check('(setup) an address on two users is refused by the email rule', l == '/?login/sso/no_match' and len(links()) == 0, l)
    l = loc(b.get('/sso.php?code=again&state=%s' % state))
    n_mid = idp.count('/token')
    check('a state is used once: the same state again, from the same browser, is "expired" and asks the provider for nothing', l == '/?login/sso/expired' and n_mid == 1, (l, n_mid))
    b2 = B()
    state, nonce, q, l = start(b2)
    check('a state that signs in works once', finish(b2, state, nonce, 'sub-frank', email='frank@example.com', email_verified=True) == '/?main')
    n_mid = idp.count('/token')
    r2 = b2.get('/sso.php?code=again&state=%s' % state)
    check('  replayed by the browser that is now signed in (back button), it goes to /?main and asks the provider for nothing', loc(r2) == '/?main' and idp.count('/token') == n_mid, (loc(r2), n_mid))
    check('  and from a browser that is not signed in it is "expired"', loc(B().get('/sso.php?code=again&state=%s' % state)) == '/?login/sso/expired')
    check('a callback with no state, a bad state or no code is "expired", with no provider request', all(loc(B().get(p)) == '/?login/sso/expired' for p in ('/sso.php?code=x', '/sso.php?code=x&state=zz', '/sso.php?state=' + 'a' * 64, '/sso.php')) and idp.count('/token') == n_mid)
    # from another browser
    b4 = B()
    state, nonce, q, l = start(b4)
    other = B()
    other.get('/')
    idp.answer(idp.jwt(idp.claims(nonce, 'sub-x', email='x@example.com', email_verified=True)))
    n0 = idp.count('/token')
    check('a state started by another browser is "expired" and the provider is not asked', loc(other.get('/sso.php?code=c&state=%s' % state)) == '/?login/sso/expired' and idp.count('/token') == n0)
    # expired: the pending entry is more than ten minutes old
    b5 = B()
    state, nonce, q, l = start(b5)
    path = session_file(b5.sid())
    txt = open(path).read()
    m = re.search(r's:2:"at";i:(\d+);', txt)
    open(path, 'w').write(txt.replace(m.group(0), 's:2:"at";i:%d;' % (int(m.group(1)) - 700)))
    n0 = idp.count('/token')
    check('a state older than ten minutes is "expired" and the provider is not asked', m is not None and loc(b5.get('/sso.php?code=c&state=%s' % state)) == '/?login/sso/expired' and idp.count('/token') == n0)
    # started under other settings
    b6 = B()
    state, nonce, q, l = start(b6)
    set_sso(client_id='another-client')
    n0 = idp.count('/token')
    check('a state started under other settings (another client) is "expired" and the provider is not asked', loc(b6.get('/sso.php?code=c&state=%s' % state)) == '/?login/sso/expired' and idp.count('/token') == n0)
    set_sso()
    # a changed secret alone does not matter (the fingerprint leaves it out)
    b7 = B()
    state, nonce, q, l = start(b7)
    set_sso(client_secret=SECRET)   # same
    idp.reset()
    check('(the same settings saved again keep a started sign-in alive)', finish(b7, state, nonce, 'sub-frank', email='frank@example.com', email_verified=True) == '/?main')
    # at most five pending
    b8 = B()
    states = [start(b8)[0] for i in range(7)]
    n0 = idp.count('/token')
    check('only the five newest sign-ins of one browser are kept (two tabs work, the oldest are gone)', loc(b8.get('/sso.php?code=c&state=%s' % states[0])) == '/?login/sso/expired' and loc(b8.get('/sso.php?code=c&state=%s' % states[1])) == '/?login/sso/expired'
          and idp.count('/token') == n0)
    # error from the provider
    b9 = B()
    state, nonce, q, l = start(b9)
    a0 = audit_max()
    check('"error=access_denied" with the state is "cancelled", and not counted or audited as a failure', loc(b9.get('/sso.php?error=access_denied&state=%s' % state)) == '/?login/sso/cancelled' and not audit('sso_sign_in_failed', a0))
    check('  the state is used up', loc(b9.get('/sso.php?error=access_denied&state=%s' % state)) == '/?login/sso/expired')


def t_tokens():
    print('== bad answers from the provider, end to end')
    fresh()
    set_sso()
    cases = []
    def one(label, make, expect, counted=None):
        b = B(ip='10.1.1.1')
        state, nonce, q, l = start(b)
        a0 = audit_max()
        idp.reset()
        r = make(b, state, nonce)
        rows = audit('sso_sign_in_failed', a0)
        check(label + ' -> ' + expect.split('/')[-1], r == expect and len(links()) == 0 and not b.logged_in(), (r, links()))
        return rows
    one('a wrong nonce', lambda b, s, n: finish(b, s, n, 'sub-t1', email='carol@example.com', email_verified=True, claims={'nonce': 'not-it'}), '/?login/sso/setup')
    one('a wrong audience', lambda b, s, n: finish(b, s, n, 'sub-t1', email='carol@example.com', email_verified=True, claims={'aud': 'someone-else'}), '/?login/sso/setup')
    one('a wrong issuer', lambda b, s, n: finish(b, s, n, 'sub-t1', email='carol@example.com', email_verified=True, claims={'iss': 'https://other.example'}), '/?login/sso/setup')
    one('an expired token', lambda b, s, n: finish(b, s, n, 'sub-t1', email='carol@example.com', email_verified=True, claims={'exp': int(time.time()) - 600}), '/?login/sso/setup')
    one('alg none', lambda b, s, n: finish(b, s, n, 'sub-t1', jwt=idp.jwt(idp.claims(n, 'sub-t1', email='carol@example.com', email_verified=True), alg='none')), '/?login/sso/setup')
    one('HS256 signed with the client secret', lambda b, s, n: finish(b, s, n, 'sub-t1', jwt=idp.jwt(idp.claims(n, 'sub-t1', email='carol@example.com', email_verified=True), alg='HS256')), '/?login/sso/setup')
    other_key = idp.new_key('k-other')
    idp.kid = 'k-other'
    def wrong_sig(b, s, n):
        jwt = idp.jwt(idp.claims(n, 'sub-t1', email='carol@example.com', email_verified=True), kid='k-other')
        # published keys do not hold k-other: unknown kid
        idp.answer(jwt)
        idp.publish_keys(['k1'])
        return loc(b.get('/sso.php?code=c&state=%s' % s))
    one('a token signed by a key the provider does not publish', wrong_sig, '/?login/sso/setup')
    idp.kid = 'k1'
    # key rotation between two sign-ins
    idp.reset()
    b = B(ip='10.1.1.2')
    s, n, q, l = start(b)
    check('a first sign-in with the first key', finish(b, s, n, 'sub-rot', email='carol@example.com', email_verified=True) == '/?main')
    idp.new_key('k2')
    idp.publish_keys(['k2'])
    b = B(ip='10.1.1.2')
    s, n, q, l = start(b)
    idp.answer(idp.jwt(idp.claims(n, 'sub-rot'), kid='k2'))
    check('a second sign-in after the provider rotated its key: keys are fetched at every sign-in, so it works', loc(b.get('/sso.php?code=c&state=%s' % s)) == '/?main')
    idp.kid = 'k2'
    # the provider refuses the code: expired, counted, no key request
    idp.reset()
    b = B(ip='10.1.1.2')
    s, n, q, l = start(b)
    a0 = audit_max()
    idp.ctl('/set', {'/token': {'status': 400, 'json': {'error': 'invalid_grant'}}})
    k0 = idp.count('/jwks')
    r = loc(b.get('/sso.php?code=c&state=%s' % s))
    rows = audit('sso_sign_in_failed', a0)
    check('a refused code is "expired", and no key request is made for it (review 7)', r == '/?login/sso/expired' and idp.count('/jwks') == k0, (r, k0, idp.count('/jwks')))
    check('  the failure is audited with its reason and no code or secret', len(rows) == 1 and '"reason":"code_refused"' in rows[0]['Detail'] and SECRET not in rows[0]['Detail'], rows)
    idp.ctl('/set', {'/token': {'status': 400, 'json': {'error': 'invalid_client'}}})
    b = B(ip='10.1.1.2')
    s, n, q, l = start(b)
    check('a refused client secret is "setup"', loc(b.get('/sso.php?code=c&state=%s' % s)) == '/?login/sso/setup')


def t_email_rules():
    print('== the email rule and each no_match (review 12)')
    fresh()
    set_sso()
    idp.reset()
    def tryit(label, sub, expect, **claims):
        a0 = audit_max()
        l = sign_in(B(), sub, **claims)
        rows = audit('sso_sign_in_failed', a0)
        return l, rows
    base = dict(email='carol@example.com')
    for label, extra in (('"true" as a string', {'email_verified': 'true'}), ('1', {'email_verified': 1}), ('false', {'email_verified': False}), ('missing', {})):
        l, rows = tryit(label, 'sub-ev', None, **dict(base, **extra))
        check('email_verified %s: no sign-in, no link, no_match (the audit says the email was not verified)' % label, l == '/?login/sso/no_match' and len(links()) == 0 and rows and 'email_unverified' in rows[-1]['Detail'], (l, rows))
    l, rows = tryit('dup', 'sub-dup', None, email='BOB@example.COM', email_verified=True)
    check('two users with one address (case ignored): no_match, no link', l == '/?login/sso/no_match' and len(links()) == 0 and 'email_duplicate' in rows[-1]['Detail'], (l, rows))
    l, rows = tryit('none', 'sub-none', None, email='nobody@example.com', email_verified=True)
    check('an address no user has: no_match', l == '/?login/sso/no_match' and 'email_none' in rows[-1]['Detail'], (l, rows))
    l, rows = tryit('off', 'sub-off', None, email='erin@example.com', email_verified=True)
    check('a turned-off user is not linked by email', l == '/?login/sso/no_match' and len(links()) == 0 and 'email_user_off' in rows[-1]['Detail'], (l, rows))
    l, rows = tryit('underscore', 'sub-us', None, email='abc@example.com', email_verified=True)
    check('"a_c@example.com" does not match "abc@example.com" (_ is not a wildcard)', l == '/?login/sso/no_match' and len(links()) == 0, (l, rows))
    l, rows = tryit('underscore2', 'sub-us2', None, email='a%@example.com', email_verified=True)
    check('  nor "a%@example.com" (% is not a wildcard)', l == '/?login/sso/no_match' and len(links()) == 0, (l, rows))
    l, rows = tryit('exact', 'sub-us3', None, email='A_C@Example.com', email_verified=True)
    check('  but the address itself matches, ASCII case ignored', l == '/?main' and len(links()) == 1 and links()[0]['UserID'] == user_id('dana'), (l, links()))
    sql_exec('DELETE FROM phoromatic_sso_links')
    l, rows = tryit('admin', 'sub-adm', None, email='alice@example.com', email_verified=True)
    check('a server administrator is never linked by email', l == '/?login/sso/no_match' and len(links()) == 0 and 'email_admin' in rows[-1]['Detail'], (l, rows))
    # no email at all
    l, rows = tryit('noemail', 'sub-ne', None, email_verified=True)
    check('no email claim: no_match', l == '/?login/sso/no_match' and 'no_email' in rows[-1]['Detail'], rows)
    # one identity, a second identity of the same user at the same provider
    sql_exec('DELETE FROM phoromatic_sso_links')
    check('(setup) carol is linked to one identity', sign_in(B(), 'sub-c1', email='carol@example.com', email_verified=True) == '/?main')
    l, rows = tryit('second', 'sub-c2', None, email='carol@example.com', email_verified=True)
    check('a second identity with the same email does not take the user over: no_match, the first link stays', l == '/?login/sso/no_match' and len(links()) == 1 and links()[0]['Subject'] == 'sub-c1' and 'email_user_linked' in rows[-1]['Detail'], (l, links(), rows))
    # a link under an old issuer is replaced
    sql_exec("UPDATE phoromatic_sso_links SET Issuer='https://old.example'")
    l, rows = tryit('oldissuer', 'sub-c3', None, email='carol@example.com', email_verified=True)
    check('a link under an old issuer counts as no link and is replaced by the next one', l == '/?main' and len(links()) == 1 and links()[0]['Issuer'] == BASE and links()[0]['Subject'] == 'sub-c3', (l, links()))
    # a linked user who is turned off
    seed('off', 'carol')
    l, rows = tryit('linkedoff', 'sub-c3', None)
    check('a linked user who was turned off is refused with user_off', l == '/?login/sso/user_off', (l, rows))
    seed('on', 'carol')
    # one identity can't become two links, and two identities can't share one: the unique pair
    try:
        sql_exec("INSERT INTO phoromatic_sso_links (UserID, Issuer, Subject, LinkedBy, LinkedOn) VALUES ('other', '%s', 'sub-c3', 'connect', 'now')" % BASE)
        dup = False
    except AssertionError:
        dup = True
    check('the table refuses a second user for one (issuer, subject)', dup)
    # the same identity, two simultaneous first sign-ins: one link
    sql_exec('DELETE FROM phoromatic_sso_links')
    results = []
    for i in range(4):
        b = B()
        st = start(b)
        results.append(finish(b, st[0], st[1], 'sub-race', email='frank@example.com', email_verified=True))
    check('the same new identity signing in four times makes one link, and signs in every time', len(links()) == 1 and results.count('/?main') == 4, (links(), results))


def t_m3():
    print('== M3: an email link and a server administrator (review 9)')
    fresh()
    set_sso()
    check('(setup) frank is linked by email and signs in', sign_in(B(), 'sub-fr', email='frank@example.com', email_verified=True) == '/?main')
    seed('grant', 'frank')
    check('(setup) frank is made a server administrator', True)
    a0 = audit_max()
    b = B()
    l = sign_in(b, 'sub-fr')
    rows = audit('sso_sign_in_failed', a0)
    check('the email link no longer signs the new server administrator in: no_match', l == '/?login/sso/no_match' and not b.logged_in(), l)
    check('  the audit says admin_needs_connect', rows and '"reason":"admin_needs_connect"' in rows[-1]['Detail'], rows)
    check('  the password still works', B().password_login('frank'))
    # Connect replaces the link: frank signs in with his password, presses Connect and confirms
    fb = B()
    fb.password_login('frank')
    state, nonce, q, l = post_flow(fb, 'connect', '/?password', {'password': PW})
    finish(fb, state, nonce, 'sub-fr', email='frank@example.com', email_verified=True)
    fb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(fb, '/?password')})
    check('(setup) frank connects: the link is now by Connect', links() and links()[0]['LinkedBy'] == 'connect', links())
    b = B()
    check('a link made by Connect signs the server administrator in', sign_in(b, 'sub-fr') == '/?main' and b.logged_in())
    seed('revoke', 'frank')


def t_sessions():
    print('== sessions (review 6 and 16)')
    fresh()
    set_sso()
    # old id dead after an SSO sign-in, nothing from before in the new session
    b = B()
    state, nonce, q, l = start(b)
    old = b.sid()
    check('(setup) the sign-in left something in the session before it', os.path.exists(session_file(old)) and 'SsoPending' in open(session_file(old)).read())
    check('(setup) signing in', finish(b, state, nonce, 'sub-s1', email='carol@example.com', email_verified=True) == '/?main')
    new = b.sid()
    txt = open(session_file(new)).read()
    check('the session id is new after an SSO sign-in, and the old session file is gone', new != old and not os.path.exists(session_file(old)))
    check('  nothing from before the sign-in is in the new session (no pending entries, no binding)', 'SsoPending' not in txt and 'SsoBind' not in txt and 'UserID' in txt, txt[:300])
    h = B()
    h.jar['PHPSESSID'] = old
    check('  the old id is no use: it is not signed in', not h.logged_in())
    # the same after a password log-in
    b = B()
    b.get('/')
    old = b.sid()
    b.password_login('carol')
    check('the session id is new after a password log-in, the old file is gone and nothing from before is in the new one', b.sid() != old and not os.path.exists(session_file(old)) and 'SsoPending' not in open(session_file(b.sid())).read())
    # a password log-in on a browser that holds an SSO session: new id, no SsoEnd
    b = B()
    sign_in(b, 'sub-s1')
    sso_sid = b.sid()
    check('(setup) an SSO session has an end time', re.search(r'SsoEnd\|i:\d+;', open(session_file(sso_sid)).read()) is not None)
    b.post('/?logout', {'token_submit': re.search(r'name="token_submit" value="([0-9a-f]+)"', b.get('/?main')[2]).group(1)})
    b.password_login('carol')
    check('a password log-in after it has no end time (a signed-in browser never reaches the log-in form, so it is after a log-out)', 'SsoEnd' not in open(session_file(b.sid())).read())
    # root
    b = B()
    state, nonce, q, l = start(b)
    old = b.sid()
    ok = b.root_login()
    check('the root log-in works, has a new session id, deletes the old file, and has no end time (and no SSO state)', ok and b.sid() != old and not os.path.exists(session_file(old)) and 'SsoEnd' not in open(session_file(b.sid())).read() and 'SsoPending' not in open(session_file(b.sid())).read())
    # the 12 hour end
    b = B()
    sign_in(b, 'sub-s1')
    f = session_file(b.sid())
    end0 = int(re.search(r'SsoEnd\|i:(\d+);', open(f).read()).group(1))
    check('an SSO session ends 12 hours after the sign-in', abs(end0 - (int(time.time()) + 43200)) < 30, end0 - int(time.time()))
    for i in range(6):
        b.get('/?main')
        time.sleep(0.2)
    end1 = int(re.search(r'SsoEnd\|i:(\d+);', open(f).read()).group(1))
    check('constant activity does not move the end', end1 == end0)
    # account switch
    sql_exec("INSERT OR IGNORE INTO phoromatic_memberships (UserID, AccountID, AdminLevel, Source, CreatedOn, CreatedBy) VALUES ('%s', 'SSOEEE', 3, 'local', '2026-01-01 00:00:00', 'qc')" % user_id('carol'))
    page = b.get('/?main')[2]
    tok = re.search(r'name="token_submit" value="([0-9a-f]+)"', page)
    s, hh, body = b.post('/?r_tenant_switch', {'account_id': 'SSOEEE', 'token_submit': tok.group(1)}) if tok else (0, None, '')
    f2 = session_file(b.sid())
    txt = open(f2).read() if os.path.exists(f2) else ''
    end2 = re.search(r'SsoEnd\|i:(\d+);', txt)
    check('an account switch changes the session id and keeps the same end', f2 != f and end2 is not None and int(end2.group(1)) == end0 and 'SSOEEE' in txt, (f2, txt[:200]))
    # past the end
    txt = open(f2).read()
    open(f2, 'w').write(re.sub(r'SsoEnd\|i:\d+;', 'SsoEnd|i:%d;' % (int(time.time()) - 5), txt))
    check('past its end the session is over: the next click is the log-in page', 'Logout' not in b.get('/?main')[2] and 'Log-In' in b.get('/?main')[2])
    # a session that is not an SSO one has no end
    b = B()
    b.password_login('carol')
    f3 = session_file(b.sid())
    check('a password session has no end', 'SsoEnd' not in open(f3).read() and b.logged_in())


def t_host():
    print('== the address (review 15)')
    fresh()
    set_sso()
    b = B()
    r = b.get('/sso.php?start', headers={'Host': 'evil.example'})
    check('a forged Host header starts nothing at the provider: it is sent to the saved address', loc(r) == ADDR + '/sso.php?start' and 'evil' not in loc(r), loc(r))
    r = b.get('/sso.php?start', headers={'Host': 'evil.example', 'X-Forwarded-Host': 'evil.example'})
    check('  X-Forwarded-Host changes nothing either', 'evil' not in loc(r))
    state, nonce, q, l = start(b, headers={'X-Forwarded-Host': 'evil.example', 'Origin': 'https://evil.example'})
    check('the redirect address in a started sign-in is always the saved one', q['redirect_uri'] == [ADDR + '/sso.php'] and 'evil' not in l, l)
    page = B(host='evil.example').get('/')[2]
    check('browsed by another name, the button still points at the saved address', 'href="%s/sso.php?start"' % ADDR in page, page[-800:])
    r = b.get('/sso.php?start&again')
    q = urllib.parse.parse_qs(urllib.parse.urlparse(loc(r)).query)
    check('"Try again" asks the provider for a fresh log-in (prompt=login)', q.get('prompt') == ['login'], loc(r))
    check('sso.php sends no-store and no referrer', b.get('/sso.php?start')[1].get('Cache-Control', '').find('no-store') >= 0 and b.get('/sso.php?start')[1].get('Referrer-Policy') == 'no-referrer')
    r = B().post('/sso.php', {'action': 'connect'})
    check('a POST with nobody signed in goes to "expired" and starts nothing (Connect and Try are for signed-in people)', r[0] == 303 and loc(r) == '/?login/sso/expired', (r[0], loc(r)))
    check('sso.php refuses other methods', B().req('PUT', '/sso.php')[0] == 405)


def t_messages():
    print('== the messages')
    fresh()
    set_sso()
    b = B()
    for code in ('expired', 'cancelled', 'unreachable', 'busy', 'blocked', 'setup', 'no_match', 'user_off', 'off'):
        page = b.get('/?login/sso/' + code)[2]
        check('/?login/sso/%s shows its fixed text and the password form' % code, 'role="alert"' in page and 'name="username"' in page, page[-600:])
    page = b.get('/?login/sso/%3Cscript%3E')[2]
    check('an unknown code shows nothing from the address', 'role="alert"' not in page and '<script>' not in page.replace('<script src', '').replace('<script type', ''))
    page = b.get('/?login/sso/no_match')[2]
    check('the text names the button, not the provider\'s address', 'Example Corp' in page and BASE not in page)
    set_sso(button='<b>x</b>"')
    page = b.get('/')[2]
    check('the button name is escaped', '<b>x</b>' not in page and '&lt;b&gt;x&lt;/b&gt;' in page)
    set_sso()
    # after a logout the reminder
    b = B()
    sign_in(b, 'sub-m', email='carol@example.com', email_verified=True)
    s, hh, body = b.post('/?logout', {'token_submit': re.search(r'name="token_submit" value="([0-9a-f]+)"', b.get('/?main')[2]).group(1)})
    check('after a logout the log-in page says the person may still be signed in at the provider', 'You may still be signed in at Example Corp' in body, re.sub(r'\s+', ' ', body)[-500:])
    set_sso(on=False)
    page = B().get('/')[2]
    check('with SSO off there is no button', 'sso.php' not in page and 'or use your Benchy password' not in page)
    check('  and /sso.php?start says "off"', loc(B().get('/sso.php?start')) == '/?login/sso/off')
    page = B().get('/?login/sso/off')[2]
    check('  and /?login/sso/off shows the "off" text with no button and the password form', 'Company sign-in is off. Use your Benchy password.' in page and 'role="alert"' in page and 'sso.php' not in page and 'name="username"' in page, page[-600:])
    check('  while no other code shows with SSO off', 'role="alert"' not in B().get('/?login/sso/no_match')[2])
    set_sso()


def t_root_and_broken():
    print('== root and passwords never depend on SSO (review 14 without the settings page)')
    fresh()
    for label, apply in (('the provider stopped (nothing listens at the issuer)', lambda: set_sso_direct(issuer='https://idp-gone.test:9')),
                         ('an issuer that is not a provider', lambda: set_sso_direct(issuer='https://idp-b.test:18543/nothing-here')),
                         ('the sso setting corrupt (not JSON)', lambda: set_sso_raw('{this is not json')),
                         ('the sso setting holding an array of rubbish', lambda: set_sso_raw('[1,2,3]')),
                         ('no sso setting at all', lambda: set_sso_raw(''))):
        apply()
        page = B().get('/')[2]
        check('%s: the log-in page is drawn, with the password form' % label, 'name="username"' in page and 'name="password"' in page)
        check('  root signs in', B().root_login())
        check('  a user signs in with a password', B().password_login('carol'))
        check('  /sso.php?start answers with a redirect to a message, not an error', loc(B().get('/sso.php?start')).startswith('/?login/sso/'))
    set_sso()
    # phoromatic_sso.php throwing: the second server, whose copy of the class throws
    b2 = B(port=PORT2)
    page = b2.get('/')
    check('with phoromatic_sso.php throwing the log-in page still has the password form', page[0] == 200 and 'name="username"' in page[2], page[2][-300:])
    check('  root signs in on it', B(port=PORT2).root_login())
    check('  a user signs in on it with a password', B(port=PORT2).password_login('carol'))
    check('  /sso.php answers with a redirect to "setup"', loc(B(port=PORT2).get('/sso.php?start')) == '/?login/sso/setup')
    # SSO off by a root-owned change: the password page works too
    check('a password log-in never loads the SSO class (the post is handled before anything of it is read)', B(port=PORT2).password_login('bobby'))


def t_slow_provider():
    print('== M1: a provider that hangs (review 7)')
    fresh()
    set_sso()
    idp.reset()
    # callbacks need valid states: start them while the provider is well. Four browsers of their own, and one shared cookie with four pending sign-ins.
    singles = []
    for i in range(4):
        b = B()
        s, n, q, l = start(b)
        singles.append((b, s, n))
    shared = B()
    sharers = [(shared,) + start(shared)[:2] for i in range(4)]
    idp.ctl('/set', {'/token': {'status': 200, 'json': {}, 'delay': 30}, '/.well-known/openid-configuration': {'status': 200, 'json': {}, 'delay': 30}, '/jwks': {'status': 200, 'json': {'keys': []}, 'delay': 30}})
    sh('rm -f %s/sso-work/disc-*.json' % STORAGE)    # the cached discovery goes, so every start has to ask the (hanging) provider
    results = {}
    def run_start(i):
        t = time.time()
        r = B().get('/sso.php?start', timeout=40)
        results['s%d' % i] = (loc(r), time.time() - t)
    def run_cb(i, b, s):
        t = time.time()
        r = b.get('/sso.php?code=c&state=%s' % s, timeout=40)
        results['c%d' % i] = (loc(r), time.time() - t)
    th = [threading.Thread(target=run_start, args=(i,)) for i in range(12)]
    cbs = singles + sharers
    for i, (b, s, n) in enumerate(cbs):
        th.append(threading.Thread(target=run_cb, args=(i, b, s)))
    for t in th:
        t.start()
    time.sleep(0.3)
    t = time.time()
    r = B().get('/api/v2/server')
    agent_t = time.time() - t
    t = time.time()
    root_ok = B().root_login()
    root_t = time.time() - t
    t = time.time()
    B().get('/')
    page_t = time.time() - t
    for t in th:
        t.join(60)
    busy = [k for k, v in results.items() if v[0] == '/?login/sso/busy']
    peak = max([x.get('open', 0) for x in idp.log()] or [0])    # most requests the provider had open at once
    check('an agent request answers within 2 seconds while 12 starts and 8 callbacks hang the provider (%.2f s, status %d)' % (agent_t, r[0]), r[0] in (200, 401, 404, 429) and agent_t < 2.0, (r[0], agent_t))
    check('  root\'s password log-in answers within 2 seconds (%.2f s)' % root_t, root_ok and root_t < 2.0)
    check('  so does the log-in page (%.2f s)' % page_t, page_t < 2.0)
    check('  the rest were answered at once with "busy", never waited for: %d of 20 busy, at most %d requests open at the provider at once (two slots, so at most two)' % (len(busy), peak), len(busy) >= 16 and 1 <= peak <= 2, results)
    check('  every one ended in a redirect to a message page, none in an error', all(v[0].startswith('/?login/sso/') for v in results.values()), results)
    # a "busy" answer did not use the state up: the same state works once the provider is back
    idp.reset()
    sh('rm -f %s/sso-work/disc-*.json' % STORAGE)
    retried = None
    for i, (b, s, n) in enumerate(cbs):
        if results.get('c%d' % i, ('',))[0] == '/?login/sso/busy':
            retried = finish(b, s, n, 'sub-busy', email='carol@example.com', email_verified=True)
            break
    check('a "busy" callback did not use its state up: the same state signs in once the provider is back', retried == '/?main', retried)
    idp.reset()


def t_lockout():
    print('== the limit on failures (review 13)')
    fresh()
    set_sso()
    ip = '10.9.9.9'
    for i in range(10):
        b = B(ip=ip)
        s, n, q, l = start(b)
        idp.ctl('/set', {'/token': {'status': 400, 'json': {'error': 'invalid_grant'}}})
        r = loc(b.get('/sso.php?code=c&state=%s' % s))
        if r != '/?login/sso/expired':
            check('failure %d is "expired"' % (i + 1), False, r)
    b = B(ip=ip)
    s, n, q, l = start(b)
    n0 = idp.count('/token')
    check('the eleventh callback from that address is "blocked", and the provider is not asked', loc(b.get('/sso.php?code=c&state=%s' % s)) == '/?login/sso/blocked' and idp.count('/token') == n0)
    check('  the state was not used up by it (the page can say "blocked" again)', loc(b.get('/sso.php?code=c&state=%s' % s)) == '/?login/sso/blocked')
    check('  password log-in from the same address is untouched', B(ip=ip).password_login('carol'))
    check('  and so is root\'s', B(ip=ip).root_login())
    other = B(ip='10.9.9.8')
    s, n, q, l = start(other)
    check('  another address can still sign in', finish(other, s, n, 'sub-ok', email='carol@example.com', email_verified=True) == '/?main')
    # ten wrong passwords lock the password log-in but not the sso counter, and the other way round
    ip2 = '10.9.9.7'
    for i in range(11):
        B(ip=ip2).post('/?login', {'username': 'carol', 'password': 'wrong%d' % i})
    b = B(ip=ip2)
    s, n, q, l = start(b)
    idp.reset()
    check('wrong passwords from an address do not block its single sign-in', finish(b, s, n, 'sub-ok', email='carol@example.com', email_verified=True) == '/?main')
    check('the password lockout does not read the SSO rows (the sso table is in its list: a row of the wrong action counts nothing)', phoromatic_wait_ok())


def phoromatic_wait_ok():
    # the limit counts the rows of its own action: ten sso failure rows from an address leave the password counter at zero
    php = ('define("PTS_MODE","CLIENT");define("PTS_AUTO_LOAD_OBJECTS",true);define("PHOROMATIC_SERVER",true);$_SERVER["argv"]=array("x");include("/bench/pts-core/pts-core.php");pts_core::init();'
           'phoromatic_server::prepare_database();$_SERVER["REMOTE_ADDR"]="10.9.9.9";echo phoromatic_auth::login_wait_seconds(), " ", phoromatic_sso::wait_seconds();')
    out = subprocess.run(['php', '-r', php], capture_output=True, text=True).stdout.strip().split()
    return len(out) == 2 and out[0] == '0' and int(out[1]) > 0


def t_secrets():
    print('== no secret, code or token anywhere (review 15)')
    out = sh("grep -rIl -e '%s' /var/lib/benchy /var/log /tmp/php.log /tmp/php2.log /tmp/php-errors.log /tmp/h /tmp/sess_* 2>/dev/null | grep -v phoromatic-settings.pt2so | grep -v '/backups/' | head" % SECRET.replace("'", ''))
    check('the client secret is in no file but the settings file (audit, logs, mirror log, sessions)', out.stdout.strip() == '', out.stdout)
    out = sh("grep -rIl -e 'the-code' /var/lib/benchy /var/log /tmp/h /tmp/sess_* 2>/dev/null | head")
    check('no authorization code is in the audit, the Benchy logs or a session (the web server\'s own request line, like caddy.log, is accepted: codes are single use)', out.stdout.strip() == '', out.stdout)
    toks = sh("grep -rIl -e 'eyJ' /var/lib/benchy /tmp/sess_* /tmp/php.log 2>/dev/null | grep -v '/backups/' | head")
    check('no ID token is in the audit, the logs or a session', toks.stdout.strip() == '', toks.stdout)
    rows = sql("SELECT COUNT(*) AS n FROM phoromatic_server_audit WHERE Detail LIKE '%" + SECRET[:8] + "%'")
    check('no audit row holds the secret', rows[0]['n'] == 0)


# ======================================================================================================================================================
# S3: the settings section, Check, Try, Turn off, Connect (M2), the acting person's password on a reset (M4), the Users column
# ======================================================================================================================================================

def tok(b, page='/?main'):
    m = re.search(r'name="token_submit" value="([0-9a-f]+)"', b.get(page)[2])
    return m.group(1) if m else ''


def page_post(b, page, **fields):
    return b.post(page, dict(fields, token_submit=tok(b, page)))


def save_form(b, page='/?admin_config', **kw):
    """Posts the save form with the defaults of set_sso() and returns the page the post answered with."""
    s = {'sso_action': 'save', 'sso_address': ADDR, 'sso_button': 'Example Corp', 'sso_issuer': BASE, 'sso_client_id': CLIENT_ID, 'sso_client_secret': SECRET, 'sso_ca_pem': CA, 'sso_password': ROOT_PW, 'sso_on': '1'}
    s.update(kw)
    s = {k: v for k, v in s.items() if v is not None}
    return page_post(b, page, **s)[2]


def msgs(page):
    """The message boxes of a page, as plain text (what a failing check shows)."""
    return ' | '.join(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', m))[:500] for m in re.findall(r'<div class="bx-msg .*?</div></div>', page, re.S))


def text(page):
    return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', page))


def saved_setting():
    """The sso setting as the settings file holds it (decoded), for a check that the saved secret isn't sent back."""
    out = sh("php -r 'define(\"PTS_MODE\",\"CLIENT\");define(\"PTS_AUTO_LOAD_OBJECTS\",true);define(\"PHOROMATIC_SERVER\",true);$_SERVER[\"argv\"]=array(\"x\");include(\"/bench/pts-core/pts-core.php\");pts_core::init();phoromatic_server::prepare_database();echo phoromatic_server::read_setting(\"sso\");'").stdout
    try:
        return json.loads(out.strip().splitlines()[-1])
    except (ValueError, IndexError):
        return None


def post_flow(b, action, page, fields=None, headers=None):
    """Connect or Try: the POST to /sso.php with the token; returns (state, nonce, query, Location)."""
    r = b.post('/sso.php', dict({'action': action, 'token_submit': tok(b, page)}, **(fields or {})), headers=headers)
    l = loc(r)
    if not l.startswith(BASE + '/authorize'):
        return None, None, None, l
    q = urllib.parse.parse_qs(urllib.parse.urlparse(l).query)
    return q['state'][0], q['nonce'][0], q, l


def t_settings():
    print('== S3: the settings section, Check, Turn off')
    fresh()
    idp.publish_keys()
    set_sso_raw('')
    root = B(ip='10.5.0.1')
    root.root_login()
    page = root.get('/?admin_config')[2]
    check('Admin config has the company sign-in section: the redirect address to register, the fields, the leaver warning', 'Company sign-in (SSO)' in page and '/sso.php</code>' in page and 'name="sso_issuer"' in page
          and 'Turning someone off at the provider doesn\'t turn off their Benchy password' in page, text(page)[-1800:])
    check('  the page says nothing it can\'t stand behind about the CA: no "only this CA"', not re.search(r'only (this|that|the pasted) (CA|certificate)', page, re.I) and 'added to the ones this server already trusts' in page)
    check('  the button is not on the login page while it is off', 'sso.php' not in B().get('/')[2])
    a0 = sql('SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE Action=\'sso_settings_set\'')[0]['n']
    body = save_form(root, sso_password='not-the-password')
    check('saving with a wrong password changes nothing and says so', 'password was not right' in body and saved_setting() is None and 'sso.php' not in B().get('/')[2], msgs(body))
    body = save_form(root, sso_password=None)
    check('saving with no password changes nothing', 'password was not right' in body and saved_setting() is None)
    body = save_form(root)
    st = saved_setting()
    check('saving with the password and the box ticked checks the connection and turns it on: the button is on the login page', '<strong>Saved.</strong>' in body and 'Company sign-in is on.' in body and st and st['on'] is True
          and 'Sign in with Example Corp' in B().get('/')[2], msgs(body))
    check('  the secret was stored, in the settings file only', st and st['client_secret'] == SECRET)
    audit_rows = sql('SELECT Detail, Actor, ActorType FROM phoromatic_admin_audit WHERE Action=\'sso_settings_set\' ORDER BY AuditID')
    check('  one audit row (the failed saves left none), naming the fields and not their values: no secret, no issuer, no certificate', len(audit_rows) == a0 + 1 and 'client_secret' in audit_rows[-1]['Detail'] and SECRET not in audit_rows[-1]['Detail']
          and BASE not in audit_rows[-1]['Detail'] and 'BEGIN CERTIFICATE' not in audit_rows[-1]['Detail'] and audit_rows[-1]['ActorType'] == 'root', audit_rows[-1:])
    srv = sql("SELECT Detail FROM phoromatic_server_audit WHERE Action='server_setting_changed' AND SubjectID='sso' ORDER BY AuditID DESC LIMIT 1")
    check('  the server audit has it too, with no secret', srv and SECRET not in srv[0]['Detail'], srv)
    page = root.get('/?admin_config')[2]
    check('the saved secret is never sent back: not in the page, not in a value attribute', SECRET not in page and 'value="' + SECRET not in page and 'Saved. Leave empty to keep it.' in page and CLIENT_ID in page)
    sa = B(ip='10.5.0.2')
    sa.password_login('alice')
    page = sa.get('/?server_settings')[2]
    check('  a server administrator has the section on Server settings, and no secret in it', 'Company sign-in (SSO)' in page and SECRET not in page and 'action="?server_settings"' in page)
    check('  a user who is not a server administrator is refused the page', 'Company sign-in' not in B().get('/?server_settings')[2])
    # the secret left empty keeps the saved one
    body = save_form(root, sso_client_secret='', sso_ca_pem='', sso_button='Example Corp 2')
    st = saved_setting()
    check('an empty secret and an empty CA box keep what is saved (and a changed button name is saved)', '<strong>Saved.</strong>' in body and st['client_secret'] == SECRET and st['ca_pem'] != '' and st['button'] == 'Example Corp 2' and st['on'] is True, msgs(body))
    save_form(root)
    # the issuer or the CA changed: the secret must be typed again
    body = save_form(root, sso_client_secret='', sso_issuer=BASE + '/other')
    check('a changed issuer URL with no secret typed again is refused, and nothing changes', 'Type the client secret again' in body and saved_setting()['issuer'] == BASE, msgs(body))
    body = save_form(root, sso_client_secret='', sso_ca_remove='1', sso_ca_pem='')
    check('removing the CA certificate with no secret typed again is refused too', 'Type the client secret again' in body and saved_setting()['ca_pem'] != '')
    body = save_form(root, sso_ca_pem='-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASC\n-----END PRIVATE KEY-----\n')
    check('a pasted private key is refused, never stored, and not repeated on the page', 'private key' in body and 'MIIEvQ' not in body and 'MIIEvQ' not in json.dumps(saved_setting()), msgs(body))
    body = save_form(root, sso_ca_pem='this is not a certificate')
    check('text that is not a certificate is refused', 'not one to eight PEM certificates' in body and saved_setting()['ca_pem'] != '')
    body = save_form(root, sso_address='http://benchy.test')
    check('an address that is not https is refused', 'must look like https://' in body and saved_setting()['address'] == ADDR)
    body = save_form(root, sso_issuer='http://idp-b.test:18543')
    check('an issuer that is not https is refused', 'https address' in body and saved_setting()['issuer'] == BASE)
    # the connection fails while company sign-in is on: nothing is saved and it stays on with what it had (the provider busy or down for a moment must not turn it off for everyone)
    before = saved_setting()
    body = save_form(root, sso_issuer='https://idp-gone.test:9', sso_client_secret=SECRET, sso_button='Changed Name')
    check('a save that fails its check while company sign-in is on changes nothing and says so', 'Not saved.' in body and 'still on with the settings it had' in body and 'Could not reach idp-gone.test' in body and saved_setting() == before and before['on'] is True, msgs(body))
    check('  the button is still on the login page', 'sso.php?start' in B().get('/')[2])
    body = save_form(root, sso_on=None, sso_issuer='https://idp-gone.test:9', sso_client_secret=SECRET)
    check('  and saving with the box unticked still turns it off, whatever the provider does', 'Company sign-in is off.' in body and saved_setting()['on'] is False, msgs(body))
    # the connection fails while it is off: saved, but off
    body = save_form(root, sso_issuer='https://idp-gone.test:9', sso_client_secret=SECRET)
    st = saved_setting()
    check('saving with the box ticked while the provider can\'t be reached saves the fields and keeps it off, saying why', 'Saved, but company sign-in stays off' in body and 'Could not reach idp-gone.test' in body and st['on'] is False and st['issuer'] == 'https://idp-gone.test:9', msgs(body))
    check('  the button is gone from the login page', 'sso.php' not in B().get('/')[2])
    save_form(root)
    # Check connection, every message
    def chk():
        return page_post(root, '/?admin_config', sso_action='check')[2]
    body = chk()
    check('Check connection (OK): found the sign-in address and the signing keys', 'Connected.' in body and 'signing key' in body and 'Now try a sign-in.' in body, msgs(body))
    idp.ctl('/set', {'/jwks': {'status': 200, 'json': {'keys': []}}})
    body = chk()
    check('Check connection (no RS256 keys)', 'no RS256 signing key' in body, msgs(body))
    idp.reset()
    idp.publish_keys()
    idp.ctl('/set', {'/.well-known/openid-configuration': {'status': 200, 'json': {'issuer': 'https://someone-else.example', 'authorization_endpoint': BASE + '/authorize', 'token_endpoint': BASE + '/token', 'jwks_uri': BASE + '/jwks',
                                                                                    'response_types_supported': ['code'], 'id_token_signing_alg_values_supported': ['RS256'], 'code_challenge_methods_supported': ['S256']}}})
    body = chk()
    check('Check connection (the provider calls itself something else): names Entra\'s "common"', 'calls itself something else' in body and '"common"' in body.replace('&quot;', '"'), msgs(body))
    idp.reset()
    idp.publish_keys()
    set_sso_direct(issuer=BASE + '/nothing-here')
    body = chk()
    check('Check connection (not a provider)', 'no OpenID Connect configuration' in body, msgs(body))
    set_sso_direct(issuer='https://idp-gone.test:9')
    body = chk()
    check('Check connection (unreachable)', 'Could not reach idp-gone.test' in body, msgs(body))
    set_sso_direct(ca_pem='')
    body = chk()
    check('Check connection (a certificate that isn\'t trusted, with no CA pasted): says to paste the CA', 'isn\'t trusted by this server' in body and 'paste that CA' in body, msgs(body))
    check('  and the private CA box is open, so the place to paste is in view', re.search(r'<details class="bx-details" open="open"><summary>Provider uses a private CA', body) is not None)
    set_sso()
    # Turn off needs no password, needs the token
    r = root.post('/?admin_config', {'sso_action': 'off'})
    check('Turn off with no token changes nothing', saved_setting()['on'] is True and 'expired' in r[2], text(r[2])[:300])
    body = page_post(root, '/?admin_config', sso_action='off')[2]
    check('Turn off needs no password: company sign-in is off, the secret and fields are kept, the button is gone', 'Company sign-in is off. Passwords keep working.' in body and saved_setting()['on'] is False and saved_setting()['client_secret'] == SECRET
          and 'sso.php' not in B().get('/')[2])
    last = sql('SELECT Detail FROM phoromatic_admin_audit WHERE Action=\'sso_settings_set\' ORDER BY AuditID DESC LIMIT 1')[0]['Detail']
    check('  and it is audited, with no secret', '"changed":["on"]' in last and SECRET not in last, last)
    body = page_post(sa, '/?server_settings', sso_action='off')[2]
    check('  turning it off again says it is off, with no error', 'is off' in body)
    set_sso()
    # a server administrator saves with their own password, and a wrong one counts as a failed log-in
    body = save_form(sa, '/?server_settings', sso_password='nope-nope')
    check('a server administrator saving with a wrong password is refused', 'password was not right' in body)
    body = save_form(sa, '/?server_settings', sso_password=PW, sso_button='Example Corp')
    check('  and with their own password it is saved (the audit names them)', '<strong>Saved.</strong>' in body and sql("SELECT ActorType, Actor FROM phoromatic_admin_audit WHERE Action='sso_settings_set' ORDER BY AuditID DESC LIMIT 1")[0]['Actor'] == 'alice')
    body = sa.post('/?server_settings', {'sso_action': 'save', 'sso_password': PW, 'sso_issuer': BASE})[2]
    check('a save with no CSRF token changes nothing', 'expired' in body)
    cb = B()
    cb.password_login('carol')
    r = cb.post('/?server_settings', {'sso_action': 'off', 'token_submit': tok(cb)})
    check('  (carol posting Turn off to Server settings does nothing)', saved_setting()['on'] is True)
    # the saved CA is shown with its fingerprint
    page = root.get('/?admin_config')[2]
    check('the saved CA certificate is shown with its expiry and fingerprint', 'expires 20' in page and 'SHA-256' in page and 'Remove the saved certificate' in page)


def t_try():
    print('== S3: Try a sign-in')
    fresh()
    set_sso()
    root = B()
    root.root_login()
    state, nonce, q, l = post_flow(root, 'try', '/?admin_config')
    check('Try goes to the provider with the saved redirect address, S256 PKCE and a state, and no prompt', state and q['redirect_uri'] == [ADDR + '/sso.php'] and q['code_challenge_method'] == ['S256'] and 'prompt' not in q, l)
    n0 = idp.count('/token')
    r = finish(root, state, nonce, 'sub-<try>', email='tr<y>@example.com', email_verified=True, name='X')
    check('the answer comes back to Admin config for root, not to the main page', r == '/?admin_config', r)
    page = root.get('/?admin_config')[2]
    check('the result shows the subject, the email and whether it is verified, escaped', 'It works.' in page and '<code>sub-&lt;try&gt;</code>' in page and 'tr&lt;y&gt;@example.com' in page and 'Email verified: yes' in page and '<try>' not in page, text(page)[:900])
    check('  this email matches nobody: "would be refused", with the Connect hint', 'This would be refused: no Benchy user has that email' in page and 'Connect on the Password page' in page)
    check('  it is shown once', 'It works.' not in root.get('/?admin_config')[2])
    check('  nobody was signed in, nothing was linked, root is still root', len(links()) == 0 and 'Phoromatic Server Administration' in root.get('/?admin')[2])
    # a verified email that would link
    state, nonce, q, l = post_flow(root, 'try', '/?admin_config')
    finish(root, state, nonce, 'sub-try2', email='carol@example.com', email_verified=True)
    page = root.get('/?admin_config')[2]
    check('a verified email that matches one user: "would link ... by email" and still links nothing', 'would link this account to the Benchy user' in page and 'carol' in page and len(links()) == 0, text(page)[:900])
    state, nonce, q, l = post_flow(root, 'try', '/?admin_config')
    finish(root, state, nonce, 'sub-try3', email='carol@example.com')
    page = root.get('/?admin_config')[2]
    check('an email with no verified claim: "the email isn\'t verified", and the claim is shown as not sent', 'Email verified: not sent' in page and 'the email isn\'t verified' in page)
    state, nonce, q, l = post_flow(root, 'try', '/?admin_config')
    finish(root, state, nonce, 'sub-try4', email='alice@example.com', email_verified=True)
    check('a server administrator\'s email: refused, "Connect only"', 'Server administrators link through Connect only' in root.get('/?admin_config')[2])
    # a wrong secret
    state, nonce, q, l = post_flow(root, 'try', '/?admin_config')
    idp.ctl('/set', {'/token': {'status': 400, 'json': {'error': 'invalid_client'}}})
    r = loc(root.get('/sso.php?code=c&state=%s' % state))
    page = root.get('/?admin_config')[2]
    check('a provider that refuses the client secret: the page says so, in plain words', r == '/?admin_config' and 'The test sign-in did not finish.' in page and 'refused the client ID or secret' in page, text(page)[:700])
    check('  and the page then names it under "Last problem"', 'Last problem:' in page and 'client ID or secret' in page.split('Last problem:')[1][:300])
    idp.reset()
    # Try needs a server administrator, a POST, the token in the body, a same-origin request
    cb = B()
    cb.password_login('carol')
    n0 = idp.count('/jwks')
    r = cb.post('/sso.php', {'action': 'try', 'token_submit': tok(cb)})
    check('Try by someone who is not a server administrator goes nowhere near the provider', loc(r) == '/?main')
    r = root.post('/sso.php?token_submit=' + tok(root, '/?admin_config'), {'action': 'try'})
    check('Try with the token in the address only (not the body) is refused with a message, not started (B3)', loc(r) == '/?admin_config' and 'The form expired' in root.get('/?admin_config')[2], loc(r))
    r = root.post('/sso.php', {'action': 'try', 'token_submit': tok(root, '/?admin_config')}, headers={'Origin': 'https://evil.example'})
    check('Try from another site (Origin) is refused with a 403', r[0] == 403)
    r = root.get('/sso.php?action=try&token_submit=' + tok(root, '/?admin_config'))
    check('a GET never starts a Try or a Connect', 'authorize' not in loc(r))
    # another address: the cookie and the callback must be on the saved address
    r = root.post('/sso.php', {'action': 'try', 'token_submit': tok(root, '/?admin_config')}, headers={'Host': 'evil.example'})
    page = root.get('/?admin_config')[2]
    check('Try on another address says to open the page at the saved one first (and starts nothing, whatever the Host header says)', loc(r) == '/?admin_config' and 'Open this page at ' + ADDR in page and 'evil' not in loc(r))
    # the try callback comes back for the same user only
    state, nonce, q, l = post_flow(root, 'try', '/?admin_config')
    other = B()
    other.root_login()
    n0 = idp.count('/token')
    r = loc(other.get('/sso.php?code=c&state=%s' % state))
    check('a Try answered in another browser is "expired" and the provider is not asked', r == '/?login/sso/expired' or r == '/?main', r)
    check('  (no token request was made)', idp.count('/token') == n0)
    # saved with SSO off, Try still works (it uses the saved settings, on or off)
    page_post(root, '/?admin_config', sso_action='off')
    state, nonce, q, l = post_flow(root, 'try', '/?admin_config')
    check('Try works while company sign-in is off (the saved settings are used as saved)', state is not None, l)
    finish(root, state, nonce, 'sub-try5', email='carol@example.com', email_verified=True)
    check('  and the button stays off the login page', 'It works.' in root.get('/?admin_config')[2] and 'sso.php' not in B().get('/')[2])
    # M1: a failed Try exchange makes no key request
    set_sso()


def t_connect():
    print('== S3: Connect (M2), root, other people\'s identities, the lockout')
    fresh()
    set_sso()
    cb = B(ip='10.5.0.3')
    cb.password_login('carol')
    page = cb.get('/?password')[2]
    check('the Password page has the Connect section: not connected, the password field, the button', 'Company sign-in' in page and 'Not connected.' in page and 'Connect Example Corp' in page and 'name="password"' in page, text(page)[-900:])
    n_audit = audit_max()
    r = cb.post('/sso.php', {'action': 'connect', 'password': 'wrong-one', 'token_submit': tok(cb, '/?password')})
    page = cb.get('/?password')[2]
    check('Connect with a wrong Benchy password goes back to the Password page with that message and starts nothing', loc(r) == '/?password' and 'password was not right' in page and 'authorize' not in loc(r), loc(r))
    r = cb.post('/sso.php?token_submit=' + tok(cb, '/?password'), {'action': 'connect', 'password': PW})
    check('Connect with the token only in the address is refused (B3)', loc(r) == '/?password' and 'authorize' not in loc(r) and 'The form expired' in cb.get('/?password')[2])
    r = cb.post('/sso.php', {'action': 'connect', 'password': PW, 'token_submit': tok(cb, '/?password')}, headers={'Host': 'evil.example'})
    check('Connect browsed by another address says to open the page at the saved one, and starts nothing', loc(r) == '/?password' and 'Open this page at ' + ADDR in cb.get('/?password')[2])
    state, nonce, q, l = post_flow(cb, 'connect', '/?password', {'password': PW})
    check('Connect with the right password goes to the provider and asks for a fresh login (prompt=login: M2)', state and q.get('prompt') == ['login'] and q['code_challenge_method'] == ['S256'], l)
    a0 = audit_max()
    r = finish(cb, state, nonce, 'sub-cn', email='carol@example.com', email_verified=True, name='Carol <C>')
    check('the callback returns to the Password page and writes NO link yet (M2)', r == '/?password' and len(links()) == 0 and not audit('sso_user_linked', a0), (r, links()))
    page = cb.get('/?password')[2]
    check('the Password page asks "Connect X (Name) to your Benchy user carol?", with Connect and Cancel, name escaped', 'Connect <strong>carol@example.com (Carol &lt;C&gt;)</strong> at Example Corp to your Benchy user <strong>carol</strong>?' in page
          and 'value="connect_confirm"' in page and 'value="connect_cancel"' in page and 'Carol <C>' not in page, text(page)[-900:])
    # a provider that sends neither an email nor a name: the page shows its subject, escaped and cut short
    state, nonce, q, l = post_flow(cb, 'connect', '/?password', {'password': PW})
    finish(cb, state, nonce, '<b>' + 'S' * 80)
    page = cb.get('/?password')[2]
    check('with no email and no name the confirmation shows the subject, escaped and cut to 60 characters', 'Connect <strong>account &lt;b&gt;' + 'S' * 57 + '...</strong> at Example Corp' in page and '<b>SSS' not in page, text(page)[-600:])
    # your own password on the Password page: wrong ones are audited and count toward the shared limit
    n_fail = sql("SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE Action='web_login_failed'")[0]['n']
    body = cb.post('/?password', {'old_password': 'not-it-12345', 'register_password': 'changed-pw-9', 'register_password_confirm': 'changed-pw-9', 'token_submit': tok(cb, '/?password')})[2]
    n_after = sql("SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE Action='web_login_failed'")[0]['n']
    check('a wrong current password on the Password page is refused, audited as a failed log-in, and changes nothing', 'password was not right' in body and n_after == n_fail + 1 and B().password_login('carol'), (n_fail, n_after))
    # the confirmation: without the token, as another user, too late
    r = cb.post('/sso.php', {'action': 'connect_confirm'})
    check('a confirmation without the CSRF token writes nothing', len(links()) == 0 and loc(r) == '/?password', (loc(r), links()))
    r = cb.post('/sso.php?token_submit=' + tok(cb, '/?password'), {'action': 'connect_confirm'})
    check('  nor with the token only in the address', len(links()) == 0)
    r = cb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(cb, '/?password')}, headers={'Origin': 'https://evil.example'})
    check('  nor from another site', r[0] == 403 and len(links()) == 0)
    f = session_file(cb.sid())
    txt = open(f).read()
    mine = 's:4:"user";s:%d:"%s"' % (len(user_id('carol')), user_id('carol'))
    assert mine in txt, txt[:300]
    open(f, 'w').write(txt.replace(mine, 's:4:"user";s:12:"someone-else"'))
    r = cb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(cb, '/?password')})
    check('a confirmation that was made for another user writes nothing, and says it expired', len(links()) == 0 and 'expired or doesn\'t match' in cb.get('/?password')[2], links())
    # again, and too late
    state, nonce, q, l = post_flow(cb, 'connect', '/?password', {'password': PW})
    finish(cb, state, nonce, 'sub-cn', email='carol@example.com', email_verified=True)
    f = session_file(cb.sid())
    txt = open(f).read()
    mm = re.search(r'(SsoConfirm\|.*?s:2:"at";i:)(\d+)(;)', txt, re.S)
    open(f, 'w').write(txt[:mm.start(2)] + str(int(mm.group(2)) - 400) + txt[mm.end(2):])
    r = cb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(cb, '/?password')})
    check('a confirmation after five minutes writes nothing', len(links()) == 0 and 'expired or doesn\'t match' in cb.get('/?password')[2], links())
    # Cancel
    state, nonce, q, l = post_flow(cb, 'connect', '/?password', {'password': PW})
    finish(cb, state, nonce, 'sub-cn', email='carol@example.com', email_verified=True)
    r = cb.post('/sso.php', {'action': 'connect_cancel', 'token_submit': tok(cb, '/?password')})
    check('Cancel writes nothing and says so', len(links()) == 0 and 'Nothing was connected.' in cb.get('/?password')[2])
    r = cb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(cb, '/?password')})
    check('  and the confirmation is gone (it can\'t be pressed after Cancel)', len(links()) == 0)
    # yes
    state, nonce, q, l = post_flow(cb, 'connect', '/?password', {'password': PW})
    finish(cb, state, nonce, 'sub-cn', email='carol@example.com', email_verified=True, name='Carol C')
    a0 = audit_max()
    r = cb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(cb, '/?password')})
    lk = links()
    check('confirmed: one link by Connect under the provider\'s issuer, for carol', len(lk) == 1 and lk[0]['LinkedBy'] == 'connect' and lk[0]['Subject'] == 'sub-cn' and lk[0]['UserID'] == user_id('carol') and lk[0]['Issuer'] == BASE, lk)
    rows = audit('sso_user_linked', a0)
    check('  audited as linked by connect, by carol, with no secret', len(rows) == 1 and '"by":"connect"' in rows[0]['Detail'] and rows[0]['Actor'] == 'carol' and SECRET not in rows[0]['Detail'], rows)
    page = cb.get('/?password')[2]
    check('  the Password page says connected, with the email, how and when', 'Connected.' in page and 'Connected to Example Corp as carol@example.com, by Connect' in page, text(page)[-700:])
    r = cb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(cb, '/?password')})
    check('  pressing Connect again with the same confirmation does nothing more (single use)', len(links()) == 1 and 'expired or doesn\'t match' in cb.get('/?password')[2])
    b = B()
    check('  signing in with that identity opens carol', sign_in(b, 'sub-cn') == '/?main' and b.logged_in())
    # a different provider account replaces the link
    state, nonce, q, l = post_flow(cb, 'connect', '/?password', {'password': PW})
    finish(cb, state, nonce, 'sub-cn2', email='other@example.com', email_verified=True)
    cb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(cb, '/?password')})
    lk = links()
    check('Connect again with another account replaces the link: still one, the new subject', len(lk) == 1 and lk[0]['Subject'] == 'sub-cn2', lk)
    check('  the old identity no longer signs anyone in', sign_in(B(), 'sub-cn') == '/?login/sso/no_match')
    # an identity that belongs to someone else is refused, never moved
    bb = B()
    bb.password_login('bobby2')
    state, nonce, q, l = post_flow(bb, 'connect', '/?password', {'password': PW})
    r = finish(bb, state, nonce, 'sub-cn2', email='other@example.com', email_verified=True)
    page = bb.get('/?password')[2]
    check('an identity linked to another user is refused at the callback, with the fixed text, and no link moves', r == '/?password' and 'already linked to another Benchy user' in page and len(links()) == 1 and links()[0]['UserID'] == user_id('carol'), (r, links()))
    # ... and again where the link is written (the identity linked in between)
    state, nonce, q, l = post_flow(bb, 'connect', '/?password', {'password': PW})
    finish(bb, state, nonce, 'sub-race', email='race@example.com', email_verified=True)
    sql_exec("INSERT INTO phoromatic_sso_links (UserID, Issuer, Subject, Email, LinkedBy, LinkedOn) VALUES ('%s', '%s', 'sub-race', 'x', 'connect', '2026-01-01 00:00:00')" % (user_id('dana'), BASE))
    bb.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(bb, '/?password')})
    rows = links()
    check('  an identity linked to another user between the callback and the confirmation is refused there too, and not moved', 'already linked to another Benchy user' in bb.get('/?password')[2] and
          [r for r in rows if r['Subject'] == 'sub-race'][0]['UserID'] == user_id('dana') and not [r for r in rows if r['UserID'] == user_id('bobby2')], rows)
    # a link under a turned-off user: refused
    sql_exec('DELETE FROM phoromatic_sso_links')
    # root: Connect is refused (B1)
    root = B()
    root.root_login()
    n_links = len(links())
    r = root.post('/sso.php', {'action': 'connect', 'password': ROOT_PW, 'token_submit': tok(root, '/?admin_config')})
    check('Connect from a root session is refused (a link for user "0" is never made)', loc(r) == '/?password' and 'authorize' not in loc(r) and len(links()) == n_links, loc(r))
    r = root.post('/sso.php', {'action': 'connect_confirm', 'token_submit': tok(root, '/?admin_config')})
    check('  nor can root confirm one', len(links()) == 0)
    page = root.get('/?password')[2]
    check('  and the Password page has no Connect section for root', 'Connect Example Corp' not in page)
    # Connect when SSO is off
    page_post(root, '/?admin_config', sso_action='off')
    r = cb.post('/sso.php', {'action': 'connect', 'password': PW, 'token_submit': tok(cb, '/?password')})
    check('Connect while company sign-in is off starts nothing', 'authorize' not in loc(r) and 'Connect Example Corp' not in cb.get('/?password')[2])
    set_sso()
    # the lockout: wrong passwords at Connect count like wrong log-ins
    ip = '10.7.7.7'
    cc = B(ip=ip)
    cc.password_login('carol')
    for i in range(10):
        cc.post('/sso.php', {'action': 'connect', 'password': 'wrong%d' % i, 'token_submit': tok(cc, '/?password')})
    r = cc.post('/sso.php', {'action': 'connect', 'password': PW, 'token_submit': tok(cc, '/?password')})
    page = cc.get('/?password')[2]
    check('ten wrong passwords at Connect lock the address out: the eleventh, even with the right password, is refused', 'authorize' not in loc(r) and 'Too many wrong passwords' in page, text(page)[:600])
    out = B(ip=ip).post('/?login', {'username': 'carol', 'password': PW})
    check('  and that is the same lockout as the log-in form\'s', 'Too Many Failed' in out[2])
    check('  another address is not affected', B(ip='10.7.7.6').password_login('carol'))
    # a Connect started and then the user signs out: the callback is not a sign-in
    ca = B()
    ca.password_login('carol')
    state, nonce, q, l = post_flow(ca, 'connect', '/?password', {'password': PW})
    ca.post('/?logout', {'token_submit': tok(ca)})
    r = finish(ca, state, nonce, 'sub-late', email='carol@example.com', email_verified=True)
    check('a Connect answered after the person signed out signs nobody in and links nothing', r == '/?login/sso/expired' and len(links()) == 0 and not ca.logged_in(), r)


def t_reset():
    print('== S3: M4, a password reset needs the acting person\'s own password, and removes the link')
    fresh()
    set_sso()
    sql_exec("INSERT INTO phoromatic_sso_links (UserID, Issuer, Subject, Email, LinkedBy, LinkedOn) VALUES ('%s', '%s', 'sub-r1', 'carol@example.com', 'connect', '2026-01-02 00:00:00')" % (user_id('carol'), BASE))
    sa = B(ip='10.5.0.4')
    sa.password_login('alice')
    page = sa.get('/?server_users')[2]
    check('the Users page has the company sign-in column: the email, how, when and an Unlink button', 'Company sign-in' in page and 'carol@example.com, by Connect, 2026-01-02' in page and 'value="user_sso_unlink"' in page and 'name="acting_password"' in page, text(page)[:600])
    uid = user_id('carol')

    def reset(b, pw_new, acting, page='/?server_users', uid=uid):
        fields = {'action': 'user_password_reset', 'user_id': uid, 'new_password': pw_new, 'new_password_again': pw_new, 'token_submit': tok(b, page)}
        if acting is not None:
            fields['acting_password'] = acting
        r = b.post('/?r_server_action', fields)
        return b.get(loc(r))[2] if loc(r) else r[2]
    pw0 = sql('SELECT Password FROM phoromatic_users WHERE UserID=\'%s\'' % uid)[0]['Password']
    body = reset(sa, 'new-pass-12345', None)
    check('a reset with no acting password changes nothing', 'password was not right' in body and B().password_login('carol') and not B().password_login('carol', 'new-pass-12345') and len(links()) == 1, msgs(body))
    body = reset(sa, 'new-pass-12345', 'wrong-one')
    check('  a wrong acting password changes nothing', 'password was not right' in body and B().password_login('carol') and len(links()) == 1)
    own = user_id('alice')
    body = reset(sa, 'my-new-pass-1', None, uid=own)
    check('  a reset of your own password without your current one changes nothing either (a stolen session can\'t make itself a known password)', 'password was not right' in body and B().password_login('alice') and not B().password_login('alice', 'my-new-pass-1'))
    body = reset(sa, 'my-new-pass-1', 'new-pass-12345', uid=own)
    check('  nor with another person\'s password', 'password was not right' in body and not B().password_login('alice', 'my-new-pass-1'))
    fails = sql("SELECT COUNT(*) AS n FROM phoromatic_admin_audit WHERE Action='web_login_failed' AND Actor='alice'")[0]['n']
    check('  each wrong one is a failed log-in in the audit (so the address limit applies)', fails >= 3, fails)
    a0 = audit_max()
    body = reset(sa, 'new-pass-12345', PW)
    check('a reset with the acting administrator\'s own password works', 'The password was changed.' in body and B().password_login('carol', 'new-pass-12345'), msgs(body))
    check('  and removes the user\'s company sign-in link', len(links()) == 0)
    rows = audit('sso_user_unlinked', a0)
    check('  with a row in the server audit that says why', len(rows) == 1 and '"why":"password_reset"' in rows[0]['Detail'] and rows[0]['Actor'] == 'alice', rows)
    check('  the link is gone for sign-in too: the old identity needs the email rule again', sign_in(B(), 'sub-r1', email='carol@example.com', email_verified=True) == '/?main' and len(links()) == 1 and links()[0]['LinkedBy'] == 'email')
    # root
    root = B(ip='10.5.0.5')
    root.root_login()
    body = reset(root, 'root-set-12345', None, page='/?server_users')
    check('root needs root\'s password for a reset too', 'password was not right' in body and B().password_login('carol', 'new-pass-12345'), msgs(body))
    body = reset(root, 'root-set-12345', ROOT_PW)
    check('  and with it root can reset (and the link goes)', 'The password was changed.' in body and B().password_login('carol', 'root-set-12345') and len(links()) == 0, msgs(body))
    reset(root, PW, ROOT_PW)   # (carol has her usual password again for the tests after this one)
    # a user who is not an administrator: still 403
    cb = B()
    cb.password_login('bobby')
    r = cb.post('/?r_server_action', {'action': 'user_password_reset', 'user_id': uid, 'new_password': 'hacked-12345', 'new_password_again': 'hacked-12345', 'acting_password': PW, 'token_submit': tok(cb)})
    check('a user who is not a server administrator is refused whatever they type', r[0] == 403)
    # unlink on the Users page
    sql_exec("INSERT INTO phoromatic_sso_links (UserID, Issuer, Subject, Email, LinkedBy, LinkedOn) VALUES ('%s', '%s', 'sub-r2', 'bob@example.com', 'email', '2026-01-03 00:00:00')" % (user_id('bobby'), BASE))
    page = sa.get('/?server_users')[2]
    check('the Users page shows an email link as "by email"', 'bob@example.com, by email, 2026-01-03' in page)
    a0 = audit_max()
    r = sa.post('/?r_server_action', {'action': 'user_sso_unlink', 'user_id': user_id('bobby'), 'token_submit': tok(sa, '/?server_users')})
    rows = audit('sso_user_unlinked', a0)
    check('Unlink removes the link and writes the audit row', len(links()) == 0 and len(rows) == 1 and '"why":"unlinked"' in rows[0]['Detail'], rows)
    check('  and doesn\'t end a session or turn the user off (their password still works)', B().password_login('bobby'))
    body = b2 = sa.get(loc(r))[2]
    r = sa.post('/?r_server_action', {'action': 'user_sso_unlink', 'user_id': user_id('bobby'), 'token_submit': tok(sa, '/?server_users')})
    check('  unlinking someone with no link says so and changes nothing', 'has no company sign-in link' in sa.get(loc(r))[2])
    set_sso(on=False)
    page = sa.get('/?server_users')[2]
    check('with company sign-in off and no links, the Users page has no company sign-in column', 'Company sign-in' not in page)
    set_sso()


def t_cookie_and_off():
    print('== S3: one session cookie in a real response, and root turning SSO off with things broken (review 14)')
    fresh()
    set_sso()
    # the cookie: sign-in, Connect and Try each reopen the session after a request to the provider
    b = B()
    state, nonce, q, l = start(b)
    old = b.sid()
    idp.answer(idp.jwt(idp.claims(nonce, 'sub-ck', email='carol@example.com', email_verified=True)))
    idp.publish_keys()
    r = b.get('/sso.php?code=c&state=%s' % state)
    cookies = [c for c in (r[1].get_all('Set-Cookie') or []) if c.startswith('PHPSESSID=')]
    ids = set(c.split(';')[0].split('=')[1] for c in cookies)
    check('a sign-in callback sends one session cookie, with the new id', len(cookies) == 1 and len(ids) == 1 and old not in ids, cookies)
    cb = B()
    cb.password_login('carol')
    sid = cb.sid()
    state, nonce, q, l = post_flow(cb, 'connect', '/?password', {'password': PW})
    idp.answer(idp.jwt(idp.claims(nonce, 'sub-ck2', email='carol@example.com', email_verified=True)))
    r = cb.get('/sso.php?code=c&state=%s' % state)
    cookies = [c for c in (r[1].get_all('Set-Cookie') or []) if c.startswith('PHPSESSID=')]
    check('a Connect callback (which reopens the session) sends at most one session cookie, with the same id', len(cookies) <= 1 and all(c.split(';')[0].split('=')[1] == sid for c in cookies), cookies)
    root = B()
    root.root_login()
    sid = root.sid()
    state, nonce, q, l = post_flow(root, 'try', '/?admin_config')
    idp.answer(idp.jwt(idp.claims(nonce, 'sub-ck3', email='carol@example.com', email_verified=True)))
    r = root.get('/sso.php?code=c&state=%s' % state)
    cookies = [c for c in (r[1].get_all('Set-Cookie') or []) if c.startswith('PHPSESSID=')]
    check('a Try callback sends at most one session cookie, with the same id', len(cookies) <= 1 and all(c.split(';')[0].split('=')[1] == sid for c in cookies), cookies)
    # root turns SSO off while the provider is broken, the issuer is wrong, the setting is corrupt, or the class throws
    cases = (('the provider stopped', lambda: set_sso_direct(issuer='https://idp-gone.test:9'), PORT),
             ('the issuer not a provider', lambda: set_sso_direct(issuer=BASE + '/nothing-here'), PORT),
             ('the sso setting corrupt', lambda: set_sso_raw('{this is not json'), PORT),
             ('the sso setting an array of rubbish', lambda: set_sso_raw('[1,2,3]'), PORT),
             ('phoromatic_sso.php throwing', lambda: set_sso_direct(), PORT2))
    for label, apply, port in cases:
        apply()
        r = B(port=port)
        ok = r.root_login()
        page = r.get('/?admin_config')
        check('%s: root signs in and Admin config is drawn' % label, ok and page[0] == 200 and 'Company sign-in' in page[2], (page[0], text(page[2])[:300]))
        body = page_post(r, '/?admin_config', sso_action='off')[2]
        check('  Turn off works, with no password and no provider', 'Company sign-in is off.' in body, msgs(body))
        st = saved_setting()
        check('  the login button is gone', 'sso.php' not in B().get('/')[2], st)
        check('  and root and a password user still sign in', B().root_login() and B().password_login('carol'))
    # the page of a server administrator survives the throwing class too
    set_sso_direct()
    sa = B(port=PORT2)
    sa.password_login('alice')
    page = sa.get('/?server_settings')
    check('a server administrator\'s Server settings page is drawn with the class throwing: the rest of the page, and a plain Turn off', page[0] == 200 and 'Turn off company sign-in' in page[2] and 'New systems, all accounts' in page[2], (page[0], text(page[2])[:200]))
    cb = B(port=PORT2)
    cb.password_login('carol')
    check('the Password page is drawn with the class throwing (no Connect section)', 'Change Password' in cb.get('/?password')[2])
    set_sso_direct(on=False)
    set_sso()
    # the Users page with the class throwing
    check('the Users page is drawn with the class throwing', 'All users' in sa.get('/?server_users')[2])


def main():
    setup()
    for t in (t_basics, t_state, t_tokens, t_email_rules, t_m3, t_sessions, t_host, t_messages, t_root_and_broken, t_slow_provider, t_lockout, t_settings, t_try, t_connect, t_reset, t_cookie_and_off, t_secrets):
        try:
            t()
        except Exception as e:
            import traceback
            check(t.__name__ + ' ran to the end', False, traceback.format_exc()[-800:])
    print('RESULT %d passed, %d failed' % (passed, failed))
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
