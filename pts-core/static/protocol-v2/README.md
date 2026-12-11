# Agent protocol v2

How a native engine on a machine talks to a Benchy (Phoromatic) server: it
enrolls once, then polls for work, runs it, reports as it goes and uploads the
result. This directory is the contract between the two halves. The design is
section T10 of `benchy-independence.md` in the staff repo; where this file and
that section differ, this file is what the engine and the server are built to.

The engine side is `benchy-engine agent` (contract v1, section 12.10). The server
side is `pts-core/phoromatic/public_html/api/v2/` in Benchy. Benchy keeps a copy of this
directory and `../result-v1.schema.json` at a pinned ref, the way the engine keeps
`spec/contract-v1/`, but with the arrow the other way round: the engine repo owns
these files.

## Files

| File | What |
|---|---|
| `v2.schema.json` | one JSON Schema, with a `$def` for every request and reply body (table below) |
| `../result-v1.schema.json` | the native result format, and the body of a result upload (`#/$defs/upload`) |
| `examples/<def>.json` | one valid body per message def; the tests check them, and a server can use them as fixtures |
| `embed.go` | the same files as Go values, for the engine's fake server |

Validate a body against the def named in the table, for example
`v2.schema.json#/$defs/poll_request`. Readers ignore fields they don't know.
Within v2 a change only adds things. A change that breaks a reader is v3.

## The basics

* JSON over HTTPS, UTF-8. The server refuses plain HTTP with `426 https_required`
  (a server setting can allow it for test rigs).
* No account id in any URL. The token says which account and which system it
  belongs to, so renaming a tenant or moving a system never touches an agent.
* Every reply, success or error, carries `{"api": 2, "server": "<version>"}`.
* After `enroll`, every call has `Authorization: Bearer bsa_...`. The server keeps
  only the token's SHA-256.
* Request bodies are at most 1 MiB, except the result upload (16 MiB).
* `{id}` in a URL is the integer `job.id` from a poll reply.

## Endpoints

| Call | Request def | Reply def (success) |
|---|---|---|
| `POST /api/v2/enroll` (no auth); also `POST /api/v2/enrol` | `enroll_request` | `enroll_response` (201) |
| `POST /api/v2/agent/hello` | `hello_request` | `hello_response` |
| `POST /api/v2/agent/poll` | `poll_request` | `poll_response` |
| `POST /api/v2/jobs/{id}/events` | `events_request` | `events_response` |
| `POST /api/v2/jobs/{id}/result` | multipart, see below | `result_response` |
| `POST /api/v2/jobs/{id}/end` | `end_request` | `end_response` |
| `POST /api/v2/results` | multipart, see "Local results" below | `local_result_response` (201, or 200 for a repeat) |
| `POST /api/v2/loops/{id}` | `loop_report_request` | `loop_report_response` (Baseline mode, B10): the PC's phase report for one of its own loops. `{id}` is the engine's loop id; the account and system are the token's. Needs an approved system and no particular token scope (the upload-only token may call it) |
| `GET /api/v2/catalog` | none | `catalog_list_response`: `catalog: {tiers: [...]}` at the top level beside `api` and `server`, the caller's catalogs (catalog-index.md 11.1; server NC3, engine 0.13.0) |
| `GET /api/v2/suites` | none | `suites_response`: `suites` at the top level beside `api` and `server`, the suites built on the server for the caller's own account, at most 200, by id, each member with a `confirmed` flag (account suites; server release after 0.19.1, engine 0.17.0). Needs an approved system; a server older than the route answers 404 |
| `GET /api/v2/catalog/{tier}/index.signed` | none | the signed index, as bytes (catalog-index.md 11); `404 not_found` for a catalog the caller's tenant isn't granted |
| `GET /api/v2/catalog/packs/{pack_sha256}` | none | the pack, as bytes |
| `GET /api/v2/engine/index.signed` | none | the signed engine index (`engine.signed`), as bytes; 404 when the server has none (engine self-update) |
| `GET /api/v2/engine/files/{sha256}` | none | an engine archive named by the signed index, as bytes |
| `GET /api/v2/server` (no auth) | none | `server_info` |

**Signed catalog (E4.3, additive).** `hello_response.catalog` is `{"tiers": [{"tier", "generation", "sequence"}]}`
when the server holds a signed catalog, and absent otherwise. An agent whose own pair for a tier is lower
fetches `index.signed` for it and checks it itself: the server can't forge it. A pack is fetched by its hash
alone, and checked against the signed index before anything is unpacked. A 404 on either route means the
server has no catalog, and the agent keeps its built-ins. `job_test.version` is an optional `x.y.z`: the agent
runs exactly that version or fails the job, and a server must not send it to an agent whose hello capabilities
lack `catalog_v1`.

**Named catalogs (catalog-index.md 11.1, additive).** `tiers[].tier` is any catalog name
(`^[a-z][a-z0-9]{1,23}$`, reserved names excluded) and each item MAY carry `title` (at most 40 bytes). A server lists a
name other than `public` and `private` in hello only to an agent whose hello capabilities include
`catalog_named_v1`, and lists only the catalogs the agent's tenant is granted. `GET /api/v2/catalog` returns the
tenant's catalogs in the order `public`, `private`, then by name, with no capability filter; a server older than the
route answers 404. A catalog the tenant isn't granted answers 404 on its index and on a pack only that catalog names.

Any failure is `error_reply`. A `/jobs/{id}` URL that names a job of another
account is `404 not_found`, the same as a job that doesn't exist, so job ids reveal
nothing across accounts; 409 `job_not_yours` is only for another system's job inside the
agent's own account.

**enroll.** An admin makes a single-use code (`ben_` plus 43 characters, good for
24 hours) on the Systems page and hands it over, usually inside a pairing string
`benchy-enroll:https://host:port?code=ben_...&ca=<sha256 hex>`. The agent sends the
code with a description of the machine (see `machine_id` below) and gets back a long-lived system token (`bsa_` plus 43). The token is shown
to nobody. Enrolling a system again revokes its previous token.

*Two spellings of the path.* The path is `/api/v2/enroll`. Servers up to Benchy 0.9.4 only
have the old spelling, `/api/v2/enrol`, and Benchy 0.9.5 and later serve both, with
identical bodies and replies. An agent posts to `/enroll` first and goes to `/enrol` only
when the answer is a 404 (any other answer, an error included, means the path exists and
is final). A pairing string starts with `benchy-enroll:`; the old `benchy-enrol:` is
accepted by the agent and may still be issued by an older server.

**Join codes (server discovery D2, local).** `enroll_request` carries either `code` (the `ben_` code above) or `join_code`, never both
(a body with both, or with neither, is `400 bad_request`). A join code is meant to be read aloud or typed: ten characters from the Crockford
base32 alphabet (`0123456789ABCDEFGHJKMNPQRSTVWXYZ`), shown as `K7Q-29X-A1FH`. On the wire it is the canonical form `K7Q29XA1FH`: upper
case, no hyphens or spaces. A client normalizes what a person typed first (case, hyphens and spaces are ignored; `I` and `L` read as `1`, `O`
as `0`).

* The first six characters, R, are random (30 bits). The last four, C, are a check (20 bits) that ties the code to the server that made it:
  `C = base32(first 20 bits of SHA-256("benchy-join-v1" 0x00 R 0x00 anchor))`, where R is the six characters as upper-case text, the 20 bits
  are the top 20 bits of the digest (the first two bytes and the high half of the third), and base32 writes them as four characters, 5 bits
  each, most significant first.
* The anchor is what a client can learn about a server without trusting it. In `internal` TLS mode it is the SHA-256 of the root CA
  (`server_info.tls.ca_sha256`, the same CA `server.php?benchy_ca` serves), as lower-case hex. In `file` and `acme` mode it is `"name:"` plus the
  primary name: the first entry of `server_info.tls.names`, lower case (the names are plain ASCII, so that is already its IDNA A-label).
* Test vectors, so two implementations can be compared. With the anchor `b0d6e1c2f3a4958677685746352413020f1e2d3c4b5a69788796a5b4c3d2e1f0`
  (internal mode): `K7Q29X` gives `K7Q29XJS23`, `000000` gives `000000SDC8`, `ZZZZZZ` gives `ZZZZZZVNC9`. With the anchor
  `name:server.example.com`: `K7Q29X` gives `K7Q29XXGS1`, `000000` gives `000000R1N1`, `ZZZZZZ` gives `ZZZZZZAPPX`.
* **Check before sending.** The client works out the anchor of the server it is about to use, recomputes C and, when it differs, does not send
  the request at all: a rogue server or a man in the middle never sees the code. Only when it matches does the client pin that CA (internal
  mode) or insist on a verified connection to the primary name (the other modes), and send `join_code` over that connection. The server does not
  repeat the check: its anchor is public, so it would prove nothing.
* The server keeps only the SHA-256 of the ten characters, finds a join code only among join codes (an ordinary code sent as `join_code`, or a
  join code sent as `code`, is `401 code_invalid`), and takes one for an hour, once. Errors are the existing `code_invalid`, `code_expired` and
  `code_used`. The code belongs to the account that made it, as an ordinary code does.
* **Lockout.** Failed join codes count toward the same per-address lockout as ordinary codes (10 in 15 minutes, then `429 rate_limited` with
  `Retry-After`). On top of that, 100 failed join codes from all addresses together inside 10 minutes switch join codes off server-wide for 10
  minutes: every `join_code` request then gets `429 rate_limited` (with `Retry-After`) and is not counted again, while ordinary codes keep working.
  `server_info.join_codes` stays `true` while the built-in HTTPS is on; a client that is told 429 shows the server's message.

**machine_id.** Every `hello` and `poll` carries the machine's id, and `enroll` carries it as
`machine.machine_id`. It is `HMAC-SHA256(key = /etc/machine-id or the Windows MachineGuid,
message = "benchy-engine machine id v1")` in 64 hex digits, so it can't be matched against
another program's plain hash of the same id, and the raw id never leaves the machine. With
no machine id the key is `"no-machine-id:" + hostname`. The server stores the one it
sees at enroll and compares: on a mismatch it issues no job and says so in `hold` (a cloned
VM is sharing the token; the clone should re-enroll).

**hello.** Sent when the agent starts, every 6 hours, and whenever a reply says
`rehello`. It carries the sysinfo and the agent's catalogue of runnable native
tests (the contract's `test_info` shape), which the schedule page offers to the
admin. It also says which job the agent is still holding (`current_job`) and how
many interrupted run directories it has kept (`kept_run_dirs`). The reply says
what the server thinks the system is (`policy`, `approved`), how often to poll,
and which download `mirrors` to try after the user's own. Mirrors must be `https://` URLs on the server's own hostname (a certificate names a host, and a private CA is trusted for that host only). The agent drops any other entry with one warning, whatever it is: `http`, `file:///`, a path, a UNC share (which would send the user's Windows credentials to another machine), or another host. The user's own `BENCHY_MIRRORS` keeps its full syntax.

**poll.** The heartbeat while idle. `state` is `idle`, or `busy` when a person is
running something on the machine (the agent probes the local run lock before
each poll). The reply is either a `job` or a `hold`: a sentence for people
saying why there is nothing to do ("This system is set to the PTS engine."). A job
the agent already holds comes back unchanged, and the agent doesn't run it a second
time: a poll reply whose job is the one in `current_job` is not new work. A job the
server thinks is running but the agent doesn't report as `current_job` ends as `lost`.

While `current_job` is set, the agent takes no new job, and the server issues none.
That includes the time a finished job's result is still waiting in the agent's outbox
for the upload to get through. The outbox entry keeps both halves, the upload and the
`end` call that follows it, and the job stays `current_job` until both have been
accepted.

**events.** Batches of the child engine's contract v1 event objects, exactly as it
printed them, in order. Every item needs `v`, `type`, `seq` and `ts`; validate the
whole object against `../contract-v1/v1.schema.json`. The server de-duplicates on
`(run, seq)`, so resending a batch is safe. While a job runs this is also the
heartbeat, so a batch goes out at least every 60 seconds, and when the child has
printed nothing an empty batch (`"events": []`) is the heartbeat.
The stream can also hold a few events the agent wrote itself (a warning that it dropped
something from the job, say): `log` events with `source: engine` that carry the agent's
own run id, and sequence numbers of the agent's own. There is no `hello` for that run
id; they are not part of the child's `(run, seq)` space and the server should keep them
as they are. `cancel` in the reply is always `false` for now; an agent that gets `true`
cancels its child.

**result.** `multipart/form-data` with a `result` part (`application/json`: a saved
result, `result-v1`, with exactly one run, whose `run` is the job's run id) and an
optional `events` part (the whole event stream as gzip-compressed JSON lines,
4 MiB at most). The reply is `{upload_id, url}`. A second upload for the same run id
returns the first reply, so an agent can retry freely. A run that has no `ok` entry
is `422 result_invalid`; an agent stops retrying on a 422.

**end.** The last call for every job, and safe to repeat. `status` is `ok`,
`partial`, `failed`, `cancelled` or `deferred`; for a `loop_start` job (see "A restart loop the server starts" below) also `loop_started` or `refused`. `deferred` means the agent never got
the machine (a local run won the race), or was stopped before it started the child: the
server doesn't count the trigger as run. `cancelled` with reason `local_cancel` does count it, so a job a person stopped
isn't started again a minute later. `lost` is a status only the server sets.

## Errors

| HTTP | `error.code` |
|---|---|
| 400 | `bad_request` |
| 401 | `unauthenticated`, `token_revoked`; on `enroll` only: `code_invalid` (unknown or revoked), `code_expired`, `code_used` |
| 403 | `tenant_suspended`, `wrong_token_scope` (an upload-only token on any route but `POST /api/v2/results` and `POST /api/v2/loops/{id}`), `system_not_approved`, `local_results_off` |
| 404 | `not_found` |
| 409 | `job_not_yours` (a job of another system in the same account), `job_ended`, `run_conflict` |
| 413 | `too_large` |
| 422 | `result_invalid` |
| 426 | `https_required` |
| 429 | `rate_limited` (a `Retry-After` header is welcome, not required; also the answer to every join code while join codes are switched off after too many wrong ones) |
| 5xx | `server_error` |

The server sends only the codes in this table (they are `server_error_code` in the
schema). `error.code` itself is an open string, matching `^[a-z][a-z0-9_]*$`: an agent
accepts any code, and one it doesn't know it handles by the HTTP status. That keeps a
later auth scheme (which would bring its own codes) from needing a new protocol version. `token_revoked`
and `unauthenticated` stop the agent. Network errors, 5xx and 429 are retried
with backoff. `tenant_suspended` waits an hour.

How the engine reports these to its caller (as `permission`, `network` or `server`
errors with a `detail.reason`) is in contract v1, section 12.10.

## Local results (Benchy 0.10.0, additive)

`POST /api/v2/results` takes one run that a person ran at the machine, with no job behind it. It is filed under the system the token belongs to, and no other. The body is multipart with one
`result` part (result-v1.schema.json `$defs/upload`: exactly one run, versions filled in, 16 MiB at most); a part named `events` is ignored. The reply is `201 {upload_id, url, duplicate: false, origin: "local"}`.

The run id is the key. `(account, system, run)` is unique across local uploads and jobs, so a repeat (a lost reply, a double click) is `200` with the first reply and `duplicate: true`, and a run that a scheduled
job already sent is that job's upload with `origin: "job"`. The same run id with other content is `409 run_conflict`.

The server checks, in this order: HTTPS and the token (426, 401, 403 `tenant_suspended`), the system's approval (403 `system_not_approved`), the account's switch (403 `local_results_off`, permanent until
an administrator turns it on), at most 120 uploads per system per hour (429 with `Retry-After`), the size, JSON and shape (413, 400, 422 `result_invalid`, which includes a run with no `ok` test), and the machine:
a run whose `machine_id` is not the one the token was enrolled with is `422` ("This run was made on another computer."); a run with none is accepted. A bench system's result is filed under its open
session as an ad-hoc upload.

`runs[].ran_by` and each entry's `source` are what the machine reported. The server shows them as that, and checks a catalog claim against its own catalog without ever refusing a result for it.

## Baseline mode loop reports (Benchy 0.23.0, engine 0.19.0, additive)

Baseline mode runs a suite several times on one PC so a person can compare the PC with and without some software. The engine on the PC runs the loop; the server keeps a record of it and holds scheduled jobs back while one is open. Two things cross this wire: a **phase report** the PC sends, and the `loop` object inside each result it uploads. The desktop client and the Unattended agent don't call the loop route; the engine does, with the token the PC already has.

### `POST /api/v2/loops/{id}`

`{id}` is the engine's loop id (it is also `loop.id` in every result of the loop), 6 to 64 characters from `A-Z a-z 0-9 . _ -`, starting with a letter or digit. A path that doesn't match isn't this route. The account and the system are the token's: a loop is found by them and never by anything in the body, so one PC can't touch another PC's loop.

**Auth.** Bearer token, as every route after `enroll`. The system must be approved. An **upload-only** token (the one the person's own engine keeps on an Unattended PC) may call this route and `POST /api/v2/results`, and nothing else: on any other route it gets `403 wrong_token_scope`.

**Request** (`loop_report_request`, at most 8192 bytes). Sent at each phase change, and again every minute while the loop's engine process is alive, for every loop whoever started it (every 5 minutes before engine 0.20.0):

| Field | Type | Meaning |
|---|---|---|
| `v` | 1 | required |
| `kind` | `restart` or `session` | required. `restart` is a loop with automatic restarts |
| `planned` | integer 1 to 20 | required. Counted iterations the loop plans |
| `phase` | string | required. `checking`, `settling`, `running`, `cooling`, `sending`, `countdown`, `restarting`, `paused` or `ended` |
| `suite` | `{id, revision, tests_sha256}` | required. The suite the loop froze: ids are integers, `tests_sha256` is 64 lowercase hex digits |
| `reason` | code or null | why the loop is in this **phase** (`settle_boot`, `paused` for `pause_requested`, and so on). Never an iteration's reason |
| `iteration`, `outcome`, `outcome_reason`, `run` | integer, string, code, run id (each may be null) | with `iteration`: how that iteration ended. `outcome` is `counted`, `practice`, `failed` or `left_out`. `outcome_reason` is **its own** reason, such as `wake_during_test`; absent or null leaves the reason the server already holds. `run` is the saved result's run id (`^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$`). An iteration above `planned`, or an outcome the server doesn't know, is ignored |
| `started`, `deadline` | RFC 3339 or null | the loop's start and its own deadline. The server keeps the deadline no later than 25 hours after the start |
| `side` | `without`, `with` or null | the person's choice |
| `label` | string or null, at most 200 characters | the person's own text. The server removes control and invisible characters and line breaks. It is user text: escape it wherever you print it |
| `engine` | string or null | the engine version |
| `start_job` | integer 1 to 2147483647, optional | engine 0.20.0, only for a loop the server started: the `id` of the `loop_start` job that started it. See "The loop and its schedule" below |

Reason codes come from the engine's fixed list (see the engine's `spec/contract-v1/README.md`, "Baseline mode: commands, events and codes"). A code the server doesn't know is kept as `other`. The server writes every sentence itself and shows no free text from a PC.

**Reply.** `200 {"api": 2, "server": "<version>", "cancel": false}`. `cancel` is true once an administrator canceled the loop on the server, and stays true. A canceled loop no longer holds jobs back, from the moment it is canceled. Only an engine from 0.20.0 reads the field, so the server refuses to cancel a loop whose engine reported an older version (see "Cancel loop" below). The first report makes the loop's row, so a loop shows up within seconds of Start. A loop that is already `ended` stays ended: a late report can still change its iterations.

**Errors.**

| HTTP | `error.code` | When |
|---|---|---|
| 400 | `bad_request` | the body isn't one JSON object or doesn't match `loop_report_request`; `planned` above 20; the loop id was already started as another kind of loop or for another suite |
| 401 | `unauthenticated`, `token_revoked` | no or bad token |
| 403 | `system_not_approved`, `tenant_suspended` | as for every route. An upload-only token never gets `wrong_token_scope` here |
| 404 | `not_found` | the id doesn't match the pattern above: "No such endpoint." |
| 413 | `too_large` | body over 8192 bytes |
| 426 | `https_required` | plain HTTP |
| 503 | `server_error` | the server's database is still being upgraded (Baseline mode needs schema step 70), or is busy. Try again; the engine does at the next change or tick |
| 500 | `server_error` | the report couldn't be saved |

A failed report never stops a loop. The engine logs one line and sends the latest state next time.

```
curl -sS -X POST https://benchy.example/api/v2/loops/20261208T181000Z-4f1c9a \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d @examples/loop_report_request.json
```

The request body is `examples/loop_report_request.json` and the reply is `examples/loop_report_response.json`; the repository's protocol tests check both against `v2.schema.json`. These examples were not sent to a running server for this document.

### The `loop` object in a result

A result a PC uploads (`POST /api/v2/results`, or a job's result) may carry `runs[].loop`, beside `usage` (result-v1, engine 0.19.0). The server files the run under its loop in the same transaction as the upload: iteration 0 is the practice run, `left_out` names a run the engine threw away (a wake, a restart during the test). The same run again changes nothing, and a counted iteration keeps its first result. A `loop` object the server can't use (wrong shape, ids, sizes) is ignored: the result is stored, ungrouped. Deleting a result marks its iteration "result deleted".

### Suites: `GET /api/v2/suites`

Each suite carries `loop`, `{v: 1, iterations, restart, settle_min, cooldown_min}` or `null`. It is the server's own reading of the suite's Baseline mode settings, stored as `LoopJSON`: iterations 1 to 20 (3 by default), `settle_min` 5 to 30 (10 by default; always 10 without restarts), `cooldown_min` 0 to 10 (1 by default), and `restart` only for a real JSON `true`. A value out of range is refused when the suite is saved; one stored out of range reads back as `null`. A suite that restarts the PC can only be saved by an account administrator.

### The job hold

While a loop is open on a PC, `POST /api/v2/agent/poll` answers that system's agent with no job and `hold` "A Baseline mode loop is open on this PC, so no job is started until it ends." A loop is open when it hasn't ended and its deadline hasn't passed (at most 25 hours after its start). Only a system's newest loop holds. The hold covers every system of the account whose live token was enrolled by the same machine id, so the Unattended agent's system is held by the person's loop on the same PC. The PC's own agent also takes no job while the PC-wide lock file is there (see the engine spec); the server then shows "Busy with a local run: a Baseline mode loop is open".

### What the server shows

"All results are in" appears only when the loop has ended and every finished iteration has a stored result. "No word since" appears after 30 minutes without a report or a result, with the last iteration received.

## Why it is shaped like this

* **Bearer token, not request signing.** HTTPS is required, the server stores only
  a hash, and signing would mean storing a usable key. `hello_response.auth` lists
  the accepted schemes (`["bearer"]`), so another one can be added later without
  a new protocol version.
* **The agent is a client of its own engine.** It never runs a test itself. The
  events a job produces are the engine's own, forwarded as they are, so the
  server needs no second event vocabulary.
* **One format on the wire for results.** The upload is the file the engine
  already saves. Turning it into `composite.xml` is the server's job, and only the
  server knows both formats.

**Who are you (server discovery, local).** `GET /api/v2/server` needs no token and answers over HTTPS only (a plain-HTTP
request is `426 https_required` even where a test rig allows HTTP for the rest). It says what a client needs to show a
found server and to know how its certificate is made: the network name, the version, the protocol list, the certificate
mode and names, the internal CA's SHA-256 where there is one, and whether join codes are accepted. It never says anything
about accounts or counts. All of it is a hint that anyone on the network can forge, so a client fetches it with
certificate verification off, labels it unverified and keeps none of it as trust. More than 60 requests a minute from one
address get `429 rate_limited`.

## A restart loop the server starts (Benchy 0.24.0, engine 0.20.0, additive)

A schedule that holds one Baseline mode suite **with restarts** starts the loop on the PC, instead of running the suite's tests once. The wire shape (the job, its end, the codes) is in the engine's `spec/protocol-v2/README.md`, "A restart loop the server starts"; this part is what the server decides. The agent runs no test for such a job. It checks the PC, hands four numbers to the desktop client's tray and answers within about two minutes. The server can ask; the PC decides.

### Which schedules, and which PCs

* A schedule is a **restart-loop schedule** when its native rows include a suite whose Baseline mode has `restart: true`. It must hold that one suite and nothing else: a second test or suite on the schedule would silently never run, so the server refuses to add anything else to one (and the other way round) and, as a backstop, holds one that got that way ("give the suite that restarts the PC a schedule of its own"). A Baseline suite **without** restarts keeps today's behavior: its tests run once as an ordinary job.
* Such a schedule counts as an **administrator schedule**: attaching the suite, changing its systems, groups, days or time, enabling it and Run Now need account-administrator rights (level 1) and write an audit row each, as for a test that needs administrator rights.
* A system is given the job only when its last hello had capabilities `baseline_loop_v1`, `elevation_desktop` and `server_loop_start_v1` and `may_restart: true` (the server stores `may_restart` only for a JSON `true`), and it isn't on a test bench. The loop-open hold (no job while a loop is open on the PC) comes first, as for every job. Otherwise the start is **held** and the poll's `hold` says why, in `Schedule "<title>": <sentence>.`:

| Sentence | When |
|---|---|
| needs the Benchy app's agent (desktop mode) | the system reported `elevation_unattended`, or lacks `elevation_desktop` |
| needs a newer Benchy app and engine | no `baseline_loop_v1`, or no `server_loop_start_v1` (an engine before 0.20.0, or a tray that can't take the start) |
| switch on 'Benchy may restart this PC' at the PC | `may_restart` is false or absent |
| not on a test bench | the system has an open bench session |
| give the suite that restarts the PC a schedule of its own | the schedule holds more than the restart suite |

### The one-hour window

A `loop_start` job that isn't issued within **one hour of its trigger time** is never issued. The trigger time is the schedule's time on the day, or, for Run Now, the press. A schedule made or changed after the hour was over missed nothing and gets no row. The row for such a start reads "Not started: nobody was signed in at the PC within an hour of <time>" (or the held sentence above, if that was the reason). The window is the server's alone: an engine neither knows nor checks it.

### The job's row

Each start is one job row per system and trigger. A job that was never issued is `waiting` (held) or `not_started` (window over) and the agent never sees it. The schedule's page and the loop page show:

| Row | Words |
|---|---|
| held, inside the hour | "Waiting: <held sentence>" |
| issued, no answer yet | "Starting: waiting for the PC" |
| `loop_started` | "Loop started" and a link to the loop |
| `refused` | "Not started: <sentence for the code>" |
| `not_started` or a held start past its hour | "Not started: nobody was signed in at the PC within an hour of <time>" |
| `failed` with a reason ending "the job names no test" | "Not started: this PC needs a newer Benchy" (an agent before 0.20.0) |
| any other end | "Not started: the PC did not finish taking the start" |

### Ending a start

`POST /api/v2/jobs/{id}/end` takes `loop_started` and `refused` for a job of kind `loop_start` only (`400 bad_request` "Only a loop start ends that way." for any other job). `loop_started` needs `loop`, the loop's key, matching `^[0-9A-Za-z][0-9A-Za-z._-]{5,63}$` (else `400 bad_request`). `refused` keeps `reason` if it is a code the server has a sentence for, otherwise files it as `other`. The sentences (`phoromatic_loops::REASONS`) cover the codes in the engine's table: `server_restarts_off`, `needs_desktop_agent`, `too_soon`, `busy`, `others_signed_in`, `bad_job`, `tray_gone`, `tray_too_old`, `no_answer`, `not_offered`, `suite_unknown`, `not_restart_suite`, `check_blocked`, `state_unwritable`, `other`, and for a loop that paused or ended, `cancelled_server` and `others_signed_in`. Ending is safe to repeat.

### The loop and its schedule

A loop the server started carries `start_job` in every report. The first such report sets the loop's schedule from **the job's own row**, never from the report, and only when that job is this system's, of kind `loop_start`, was issued, wasn't refused or `not_started`, and isn't already linked to another loop. Anything else is ignored (the loop is still recorded, with no schedule). That link is what makes "Started from schedule <name>" and marking (a result against the loop's schedule) work for a scheduled loop.

### Cancel loop

The loop page has a **Cancel loop** button for a loop that hasn't ended. It is the same route and checks as marking a loop: POST only, a same-origin form with a valid token, and an account administrator (level 1 or 2) read from the database at that moment. The audit row `loop_cancelled` is written first, in the same transaction as the update; no audit row, no change. It sets `CancelOn` and `CancelBy` once (a second press changes nothing), and there is no un-cancel. From then on the reply to the loop's next report is `cancel: true` and the loop no longer holds the PC's jobs back, even before the engine has stopped. The engine stops the loop at its next check and ends it `cancelled_server`. It is refused, with nothing changed, for a loop whose engine reported a version before 0.20.0 ("Cancel this loop at the PC"). Because a cancel reaches the PC only in the reply to a report, a PC the server can't reach doesn't hear it: the loop carries on until its deadline or until someone cancels it at the PC.

### Words on the page

The loop list, the loop page and the schedule's job row say, worked out when the page is built and never written: for a restart loop in state `restarting` that the server hasn't heard from for more than 10 minutes, before its deadline, "Waiting for someone to sign in at <PC> since <time>. Ends by itself at <deadline>."; for a loop not ended and past its deadline, "Ran out of time: nobody signed in before <deadline>."

## Local changes in this copy (Benchy)

This folder is the engine's `protocol-v2` plus the engine 0.7.0 fields that the engine's `main` doesn't carry yet (see `PIN`). They only add things and a reader ignores them when it doesn't know them:

- `hello_request.engine.capabilities`: the words `elevation_unattended` and `elevation_desktop`.
- `hello_request.engine.not_set_up_reason`: sent only when neither word is set.
- `catalogue_test.admin`: `elevated_run`, `machine_install`, `accepted_versions`, `installed`.
- `poll_request.ready_for_approval`: `{schedule_id}`.
- `poll_response.hold_detail`: `{kind, tests: [{ref, version}], fix}`. From server 0.16.1 an `acceptance_needed` one is sent on every poll while an active schedule aimed at the system is waiting for an acceptance, not only while a schedule is due (the shape is the same, and an older agent or client shows it as it always did).
- `end_request.deferred_kind`: with `status: deferred`, what the job was waiting for (`approval_declined`, `uac_declined`, `not_set_up`, `acceptance_needed`, `install_needs_setup`, `suite_changed`). Absent keeps the old meaning. The server holds that schedule on that system until the cause changes, or for 6 hours at most.
- `server_info` (a new definition, with `GET /api/v2/server` and `examples/server_info.json`): the reply described under "Who are you" above.
- `enroll_request.join_code` (and `examples/enroll_request_join.json`): a join code in place of `code`; `code` is no longer required on its own, exactly one of the two is. See "Join codes" under `enroll`.
- `GET /api/v2/suites` (account suites, a new definition `suites_response` and `examples/suites_response.json`), and the capability word `account_suites_v1` in `hello_request.engine.capabilities`.
- `suites_response`'s suites gain `loop` (Baseline mode, B10): `{v: 1, iterations, restart, settle_min, cooldown_min}` or `null`. `POST /api/v2/loops/{id}` (new definitions `loop_report_request` and `loop_report_response`, with examples): the loop's phase at each change and every minute (every 5 minutes from an engine before 0.20.0), an iteration's outcome, with its own `outcome_reason` (a code from the engine's fixed list; `reason` is only the loop's phase), and a reason code for the phase. Reasons the server doesn't know are kept as `other`, and it writes every sentence itself. A saved run's `loop` object (engine 0.19.0, beside `usage`) files the result under its loop in the same transaction; the same run again changes nothing.
- `POST /api/v2/results` (local result upload, a new definition `local_result_response`, `examples/local_result_response.json`, the two error codes `local_results_off` and `run_conflict` and the section "Local results" below). The optional result-v1 fields `runs[].machine_id`, `runs[].ran_by` and `result_entry.source` that it reads are in `result-v1.schema.json`.
- `hello_request.may_restart`, `end_request.loop`, the end statuses `loop_started` and `refused`, `loop_report_request.start_job`, the job kind `loop_start` with its `loop_start` object (and `tests` empty for that kind only: the `oneOf` in `$defs.job`), and the capability word `server_loop_start_v1` (engine 0.20.0, Benchy 0.24.0): see "A restart loop the server starts". `examples/poll_response__loop_start.json`, `examples/end_request__loop_started.json`, `examples/end_request__refused.json` and `examples/loop_report_request__server.json` are the engine's, byte for byte; `examples/hello_request.json` here carries `may_restart: false` and no more.
