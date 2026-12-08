#!/bin/bash
# Runs inside the throw-away container of sso.sh (tree at /bench, no network but loopback). Two fake providers: A, whose CA goes into the
# system store (the "system CAs still trusted" check), and B, the one the tests talk to with its CA pasted. Then the PHP part.
set -u
cat /etc/os-release | grep -E '^PRETTY_NAME' | head -1
for w in A B; do
	if [ "$w" = A ]; then name=idp-a.test; port=18443; ctl=18444; else name=idp-b.test; port=18543; ctl=18544; fi
	python3 /bench/tests/sso/fake_provider.py --dir /tmp/idp-$w --name $name --port $port --ctl-port $ctl >/tmp/idp-$w.log 2>&1 &
	for i in $(seq 1 100); do [ -f /tmp/idp-$w/ready ] && break; sleep 0.1; done
	[ -f /tmp/idp-$w/ready ] || { echo "  FAIL  the fake provider $w did not start"; head -c 2000 /tmp/idp-$w.log; exit 1; }
	if [ "$w" = A ]; then
		cp /tmp/idp-A/ca.pem /usr/local/share/ca-certificates/idp-a-test.crt && update-ca-certificates >/dev/null 2>&1 || { echo "  FAIL  could not add provider A's CA to the system store"; exit 1; }
	fi
	export IDP_${w}_DIR=/tmp/idp-$w IDP_${w}_PORT=$port IDP_${w}_CTL=$ctl IDP_${w}_NAME=$name
done
export HOME=/tmp/h; mkdir -p $HOME
timeout 300 php -d display_errors=1 -d error_reporting=-1 /bench/tests/sso/sso_unit.php 2>&1
rc=$?
echo "rc=$rc"
exit $rc
