#!/bin/bash
# Runs inside the throw-away container of sso.sh (tree at /bench, no network but loopback): the fake provider, a Benchy server on php -S with eight workers
# (the real default), and the web part of the tests (web_test.py). A second server runs on a copy of the tree whose phoromatic_sso.php throws.
set -u
python3 /bench/tests/sso/fake_provider.py --dir /tmp/idp --name idp-b.test --port 18543 --ctl-port 18544 >/tmp/idp.log 2>&1 &
for i in $(seq 1 100); do [ -f /tmp/idp/ready ] && break; sleep 0.1; done
[ -f /tmp/idp/ready ] || { echo "  FAIL  the fake provider did not start"; head -c 2000 /tmp/idp.log; exit 1; }
export HOME=/tmp/h; mkdir -p $HOME
# the Server settings page of the root login asks systemctl about the update helper; this container has none (and must never reach a host's), so a stand-in that says "not active"
printf '#!/bin/sh\nexit 3\n' > /usr/local/bin/systemctl && chmod +x /usr/local/bin/systemctl
cd /bench/pts-core/phoromatic/public_html
PHP_CLI_SERVER_WORKERS=8 php -d display_errors=0 -d log_errors=1 -d error_log=/tmp/php-errors.log -d auto_prepend_file=/bench/tests/sso/https_shim.php -S 127.0.0.1:8080 -t /bench/pts-core/phoromatic/public_html >/tmp/php.log 2>&1 &
# the copy whose SSO class throws (same storage folder, so the same users and settings)
mkdir -p /tmp/tree2 && cp -a /bench/. /tmp/tree2/ 2>/dev/null
sed -i '0,/^<?php$/s//<?php throw new Exception("test: this class is broken");/' /tmp/tree2/pts-core/objects/phoromatic/phoromatic_sso.php
cd /tmp/tree2/pts-core/phoromatic/public_html
PHP_CLI_SERVER_WORKERS=4 php -d display_errors=0 -d auto_prepend_file=/bench/tests/sso/https_shim.php -S 127.0.0.1:8081 -t /tmp/tree2/pts-core/phoromatic/public_html >/tmp/php2.log 2>&1 &
for i in $(seq 1 50); do curl -s -o /dev/null http://127.0.0.1:8080/ && break; sleep 0.2; done
timeout 900 python3 -u /bench/tests/sso/web_test.py 2>&1
rc=$?
echo "rc=$rc"
exit $rc
