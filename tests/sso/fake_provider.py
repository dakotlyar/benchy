#!/usr/bin/env python3
"""A fake OpenID Connect provider for the SSO tests (run.sh sso). Standard library only; never a real identity provider.

  fake_provider.py --dir DIR --name HOST --port N --ctl-port M

At start it makes, with the openssl command line, a throw-away CA and a server certificate for HOST (nothing is committed; the files are in DIR:
ca.pem is the CA certificate to hand to the code under test). It then serves HTTPS on 127.0.0.1:N and a plain control interface on 127.0.0.1:M.

HTTPS paths: /.well-known/openid-configuration, /jwks, /token, and anything the test overrides. The test decides every answer through the control
interface, so one provider serves every case:
  POST /set    {"path": {"status": 200, "json": {...} | "body": "text", "headers": {...}, "delay": seconds, "size": bytes of filler}}   (merged per path)
  POST /reset  clears the overrides and the log
  GET  /log    one JSON object per request so far: method, path, auth (the Authorization header), body (the POST body), open (requests being answered, this one included, when it arrived)
  GET  /ready  200 once both listeners are up
Without an override: discovery lists this provider's own endpoints, /jwks is {"keys": []} and /token is a 400 invalid_grant.
"""
import argparse
import json
import os
import ssl
import subprocess
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

STATE = {"over": {}, "log": [], "lock": threading.Lock(), "base": "", "open": 0}


def make_certs(d, name):
    def run(*a):
        subprocess.run(a, check=True, cwd=d, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", "ca.key", "-out", "ca.pem", "-subj", "/CN=Benchy test CA " + name, "-days", "2",
        "-addext", "basicConstraints=critical,CA:TRUE", "-addext", "keyUsage=critical,keyCertSign")
    run("openssl", "req", "-newkey", "rsa:2048", "-nodes", "-keyout", "server.key", "-out", "server.csr", "-subj", "/CN=" + name)
    with open(os.path.join(d, "server.ext"), "w") as f:
        f.write("subjectAltName=DNS:%s\nbasicConstraints=CA:FALSE\n" % name)
    run("openssl", "x509", "-req", "-in", "server.csr", "-CA", "ca.pem", "-CAkey", "ca.key", "-CAcreateserial", "-out", "server.pem", "-days", "2", "-extfile", "server.ext")


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *a):
        pass

    def answer(self, method):
        n = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(n).decode("utf-8", "replace") if n else ""
        path = self.path.split("?")[0]
        with STATE["lock"]:
            STATE["open"] += 1
            STATE["log"].append({"method": method, "path": path, "auth": self.headers.get("Authorization"), "body": body, "open": STATE["open"]})
            over = dict(STATE["over"].get(path, {}))
        try:
            if over.get("delay"):
                time.sleep(float(over["delay"]))
        finally:
            with STATE["lock"]:
                STATE["open"] -= 1
        status, headers, out = over.get("status", 200), dict(over.get("headers", {})), None
        if "json" in over:
            out = json.dumps(over["json"]).encode()
            headers.setdefault("Content-Type", "application/json")
        elif "body" in over:
            out = over["body"].encode()
        elif "size" in over:
            out = b"x" * int(over["size"])
        elif over:
            out = b""
        elif path == "/.well-known/openid-configuration":
            b = STATE["base"]
            out = json.dumps({"issuer": b, "authorization_endpoint": b + "/authorize", "token_endpoint": b + "/token", "jwks_uri": b + "/jwks",
                              "response_types_supported": ["code"], "id_token_signing_alg_values_supported": ["RS256"],
                              "code_challenge_methods_supported": ["S256"], "token_endpoint_auth_methods_supported": ["client_secret_basic", "client_secret_post"]}).encode()
            headers.setdefault("Content-Type", "application/json")
        elif path == "/jwks":
            out = b'{"keys": []}'
            headers.setdefault("Content-Type", "application/json")
        elif path == "/token":
            status, out = 400, b'{"error": "invalid_grant"}'
            headers.setdefault("Content-Type", "application/json")
        else:
            status, out = 404, b"{}"
        self.send_response(status)
        for k, v in headers.items():
            self.send_header(k, v)
        self.send_header("Content-Length", str(len(out)))
        self.send_header("Connection", "close")
        self.end_headers()
        try:
            self.wfile.write(out)
        except (BrokenPipeError, ConnectionResetError):
            pass

    def do_GET(self):
        self.answer("GET")

    def do_POST(self):
        self.answer("POST")


class Control(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def reply(self, code, obj):
        out = json.dumps(obj).encode() if not isinstance(obj, bytes) else obj
        self.send_response(code)
        self.send_header("Content-Length", str(len(out)))
        self.end_headers()
        self.wfile.write(out)

    def do_GET(self):
        if self.path == "/log":
            with STATE["lock"]:
                self.reply(200, "\n".join(json.dumps(x) for x in STATE["log"]).encode())
        else:
            self.reply(200, {"ready": True})

    def do_POST(self):
        n = int(self.headers.get("Content-Length") or 0)
        data = json.loads(self.rfile.read(n) or b"{}")
        with STATE["lock"]:
            if self.path == "/reset":
                STATE["over"].clear()
                STATE["log"].clear()
            elif self.path == "/set":
                for k, v in data.items():
                    STATE["over"][k] = v
        self.reply(200, {"ok": True})


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dir", required=True)
    ap.add_argument("--name", required=True)
    ap.add_argument("--port", type=int, required=True)
    ap.add_argument("--ctl-port", type=int, required=True)
    a = ap.parse_args()
    os.makedirs(a.dir, exist_ok=True)
    make_certs(a.dir, a.name)
    STATE["base"] = "https://%s:%d" % (a.name, a.port)
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(os.path.join(a.dir, "server.pem"), os.path.join(a.dir, "server.key"))
    https = ThreadingHTTPServer(("127.0.0.1", a.port), Handler)
    https.daemon_threads = True
    https.socket = ctx.wrap_socket(https.socket, server_side=True)
    ctl = ThreadingHTTPServer(("127.0.0.1", a.ctl_port), Control)
    ctl.daemon_threads = True
    threading.Thread(target=https.serve_forever, daemon=True).start()
    with open(os.path.join(a.dir, "ready"), "w") as f:
        f.write(STATE["base"])
    ctl.serve_forever()


if __name__ == "__main__":
    sys.exit(main())
