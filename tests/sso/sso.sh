#!/bin/bash
# The SSO web login tests (B6). Driven by run.sh sso (QC_IMAGE, QC_TREE). Throw-away containers with no network but loopback, nothing shared:
#   unit  phoromatic_oidc against two fake providers (tests/sso/fake_provider.py, made fresh with throw-away keys and certificates): the ID token
#         checks, the signing keys, the pasted CA, discovery and its cache, the two provider slots, the code exchange, slow and broken providers,
#         what the CA is trusted for, no secret in a message or a log. Run on the QC image and on Ubuntu 24.04 and 26.04 with the packages'
#         dependencies only, so the extensions and the curl build are the ones a server has.
#   web   (S2b) sso.php, the email rule, the sessions and the log-in page against a fake provider and a real Benchy server (php -S, eight workers) in one throw-away
#         container, on the QC image: state, tokens end to end, the email rule and M3, session ids and the 12-hour end, the Host header, the fixed messages, root and
#         passwords with a broken provider and a broken SSO class, a hanging provider (M1), the limit on failures, no secret in a file. (tests/sso/web_test.py)
#       S3 adds to it: the settings section (saving with the password, Check, Turn off with the provider or the SSO class broken), Try, Connect and its confirmation (M2),
#       the acting person's password on a reset (M4), the Users column and Unlink, one session cookie. (run.sh rollback-sso is a selector of its own: tests/tenancy/rollback_sso.sh.)
set -u
: "${QC_IMAGE:?run via run.sh sso}" "${QC_TREE:?run via run.sh sso}"
HERE=$(cd "$(dirname "$0")" && pwd)
rc=0
images=("$QC_IMAGE")
for v in 24.04 26.04; do
	[ "${SSO_PART:-all}" = web ] && break
	img=benchy-qc-sso-$v:$(cat "$HERE/Dockerfile.sso" | sha256sum | cut -c1-12)
	docker image inspect "$img" >/dev/null 2>&1 || docker build -q -t "$img" -f "$HERE/Dockerfile.sso" --build-arg BASE=ubuntu:$v "$HERE" >/dev/null || { echo "  FAIL  the image for Ubuntu $v did not build"; rc=1; continue; }
	images+=("$img")
done
PART=${SSO_PART:-all}   # (unit | web | all: for working on one part; the gate runs all)
for img in "${images[@]}"; do
	[ "$PART" = web ] && break
	echo "== unit part on $img"
	out=$(timeout 600 docker run --rm --network none --add-host idp-a.test:127.0.0.1 --add-host idp-b.test:127.0.0.1 -v "$QC_TREE":/bench:ro "$img" bash /bench/tests/sso/inner.sh 2>&1 </dev/null | head -c 400000)
	printf '%s\n' "$out" | grep -vE '^  PASS ' | head -c 60000
	echo "   $(printf '%s\n' "$out" | grep -c '^  PASS ') passed on $img"
	case "$out" in *"RESULT "*" 0 failed"*) ;; *) echo "FAILED: the unit part on $img"; rc=1;; esac
done
 # the web part
if [ "$PART" != unit ]; then
echo "== web part on $QC_IMAGE"
out=$(timeout 900 docker run --rm --network none --add-host idp-b.test:127.0.0.1 -v "$QC_TREE":/bench:ro "$QC_IMAGE" bash /bench/tests/sso/inner_web.sh 2>&1 </dev/null | head -c 400000)
printf '%s\n' "$out" | grep -vE '^  PASS ' | head -c 60000
echo "   $(printf '%s\n' "$out" | grep -c '^  PASS ') passed in the web part"
case "$out" in *"RESULT "*" 0 failed"*) ;; *) echo "FAILED: the web part"; rc=1;; esac
fi
[ $rc = 0 ] && echo "SSO: PASS" || echo "SSO: FAIL"
exit $rc
