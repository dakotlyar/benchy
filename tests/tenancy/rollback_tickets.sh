#!/bin/bash
# Native tickets migration and rollback (schema step 71). OLD (default v0.25.1, schema 70) makes two accounts, users, systems, schedules, PTS tickets and results; this checkout migrates the database
# (every old row kept, new columns empty, one audit row, a 0600 backup); OLD opens the schema 71 database, lists everything and issues nothing for an ended native ticket; this checkout again.
# Driven by tenancy.sh (needs RUN, QC_NET, QC_IMAGE and QC_TREE) or run.sh rollback-tickets. Own server containers on a volume pair of their own, one after the other.
set -u
: "${QC_NET:?run via tenancy.sh}"
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../.." && pwd)
OLD=${OLD:-v0.25.1}
RB=${RUN}-rbtkt
OLDTREE=$(mktemp -d /tmp/benchy-qc-tktold.XXXXXX)
export TN_STATE=$(mktemp /tmp/benchy-rbtkt-state.XXXXXX) TN_SRV=${RB}-srv OLD
trap 'docker rm -f "${RB}-srv" >/dev/null 2>&1; docker volume rm -f "${RB}-lib" "${RB}-cache" >/dev/null 2>&1; rm -rf "$OLDTREE" "$TN_STATE"' EXIT
(cd "$REPO" && git archive "$OLD" | tar -x -C "$OLDTREE") || { echo "cannot export $OLD"; exit 2; }
docker volume create "${RB}-lib" >/dev/null; docker volume create "${RB}-cache" >/dev/null
rc=0
serve() {  # serve <tree> <label>
	docker rm -f "${RB}-srv" >/dev/null 2>&1
	docker run -d --name "${RB}-srv" --network "$QC_NET" -p 127.0.0.1::8080 -e PHP_CLI_SERVER_WORKERS=8 \
		-v "${RB}-lib":/var/lib/benchy -v "${RB}-cache":/var/cache/benchy -v "$1":/bench:ro -w /bench/pts-core/phoromatic/public_html \
		"$QC_IMAGE" php -d display_errors=0 -S 0.0.0.0:8080 -t /bench/pts-core/phoromatic/public_html >/dev/null || exit 2
	export TN_PORT=$(docker port "${RB}-srv" 8080/tcp | head -1 | sed 's/.*://')
	for i in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$TN_PORT/" && break; sleep 1; done
	echo "== $2"
}
phase() {
	local out; out=$(cd "$HERE" && python3 -W ignore rollback_tickets.py "$1" 2>&1 </dev/null | head -c 30000)
	printf '%s\n' "$out"
	grep -q '^FAILURES 0$' <<<"$out" || rc=1
}
serve "$OLDTREE" "$OLD: two accounts with systems, schedules, PTS tickets and results, schema 70"; phase old-first
serve "$QC_TREE" "this checkout migrates that database to schema 71"; phase new-first
serve "$OLDTREE" "$OLD on the schema 71 database"; phase old-again
serve "$QC_TREE" "this checkout again"; phase new-again
[ $rc -eq 0 ] && echo "TICKETS MIGRATION CHECK: PASS" || echo "TICKETS MIGRATION CHECK: FAIL"
exit $rc
