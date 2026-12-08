#!/usr/bin/env python3
"""The web part of run.sh sso (B6 S2b): sso.php against a fake provider, in one throw-away container (inner_web.sh starts the provider and the server).

Not here, because they need the settings page, Check, Try and Connect (S3): the Connect confirmation (M2: nothing written until confirmed, the token, the other
user, five minutes, prompt=login on a Connect start), the acting administrator's password on a reset (M4), Connect from a root session, an identity linked to
another user being refused by Connect, and root turning SSO off from the page. Where a check needs a Connect link, the row is written straight into the table
(LinkedBy 'connect'), which is what Connect will write.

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


def set_sso(**kw):
    s = {'on': True, 'button': 'Example Corp', 'issuer': BASE, 'client_id': CLIENT_ID, 'client_secret': SECRET, 'address': ADDR, 'ca_pem': CA}
    s.update(kw)
    r = subprocess.run(['php', '/bench/tests/sso/set_sso.php', json.dumps(s)], capture_output=True, text=True)
    assert 'saved' in r.stdout, r.stdout + r.stderr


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
    # Connect replaces the link (until S3, the row Connect would write)
    sql_exec("UPDATE phoromatic_sso_links SET LinkedBy='connect' WHERE UserID='%s'" % user_id('frank'))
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
    check('sso.php refuses a POST (Connect and Try come with the settings page)', b.post('/sso.php', {'action': 'connect'})[0] == 405)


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
    set_sso()


def t_root_and_broken():
    print('== root and passwords never depend on SSO (review 14 without the settings page)')
    fresh()
    for label, apply in (('the provider stopped (nothing listens at the issuer)', lambda: set_sso(issuer='https://idp-gone.test:9')),
                         ('an issuer that is not a provider', lambda: set_sso(issuer='https://idp-b.test:18543/nothing-here')),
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
    slow = [k for k, v in results.items() if v[1] > 2.5]
    check('an agent request answers within 2 seconds while 12 starts and 8 callbacks hang the provider (%.2f s, status %d)' % (agent_t, r[0]), r[0] in (200, 401, 404, 429) and agent_t < 2.0, (r[0], agent_t))
    check('  root\'s password log-in answers within 2 seconds (%.2f s)' % root_t, root_ok and root_t < 2.0)
    check('  so does the log-in page (%.2f s)' % page_t, page_t < 2.0)
    check('  the rest were answered at once with "busy", never waited for: %d of 20 busy, %d held for more than 2.5 seconds (two slots, so at most two)' % (len(busy), len(slow)), len(busy) >= 16 and len(slow) <= 2, results)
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


def main():
    setup()
    for t in (t_basics, t_state, t_tokens, t_email_rules, t_m3, t_sessions, t_host, t_messages, t_root_and_broken, t_slow_provider, t_lockout, t_secrets):
        try:
            t()
        except Exception as e:
            import traceback
            check(t.__name__ + ' ran to the end', False, traceback.format_exc()[-800:])
    print('RESULT %d passed, %d failed' % (passed, failed))
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
