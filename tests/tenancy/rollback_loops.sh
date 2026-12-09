#!/bin/bash
# B10 migration and rollback (Baseline mode loops, schema step 70): the release before it (OLD, default v0.22.0, schema 69) makes two accounts, users and a suite in each; this checkout migrates that
# database (every table kept, the two loop tables made, LoopJSON and the job's loop columns added, one audit row, a 0600 backup), writes loop settings and a loop result twice (one iteration), and
# serves the suites with their `loop`; OLD opens the schema 70 database and signs people in while it ignores all of it; this checkout again still has the loop. Driven by tenancy.sh (needs RUN, QC_NET,
# QC_IMAGE and QC_TREE) or run.sh rollback-loops. Own server containers on a volume pair of their own, one after the other.
set -u
: "${QC_NET:?run via tenancy.sh}"
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../.." && pwd)
OLD=${OLD:-v0.22.0}
RB=${RUN}-rbloop
OLDTREE=$(mktemp -d /tmp/benchy-qc-loopold.XXXXXX)
export TN_STATE=$(mktemp /tmp/benchy-rbloop-state.XXXXXX) TN_SRV=${RB}-srv OLD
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
	local out; out=$(cd "$HERE" && python3 -W ignore rollback_loops.py "$1" 2>&1 </dev/null | head -c 30000)
	printf '%s\n' "$out"
	grep -q '^FAILURES 0$' <<<"$out" || rc=1
}
serve "$OLDTREE" "$OLD: two accounts with users and a suite each, schema 69"; phase old-first
serve "$QC_TREE" "this checkout migrates that database to schema 70"; phase new-first
serve "$OLDTREE" "$OLD on the schema 70 database"; phase old-again
serve "$QC_TREE" "this checkout again"; phase new-again
[ $rc -eq 0 ] && echo "LOOPS MIGRATION CHECK: PASS" || echo "LOOPS MIGRATION CHECK: FAIL"
exit $rc
