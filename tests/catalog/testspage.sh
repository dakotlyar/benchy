#!/bin/bash
# The Tests page (R1b part 1): the native list and a test's page, tenancy of the signed catalog, escaping, the Classic page. A scratch server of its own (own network and volumes, a
# copy of the tree whose key table holds throw-away test keys). Driven by run.sh testspage (QC_IMAGE, QC_TREE): testspage.py against the bundles of make_page_bundles.php.
set -u
: "${QC_IMAGE:?run via run.sh testspage}" "${QC_TREE:?run via run.sh testspage}"
HERE=$(cd "$(dirname "$0")" && pwd)
RUN=${RUN:-qctp$$}
SV=${RUN}-tp
NEWTREE=$(mktemp -d /tmp/benchy-qc-tptree.XXXXXX)
BUNDLES=$(mktemp -d /tmp/benchy-qc-tpbundles.XXXXXX)
export TN_STATE=$(mktemp /tmp/benchy-tp-state.XXXXXX) TN_SRV=${SV}-srv
cleanup() { docker rm -f "${SV}-srv" >/dev/null 2>&1; docker volume rm -f "${SV}-lib" "${SV}-cache" >/dev/null 2>&1; docker network rm "${SV}-net" >/dev/null 2>&1; rm -rf "$NEWTREE" "$BUNDLES" "$TN_STATE" "$TN_STATE.init"; }
trap cleanup EXIT
SIMG=benchy-qc-sockets:$(docker image inspect -f '{{.Id}}' "$QC_IMAGE" | cut -c8-19)
docker image inspect "$SIMG" >/dev/null 2>&1 || printf 'FROM %s\nRUN docker-php-ext-install sockets\n' "$QC_IMAGE" | docker build -q -t "$SIMG" - >/dev/null || { echo "sockets image build failed"; exit 2; }
docker network create "${SV}-net" >/dev/null || exit 2
docker volume create "${SV}-lib" >/dev/null; docker volume create "${SV}-cache" >/dev/null
cp -a "$QC_TREE"/. "$NEWTREE"/
chmod 777 "$BUNDLES"
docker run --rm --network none -u 1000 -v "$QC_TREE":/bench:ro -v "$BUNDLES":/out "$QC_IMAGE" php -d memory_limit=512M /bench/tests/catalog/make_page_bundles.php /out || exit 2
cp "$BUNDLES/keys.json" "$NEWTREE/pts-core/static/catalog/keys.json"; rm -f "$BUNDLES/keys.json"
# one process makes the database first (server-init refuses root, so as an ordinary user on volumes handed over for it, then handed back to the server's root): several processes starting on a fresh one at once made the schema audit checks flaky
docker run --rm --network none -u 0 -v "${SV}-lib":/var/lib/benchy -v "${SV}-cache":/var/cache/benchy "$SIMG" chown -R 1000:1000 /var/lib/benchy /var/cache/benchy || exit 2
docker run --rm --network none -u 1000 -e PTS_FORCE_DAEMONIZED=1 -v "${SV}-lib":/var/lib/benchy -v "${SV}-cache":/var/cache/benchy -v "$NEWTREE":/bench:ro -w /bench "$SIMG" sh /bench/benchy server-init </dev/null >"$TN_STATE.init" 2>&1 || { echo "server-init failed"; tail -5 "$TN_STATE.init"; exit 2; }
docker run --rm --network none -u 0 -v "${SV}-lib":/var/lib/benchy -v "${SV}-cache":/var/cache/benchy "$SIMG" chown -R 0:0 /var/lib/benchy /var/cache/benchy || exit 2
docker run -d --name "${SV}-srv" --network "${SV}-net" --network-alias benchy-srv -p 127.0.0.1::8080 -e PHOROMATIC_HTTP_PORT=8080 -e PTS_FORCE_DAEMONIZED=1 --memory 2g \
	-v "${SV}-lib":/var/lib/benchy -v "${SV}-cache":/var/cache/benchy -v "$NEWTREE":/bench:ro -v "$BUNDLES":/bundles:ro -w /bench "$SIMG" \
	sh -c 'sh /bench/benchy start-phoromatic-server >/tmp/launcher.out 2>&1; sleep 3600' >/dev/null || exit 2
export TN_PORT=$(docker port "${SV}-srv" 8080/tcp | head -1 | sed 's/.*://')
for i in $(seq 1 60); do curl -s -o /dev/null "http://127.0.0.1:$TN_PORT/" && break; sleep 1; done
for i in $(seq 1 30); do docker exec "${SV}-srv" test -f /var/lib/benchy/phoromatic/phoromatic.db && break; sleep 1; done
echo "== the Tests page: native list and test pages, tenancy, escaping, the Classic page"
out=$(cd "$HERE" && timeout 1200 python3 -W ignore testspage.py 2>&1 </dev/null | head -c 100000)
printf '%s\n' "$out"
if grep -q '^FAILURES 0$' <<<"$out"; then echo "TESTS PAGE: PASS"; exit 0; fi
echo "TESTS PAGE: FAIL"; exit 1
