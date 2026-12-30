# JSON mode (`--json`)

JSON mode is Benchy's machine-readable interface. The desktop client, the server agent and your scripts use it to
drive the engine and follow what it does. You run a command, the engine writes one JSON object per line to standard
output, and the process exits.

This page describes **protocol 1** as **Benchy engine 1.0.0** (`benchy-native`) speaks it. The classic engine
(`benchy-pts`, the one `benchy --json` starts) speaks the same protocol with fewer commands; its differences are
listed under [The classic engine](#the-classic-engine).

There is a JSON Schema for the events, `pts-core/static/json-events/v1.schema.json`. It covers the core events but is
behind the engine: the agent, loop, catalog, discovery and authoring events aren't in it, and neither are some newer
fields and error codes. Treat this page as the fuller list, and accept fields the schema doesn't name.

Contents: [Switching it on](#switching-it-on) · [The stream](#the-stream) · [`hello` and capabilities](#hello-and-capabilities) ·
[Commands](#commands) · [Running tests](#running-tests) · [Prompts and flags](#prompts-and-flags) ·
[Listings and results](#listings-and-results) · [Catalog events](#catalog-events) ·
[Agent and approval events](#agent-and-approval-events) · [Baseline mode loops](#baseline-mode-loops) ·
[Authoring events](#authoring-events) · [Engine updates](#engine-updates) · [Errors and exit codes](#errors-and-exit-codes) ·
[Common errors](#common-errors)

## Switching it on

    benchy-engine --json <command> [arguments] [flags]     # the native engine
    benchy --json <command> [arguments] [flags]            # the classic engine, Linux and macOS
    benchy.bat --json <command> [arguments] [flags]        # the classic engine, Windows

`--json` must be the first argument. `BENCHY_OUTPUT=json` in the environment does the same. `--json=1` asks for
protocol 1 by number. Asking for a number the engine doesn't speak gives `hello`, then
`error{code: unsupported_schema, detail: {requested, supported}}`, then `done`, and exit 2.

Without JSON mode the native engine only prints a usage text, except for the `test` commands, `machine-accept` and
`agent setup-elevated`, which also work at a terminal.

## The stream

- Standard output is UTF-8 JSON Lines: one event per line, ended with `\n` (tolerate `\r\n`), no BOM, nothing else.
  Standard error is free text for people. Don't parse it.
- The first line is always `hello` and the last is always `done`. A process that ends without `done` crashed.
- Nothing reads standard input unless a command says so (`--json-args -`, `catalog import --stdin`, and some of
  the `test` commands).
- Within protocol 1 changes only add things: new events, new optional fields, new reason codes. Ignore what you
  don't know.
- A closed pipe doesn't stop a run. It finishes and saves its result.

### The envelope

Every event starts with the same fields:

| Field | Meaning |
|---|---|
| `v` | Protocol major, `1`. |
| `type` | The event name. |
| `seq` | 1, 2, 3, ... within this process. A gap means you lost a line. |
| `ts` | UTC, RFC 3339 with milliseconds. |
| `run` | The run ID. Only on commands that run something, and on every event after `hello` (which announces it as `hello.run`). |

Run IDs look like `20261214T160025Z-834288`. These commands get one: `benchmark`, `install`, `machine-accept`,
`test run`, `agent run` and `loop continue`. It's what `cancel` takes.

`done` is `{status, exit_code}`. `status` is `ok`, `partial`, `error` or `cancelled`, and `exit_code` is the process's
exit code.

Structured fields don't hold engine internals. Some do hold paths on purpose (`trial_log.path`, the inventory and
authoring events), and free text such as `log.text`, `error.message` and `trial_log.tail` may mention them.

Tests and suites appear as `{"ref": "repo/name", "version": "x.y.z"}`. On the command line you write `repo/name` or
`repo/name@version`. A suite built on your server is `native:<id>@<revision>`. Options are key and value pairs: the
value is a choice key from `info`, or the typed value for a free option.

## `hello` and capabilities

`hello` comes first from every command. `benchy-engine --json hello` prints only that and `done`, so use it as the
probe:

```json
{"v":1,"type":"hello","seq":1,"ts":"2026-12-14T16:00:25.272Z","engine":{"name":"benchy-native","version":"1.0.0"},"protocol":1,"capabilities":["native_tests","no_phone_home","prompt_answers","json_args","run_lock","cancel","agent","elevated_run","catalog_v1","catalog_named_v1","local_upload","discover","join_code","all_options","component-updates","validate_buffers","account_suites_v1","baseline_loop_v1","linux_components"],"capabilities_detail":{"baseline_loop_v1":{"continue":false,"max_hours":24,"max_iterations":20,"restarts":false},"go_version":"go1.27.5-X:nodwarf5","os_detail":"linux/amd64"},"os":"linux","command":"hello","pid":4242,"run":null,"commands":["hello","system-info","list-available-tests","list-available-suites","info","benchmark","install","machine-accept","cancel","result","result.list","result.upload","agent","discover","test.new","test.validate","test.run","test.parse","test.templates","test.files.add","test.publish","test.info","test.settings","test.probe","test.wizard","catalog.pack","catalog.keys","catalog.import","catalog.refresh","catalog.status","catalog.reset","engine.update","engine.rollback","engine.keys","loop.status","loop.pause","loop.resume","loop.cancel","loop.continue","loop.server-restarts","agent.approve","agent.inventory","agent.reset"]}
{"v":1,"type":"done","seq":2,"ts":"2026-12-14T16:00:25.272Z","status":"ok","exit_code":0}
```

**Gate on what `hello` says, never on the engine's version number.** There are three ways to tell what an engine can do:

- `commands` lists the command words it implements. A two-word command is written with a dot (`loop.status`).
- `capabilities` lists optional behaviors, below.
- Some additions are just fields. Read whether the key is there.

| Capability | What it gates |
|---|---|
| `native_tests` | The engine runs native Benchy tests. |
| `no_phone_home` | The engine sends nothing to outside services on its own. |
| `json_args` | `--json-args`. |
| `run_lock` | `install` and `benchmark` refuse with `locked` while another run holds the machine. |
| `cancel` | `cancel <run>`. |
| `prompt_answers` | Listed, but see [Prompts and flags](#prompts-and-flags): the native engine does not accept `--answer`. |
| `all_options` | `benchmark --all-options`, at most 100 runs. |
| `agent` | The `agent` commands and events. |
| `elevated_run` | Tests whose run scripts need administrator rights (Windows). |
| `catalog_v1`, `catalog_named_v1` | The signed catalog, and named catalogs besides public and private. |
| `local_upload` | `result upload` and `result list`. |
| `discover`, `join_code` | `discover`, and `agent enroll --join-code`. |
| `account_suites_v1` | `list-available-suites --account-suites` and `native:` refs. |
| `component-updates` | `engine update --components`. |
| `linux_components` | Linux only: `engine update --client <version>`. |
| `validate_buffers` | `test validate` can check unsaved editor text (`--buffer`, `--buffer-text`, `--seq`). |
| `baseline_loop_v1` | The loop commands and events. `capabilities_detail.baseline_loop_v1` is `{restarts, continue, max_iterations, max_hours}`; `restarts` and `continue` are true only on Windows. |
| `server_loop_start_v1` | Windows only: `benchmark --loop --server-start`, so a server can ask the desktop client to start a loop. |

The administrator-approval features (`agent.approve`, and on Windows `agent.desktop` and `agent.setup-elevated`) are
gated on those command words, not on a capability.

## Commands

Besides `hello`, `done`, `log`, `error` and `prompt`:

| Command | Events |
|---|---|
| `hello` | none |
| `system-info` | `system_info` |
| `list-available-tests` | `test` per test, then `list_end` |
| `list-available-suites [--account-suites]` | `suite` per suite, then `list_end` |
| `info <ref>` | `test_info` or `suite_info` |
| `install <refs...> [--force] [--retries N]` | install and download events |
| `benchmark <refs...>` | install events if needed, then run events |
| `benchmark native:<id>@<rev> --loop` | [loop events](#baseline-mode-loops) around several runs |
| `machine-accept <id>@<version>` | install events (Windows machine-wide installers) |
| `cancel <run>` | none |
| `result show <id>` | `result` |
| `result show <id> --run <run> --document` | `result_document` |
| `result list [--limit N]` | `result_summary` per saved result |
| `result upload <id> [--run <run>]`, `result upload --all-pending` | `upload` per run |
| `discover` | `server_found`, `discover_note` |
| `agent ...` | [agent events](#agent-and-approval-events) |
| `loop status\|pause\|resume\|cancel\|continue\|server-restarts` | see [loops](#baseline-mode-loops) |
| `catalog ...` | [catalog events](#catalog-events) |
| `test ...` | [authoring events](#authoring-events) |
| `engine update\|rollback\|keys` | `engine_update`, `engine_keys` |

`private-repo-refresh`, `phoromatic.upload-result`, `config` and `self-update` answer
`error{code: unsupported_command}`, exit 2, in the native engine. So does any word it doesn't know.

### Arguments from standard input: `--json-args`

`--json-args -` (or `--json-args <file>`) takes more arguments as a UTF-8 JSON array of strings, at most 1 MiB. It can
go anywhere after the command, once. The strings are added after the last command-line argument and read like any
other argument, so they can't change the command. They can't contain `--json`, `--json=N` or `--json-args`.

```sh
printf '["example/steady","--defaults","--no-save"]' | benchy-engine --json benchmark --json-args -
```

Use it for free text such as result names, and always for a loop's `--label` and `--watch`, which are refused on the
command line.

## Running tests

### The order of events

```
hello
  install_plan                                   only if something needs installing
    install_start, install_progress, install_end     per test
      download_start, download_progress, download_end    per file
  run_plan
    test_start                                   per test
      trial_start, trial_log, trial_end              per counted trial
    test_result                                  one per metric
  run_end
done
```

`log` and `error` can appear anywhere. A test whose install failed gets `test_start` and `test_result` with no trials.
A [loop](#baseline-mode-loops) repeats `run_plan` to `run_end` several times in one stream.

### A complete run

```sh
benchy-engine --json benchmark example/steady --option example/steady.size=small --name run-1
```

`hello` is left out here, and only the first of three trials is shown.

```json
{"v":1,"type":"run_plan","seq":2,"ts":"2026-12-14T16:00:25.412Z","run":"20261214T160025Z-834288","result_name":"run-1","result_identifier":"2026-12-14 16:00","description":"Run on linux with the Benchy native engine.","tests":[{"test":{"ref":"example/steady","version":"1.0.0"},"options":{"size":"small"},"summary":"Size: Small","estimated_s":0}],"estimated_total_s":0}
{"v":1,"type":"test_start","seq":3,"ts":"2026-12-14T16:00:25.413Z","run":"20261214T160025Z-834288","test":{"ref":"example/steady","version":"1.0.0"},"options":{"size":"small"},"summary":"Size: Small","index":1,"total":1}
{"v":1,"type":"trial_start","seq":4,"ts":"2026-12-14T16:00:25.413Z","run":"20261214T160025Z-834288","test":{"ref":"example/steady","version":"1.0.0"},"trial":1,"of":3}
{"v":1,"type":"trial_log","seq":6,"ts":"2026-12-14T16:00:27.415Z","run":"20261214T160025Z-834288","test":{"ref":"example/steady","version":"1.0.0"},"trial":1,"path":"<data>/logs/20261214T160025Z-834288/1-example-steady/trial-1.log"}
{"v":1,"type":"trial_end","seq":7,"ts":"2026-12-14T16:00:27.415Z","run":"20261214T160025Z-834288","test":{"ref":"example/steady","version":"1.0.0"},"trial":1,"of":3,"value":101,"ok":true,"duration_s":2}
{"v":1,"type":"test_result","seq":14,"ts":"2026-12-14T16:00:31.420Z","run":"20261214T160025Z-834288","test":{"ref":"example/steady","version":"1.0.0"},"options":{"size":"small"},"summary":"Size: Small","metric":"Score","value":102,"unit":"Points","direction":"higher","std_dev_pct":0.9803921568627451,"trials":[101,102,103],"status":"ok","error":null,"source":{"tier":"local","tree_sha256":"6b468b4e9db616cdf30e67879090760f3da3074bde4eb4f5206bfcf10985c7db"}}
{"v":1,"type":"run_end","seq":15,"ts":"2026-12-14T16:00:31.420Z","run":"20261214T160025Z-834288","status":"ok","result":{"id":"run-1","title":"run-1"},"completed":1,"failed":0,"cancelled":0,"duration_s":6,"install_reused":true}
{"v":1,"type":"done","seq":16,"ts":"2026-12-14T16:00:31.420Z","run":"20261214T160025Z-834288","status":"ok","exit_code":0}
```

The examples on this page are real engine output from a Linux container, with made-up test names. Paths, the server
address, the boot ID and process IDs are replaced.

(`<data>` stands for the engine's data folder: `BENCHY_ENGINE_HOME` if set, otherwise
`~/.local/share/benchy-engine` or `%LOCALAPPDATA%\benchy-engine`.)

### Install events

| Event | Fields |
|---|---|
| `install_plan` | `tests[]`, `download_total_mb`, `disk_total_mb`, `cached_mb` |
| `install_start` | `test`, `index`, `total` |
| `install_progress` | `test`, `message`, `pct` (may be null) |
| `install_end` | `test`, `status` (`ok`, `failed`, `already_installed`), `error` (`{code, message, detail?}` or null), `duration_s` |
| `download_start` | `test`, `item`, `size` (bytes), `source` (`cache`, `mirror`, `upstream`) |
| `download_progress` | `test`, `item`, `size`, `bytes`, `pct`; at most every 250 ms, and once at 100% |
| `download_end` | `test`, `item`, `size`, `source`, `status` (`ok`, `failed`), `verified` (null if the transfer never finished) |

`install_output` `{test, text}` is added with `--json-verbose`. `BENCHY_MIRRORS` (a `;`-separated list) names download
mirrors to try before the upstream address.

### Run events

| Event | Fields |
|---|---|
| `run_plan` | `result_name` (null with `--no-save`), `result_identifier`, `description`, `tests[{test, options, summary, estimated_s}]`, `estimated_total_s`. An estimate of 0 means the test gives none. |
| `test_start` | `test`, `options`, `summary`, `index`, `total` |
| `trial_start` | `test`, `trial` (from 1), `of` |
| `trial_log` | `test`, `trial`, `path`, `tail?`, `limit?` |
| `trial_end` | `test`, `trial`, `of`, `value` (null if the trial failed), `ok`, `duration_s` |
| `test_result` | below |
| `run_end` | `status` (`ok`, `partial`, `failed`, `cancelled`), `result` (`{id, title}` or null), `completed`, `failed`, `cancelled`, `duration_s`, `install_reused` |

Warm-up runs have no trial events. `trial_end.value` is the test's first metric. `test_output` `{test, text}` is added
with `--json-verbose`.

**`trial_log`** says where the trial's full output was saved on that machine, so the path is for a person there, not
something to open from another computer. A failed trial also carries `tail`: the end of the output, at most 40 lines
and 4 KiB. It's raw script output and may contain machine details. `limit` (`output`, `tasks` or `memory`) is set when
a runaway limit stopped the script.

**`test_result`** is one per metric:

| Field | Meaning |
|---|---|
| `test`, `options`, `summary`, `metric` | What was measured. |
| `value` | Mean of the good trials, or null. |
| `unit`, `direction` | `direction` is `higher` or `lower`. |
| `std_dev_pct` | Spread as a percentage, or null. |
| `trials` | The values of the good trials only. |
| `status` | `ok`, `failed`, `skipped` or `cancelled`. |
| `error` | `{code, message, detail?}` or null. |
| `info` | Optional string map of context the test printed, plus `usage.*` averages when measured. |
| `source` | `{tier, tree_sha256?}`: `public`, `private`, `builtin` or `local`. Absent when the test never ran. |

A test with at least one good trial is `ok`, even if other trials failed. Compare `trials.length` with `trial_start.of`
if that matters to you:

```json
{"v":1,"type":"trial_log","seq":9,"ts":"2026-12-14T16:00:37.503Z","run":"20261214T160037Z-cebd04","test":{"ref":"example/flaky","version":"1.0.0"},"trial":2,"path":"<data>/logs/20261214T160037Z-cebd04/1-example-flaky/trial-2.log","tail":"could not open the data file"}
{"v":1,"type":"trial_end","seq":10,"ts":"2026-12-14T16:00:37.503Z","run":"20261214T160037Z-cebd04","test":{"ref":"example/flaky","version":"1.0.0"},"trial":2,"of":2,"value":null,"ok":false,"duration_s":0}
{"v":1,"type":"test_result","seq":11,"ts":"2026-12-14T16:00:37.503Z","run":"20261214T160037Z-cebd04","test":{"ref":"example/flaky","version":"1.0.0"},"options":{},"summary":"","metric":"Score","value":55,"unit":"Points","direction":"higher","std_dev_pct":0,"trials":[55],"status":"ok","error":null,"source":{"tier":"local","tree_sha256":"abd70aa6e7af6879917ed16b02e9a365568514da95493f40b5d267000abdfad8"}}
```

A trial that times out or passes a limit ends the remaining
trials of that test.

### How a run ends

| Outcome | `run_end.status` | Exit |
|---|---|---|
| Every test `ok` | `ok` | 0 |
| Some `ok`, some failed or skipped | `partial` | 5 |
| None `ok` | `failed`, then a fatal `error{run_failed}` | 1 |
| Cancelled | `cancelled` | 4 |

`run_end.failed` counts skipped tests too. A test that lacks something it needs is `skipped`, and the error says what:

```json
{"code":"dependency_missing","message":"example/needs@1.0.0 needs the command no-such-tool (Install no-such-tool and make sure it is on PATH)","detail":{"missing":[{"what":"the command no-such-tool","fix":"Install no-such-tool and make sure it is on PATH"}],"test":{"ref":"example/needs","version":"1.0.0"}}}
```

### Cancel and lock

`cancel <run>` asks a running command to stop and returns at once. An unknown or finished run is
`error{not_found, detail: {run}}`, exit 1. Ctrl+C (SIGINT) and SIGTERM do the same on Linux. On Windows use `cancel`.

The script's process tree is killed. The open trial gets **no `trial_end`** (it may get a `trial_log`), the current test
gets `test_result{status: cancelled}`, tests not started get nothing, and finished tests stay saved. A cancel during
installing has no `run_end`; it ends with `error{cancelled}`.

Only one run at a time holds the machine. A second one gets this before anything else and exits 1:

```json
{"v":1,"type":"error","seq":2,"ts":"2026-12-14T16:00:41.970Z","run":"20261214T160041Z-74b050","code":"locked","message":"Another Benchy run is in progress on this machine.","fatal":true,"detail":{"command":"benchmark","engine":"benchy-native","pid":4242,"run":"20261214T160040Z-037f9e"}}
```

Any of the `detail` values may be null. While a loop is open, `detail.loop_open` is true.

## Prompts and flags

The engine never waits for an answer in JSON mode. If it needs one that wasn't given, it sends a `prompt` event with
`answer_source: "refused"`, then `error{code: prompt_required}`, and exits 3. Get what you need up front from `info`.

`prompt` is `{id, kind, question, options, default, answer, answer_source}`; `kind` is `menu`, `text`, `number` or
`bool`.

```json
{"v":1,"type":"prompt","seq":2,"ts":"2026-12-14T16:00:31.432Z","run":"20261214T160031Z-57918b","id":"TEST_OPTION:example/steady.size","kind":"menu","question":"example/steady: Size","options":[{"key":"small","label":"Small"},{"key":"large","label":"Large"}],"default":"small","answer":null,"answer_source":"refused"}
```

The error's `detail` has `id`, `question` and `missing[]`, which lists every missing option with its test.

| Prompt ID | `benchmark` flag (native engine) | When not given |
|---|---|---|
| `TEST_OPTION:<ref>.<key>` | `--option <ref>.<key>=<value>` (repeat for each option), `--defaults`, `--all-options` | refused |
| `SAVE_NAME` | `--name <name>`, or `--no-save` | refused |
| `TEST_IDENTIFIER` (no prompt event) | `--identifier <text>` | date and time |
| `TEST_DESCRIPTION` (no prompt event) | `--description <text>` | generated |
| `MACHINE_INSTALL:<id>` | `--accept-machine-install <digest>` | that test fails with `license_required` |
| `ELEVATED_RUN:<id>` | `--accept-elevation <digest>` | that test fails with `license_required` |

The digests come from `test_info.admin.digest`. `--no-install`, `--no-machine-install` and `--no-elevation` say not to
do those things. `--measure <list>` and `--watch <program>` record usage readings (Windows only; elsewhere you get a
`log` notice and the tests run without them).

The native engine answers `--answer`, `--accept-license`, `--accept-licenses`, `--skip-missing-dependencies` and
`--force-append` on `benchmark` with `usage`, "Unknown option". (`install` accepts and ignores the two license flags.)
Appending to a saved result with the same name doesn't ask about hardware differences.

## Listings and results

**`test`** (one per test in a list) and **`test_info`**:

| Field | Meaning |
|---|---|
| `test`, `repo`, `title`, `description`, `category` | Identity. |
| `tags` | Array of tag keys, `[]` if none. At most six, lower-case words joined by hyphens. Group by these rather than `category`. |
| `os`, `license`, `status` | Platforms and manifest text. |
| `installed`, `installed_version` | On this machine. |
| `download_size_mb`, `disk_size_mb`, `estimated_run_s`, `option_count` | May be null. |
| `lineage` | `[{ref, version, parity}]`: tests this one replaces. |
| `catalog` | `{tier, versions[], withdrawn[{version, reason}], license_class}`, or null for a local test. |
| `tree_sha256` | Local tests only. |
| `admin` | Windows, and only for tests that need administrator rights: `{machine_install, elevated_run, product, accepted, denied, installed}`. `test_info` adds `scopes`, `message`, `digest`, `signer`, `sha256`. |

`test_info` adds `options[{key, label, help, kind, choices[{key, label, help}], default}]`, `dependencies[]` and
`downloads {count, size_mb, cached_mb}`.

```json
{"v":1,"type":"test_info","seq":2,"ts":"2026-12-14T16:00:25.343Z","test":{"ref":"example/steady","version":"1.0.0"},"repo":"example","title":"Example steady","description":"Prints a fixed score. Used for documentation examples.","category":"cpu","tags":[],"os":["linux","windows"],"license":null,"status":null,"installed":false,"installed_version":null,"download_size_mb":0,"disk_size_mb":null,"estimated_run_s":null,"option_count":1,"lineage":[],"catalog":null,"tree_sha256":"6b468b4e9db616cdf30e67879090760f3da3074bde4eb4f5206bfcf10985c7db","options":[{"key":"size","label":"Size","help":null,"kind":"choice","choices":[{"key":"small","label":"Small","help":null},{"key":"large","label":"Large","help":null}],"default":"small"}],"dependencies":[],"downloads":{"count":0,"size_mb":0,"cached_mb":0}}
```

**`suite`** is `{suite, repo, title, description, tests[]}`; **`suite_info`** adds `contained[{test, options, summary}]`.
A suite built on the server has `suite.ref` `native:<id>`, its revision as `suite.version`, `repo` `server`, and
`account_suite {needs_admin, elevated_run, blocked, loop?}`. `blocked` says why it can't run here. `loop` is present
when the suite has Baseline mode on: `{v, iterations, restart, settle_min, cooldown_min}`.

```json
{"v":1,"type":"suite","seq":3,"ts":"2026-12-14T16:01:02.396Z","suite":{"ref":"native:3","version":"2"},"repo":"server","title":"Before and after","description":null,"tests":[{"ref":"example/steady","version":"1.0.0"}],"account_suite":{"needs_admin":false,"elevated_run":false,"blocked":null,"loop":{"v":1,"iterations":2,"restart":false,"settle_min":10,"cooldown_min":1}}}
```

**`list_end`** is `{kind: tests|suites, count}`.

**`system_info`** is `{summary {hardware, software}, cpu {model, cores, threads}, gpu[{model, device_id}],
motherboard {model}, memory {total_mb}, storage[{model}], os {name, version, kernel}}`. Unknown values are null.

**`result`** is `{id, title, identifier, system, tests[]}` for the latest run of a saved result; `tests` entries look
like `test_result`. **`result_document`** is `{document}`, the saved result with just the run you asked for.

**`result_summary`** is `{id, title, runs[]}`, newest result first (200 by default). Each run is `{run, identifier,
started, ended, ok, failed, cancelled, ran_by, upload}`. `upload` is null or `{state, server, url, upload_id, at,
reason, origin}` with `state` `sent`, `rejected`, `queued` or `waiting_server`.

**`upload`** is `{target: "phoromatic", server, result, status, url, run_id, upload_id, duplicate, reason}` with
`status` `ok`, `queued` or `failed`. A failed run makes the command end `partial`, exit 5. A machine that isn't paired
gets `permission` with `detail.reason: not_enrolled`.

**`server_found`** (from `discover`) is `{source, name, address, dial_name, addresses[], port, tls_mode, ca_sha256,
version, protocol[], join_codes, probe, unverified}`. `unverified` is always true: nothing here has been checked yet.
**`discover_note`** is `{kind, interface?, detail?}`, for example `mdns_unavailable`, `no_search_domain`,
`bad_address` or `too_many`.

## Catalog events

| Command | Event |
|---|---|
| `catalog status` | `catalog_status {tiers[], retired_below, state_corrupt, account_suites}` |
| `catalog refresh` | `catalog_refresh {changed[], problems, suites_changed}` |
| `catalog import <bundle>`, `catalog import --stdin` | `catalog_import {tier, generation, sequence, unchanged, recovery, restored, packs}` |
| `catalog pack <dir> <out.zip>` | `diagnostic`s, then `catalog_pack {id, version, out, pack_sha256, pack_size, tree_sha256, omitted[]}` |
| `catalog keys` | `catalog_keys {keys[{key_id, generation}], denied_key_ids[], floor}` |
| `catalog reset --yes` | a `log` only |

Each tier is `{tier, generation, sequence, issued, tests, suites, revoked, checked_at, server, title, free_only}`. A
catalog the server announces but this machine never accepted has null `generation`, `sequence` and `issued`.
`account_suites` is `{count, sha256}` or null. `free_only` is true only for `public`; don't treat any other catalog as
free, read each test's `license_class`.

A catalog or pack that fails verification is `catalog_refused` with a stable `detail.reason`. A damaged state file is
`catalog_state_corrupt`; built-in tests still list.

## Agent and approval events

The agent is how a machine takes jobs from a Benchy server.

| Command | Event |
|---|---|
| `agent enroll <pairing>`, `agent enroll <https url> --code <code>`, `--join-code <code>` | `agent_enrolled` |
| `agent status` | `agent_state` |
| `agent run` | `agent_state` on each change, `agent_job` around each job |
| `agent forget` | none |
| `agent inventory` | `inventory_item` per item, then `inventory` |
| `agent reset --keep user\|unattended`, `agent reset --all` | `reset_step`, then `reset_done` |
| `agent accept` | approves tests for scheduled runs (Windows, needs administrator approval) |
| `agent approve <job>`, `--decline <job>`, `--ready <schedule>` | `agent_approval` |
| `agent desktop-client --pid <pid>` | `agent_desktop_client {nonce}` (Windows) |
| `agent setup-elevated` | `agent_setup` (Windows) |
| `agent loop-start --refuse <job> --reason <code>` | none |

**`agent_enrolled`** is `{server, account {id, name}, system {id, title}, policy, moved_aside}`. The token is never in
an event.

```json
{"v":1,"type":"agent_enrolled","seq":3,"ts":"2026-12-14T16:01:02.360Z","server":"https://benchy.example","account":{"id":"1","name":"Home"},"system":{"id":"7","title":"example-pc"},"policy":"native","moved_aside":0}
```

**`agent_state`** always has every one of these keys, `null` or `[]` when they don't apply:

| Key | Value |
|---|---|
| `state` | `connecting`, `idle`, `busy`, `held`, `running`, `uploading`, `retrying`, `awaiting_approval`, `stopping`, `stopped` |
| `server`, `system {id, title}` | Where it's paired. |
| `job {id, title}`, `child_run`, `progress {test, index, of}` | The job in hand. `child_run` is the run ID of its `benchmark`. |
| `reason`, `retry_in_s` | Why it is held, retrying or stopped. |
| `agent_run` | The agent's own run ID, for `cancel`. |
| `stopped_at` | From `agent status` when no agent is running. |
| `mode` | `desktop` or `unattended`. |
| `elevation`, `awaiting_approval`, `deferred`, `hold`, `protected_engine` | Administrator-approval state, below. |
| `loop_start` | `{job_id, schedule_id, suite_id, revision, expires}` while a server's loop start is offered to the desktop client. |
| `paired_at`, `identities[]`, `conflict`, `unattended` | Pairing details. An identity is `{where, server, system_title, paired_at, account}`; `conflict` is `paired_twice` or null. |

**`agent_job`** is `{phase, job {id, title, tests[{ref, options}]}, child_run, status, reason, upload {id, url}}`.
`phase` is `start` or `end`; the last three are null at start. `status` at end is `ok`, `partial`, `failed`,
`cancelled` or `deferred`. A result that uploads later sends a second `end` with `tests: []`.

The job's own benchmark events go to the server, not to the agent's output. Here is one job, with the state events cut down to
the keys that change:

```json
{"v":1,"type":"agent_state","seq":4,"ts":"2026-12-14T16:01:12.099Z","run":"20261214T160102Z-2a54f7","state":"running","job":{"id":41,"title":"nightly-check"},"child_run":null,"progress":null}
{"v":1,"type":"agent_job","seq":5,"ts":"2026-12-14T16:01:12.099Z","run":"20261214T160102Z-2a54f7","phase":"start","job":{"id":41,"title":"nightly-check","tests":[{"ref":"example/steady","options":{"size":"small"}}]},"child_run":null,"status":null,"reason":null,"upload":null}
{"v":1,"type":"agent_state","seq":7,"ts":"2026-12-14T16:01:14.104Z","run":"20261214T160102Z-2a54f7","state":"running","job":{"id":41,"title":"nightly-check"},"child_run":"20261214T160112Z-f6f94b","progress":{"test":"example/steady","index":1,"of":1}}
{"v":1,"type":"agent_job","seq":8,"ts":"2026-12-14T16:01:18.138Z","run":"20261214T160102Z-2a54f7","phase":"end","job":{"id":41,"title":"nightly-check","tests":[{"ref":"example/steady","options":{"size":"small"}}]},"child_run":"20261214T160112Z-f6f94b","status":"ok","reason":null,"upload":{"id":1,"url":"/home.php?result/1"}}
```

`upload.url` is whatever the server sent back.

### Approval (Windows)

Some jobs need a person to approve administrator rights. These fields and events are Windows only and were not run for
this page.

- `elevation` is `{state, reason, detail?}`: `state` is `unattended`, `desktop` or `not_set_up`.
- `awaiting_approval` is `{job_id, schedule_id, pid, deadline, tests[{ref, version, title, trials}], message,
  prompts}`. The wait is 30 minutes. `prompts` is `["install"]`, `["run"]` or both.
- `deferred` is `[{schedule_id, kind, tests[]}]`, at most 8.
- `hold` is `{kind, tests[], fix}`. For `acceptance_needed`, tests may carry `digest`, `scopes` and `message`.
- `agent_approval` is `{action, job_id, schedule_id}` with `action` `approve`, `decline` or `ready`. Approving a job
  that isn't waiting is `not_found` with `detail {reason: "not_waiting", job_id}`.
- `agent_setup` is `{action, step, message, state?}`; only the `done` step has `state`.

### Inventory and reset

`inventory_item` is `{id, scope, kind, paths[], present, bytes, count, account, removed_by[], keep}`, followed by
`inventory {machine, conflict}`. `reset_step` is `{step, id, scope, status, paths[], reason}` with `status` `done`,
`skipped`, `queued` or `failed`. `reset_done` is `{removed[], left[{path, reason, queued}], conflict, stopped}`.

## Baseline mode loops

A loop runs a suite built on the server several times, with waits between, and sends each iteration's result. Turn it on
with `benchmark native:<id>@<revision> --loop`. A suite that restarts the PC between iterations works on Windows only.

Loop flags: `--side without|with`, `--label <text>`, `--name <base>` (not with restarts), `--measure`, `--watch`,
`--return-to <desktop app>` (with restarts), `--server-start <job>` (the desktop client only). No other `benchmark` flag
is accepted. `--label` and `--watch` must come through `--json-args`, and no event ever carries them.

### Commands

| Command | What it does |
|---|---|
| `loop status [native:<id>@<rev>]` | `loop_status`: is a loop open, and could this one start? It also closes out a loop whose engine died. |
| `loop pause`, `loop resume`, `loop cancel` | Signal the open loop. No events. No loop open: `not_found`, `detail.reason: no_loop`. |
| `loop continue --return-to <app>` | After a restart, take up the open loop. Emits the loop's stream. |
| `loop server-restarts on\|off` | Allow a server to start loops that restart this PC. Only at the PC's own screen. |

**`loop_status`** is `{open, damaged, check {blocks, notes, unchecked}, loop, server_restarts, boot}`. `loop` is null
or `{id, kind, phase, iteration, planned, counted, left_out, failed, started, deadline, restarts_done?, restarts_max?,
reason?, until?, side?}`. `boot` is null or `{id, at, tick_s, new, ran_since, fresh}`.

```json
{"v":1,"type":"loop_status","seq":2,"ts":"2026-12-14T16:01:31.462Z","boot":{"at":"2026-12-14T13:38:00.000Z","fresh":false,"id":"0123456789abcdef0123456789abcdef","new":false,"ran_since":true,"tick_s":8610},"check":{"blocks":["loop_open"],"notes":["no_recent_restart"],"unchecked":["other_signed_in","lock_policy","power_mode"]},"damaged":false,"loop":{"counted":0,"deadline":"2026-12-15T16:01:27Z","failed":0,"id":"20261214T160127Z-851c67","iteration":1,"kind":"session","left_out":0,"phase":"running","planned":2,"started":"2026-12-14T16:01:27Z"},"open":true,"server_restarts":false}
```

`blocks` stop a start: `on_battery`, `other_signed_in`, `loop_open`, `restart_pending`, `too_long`, `remote_session`.
`notes` don't: `low_disk`, `not_paired`, `lock_policy`, `not_best_performance`, `no_recent_restart`,
`ran_since_restart`, `file_renames_pending`. `unchecked` lists what couldn't be read on this system.

### Events

| Event | Fields |
|---|---|
| `loop_start` | `loop`, `kind` (`session` or `restart`), `planned`, `deadline`, `settle_min`, `cooldown_min`, `fresh`, `boot {id, at}`, `side?`. From `loop continue`: `continued: true`, `iteration`, `restarts_done`, `restarts_max` instead of the settle, cooldown and boot fields. |
| `loop_state` | `loop`, `phase`, `iteration`, `reason?`, `until?`, `entries?`, `others_signed_in?` |
| `loop_iteration` | `loop`, `iteration` (0 is a restart loop's practice run), `attempt`, `outcome`, `reason?`, `run_id?`, `result?`, `test?`, `upload?` |
| `loop_end` | `loop`, `status`, `planned`, `counted`, `left_out`, `failed`, `reason?` |

Inside a loop's stream:

- `run_plan` to `run_end` appears once per iteration, all with the loop process's `run`. An iteration's own run ID is
  `loop_iteration.run_id`, and its trial logs are filed under that ID.
- Each iteration saves its own result, named `loop-<loop id>-i<n>` (or `<--name>-i<n>`).
- An `error` from a failed iteration has `fatal: false`. The stream still ends with one `done`.
- `loop_iteration.outcome` is `counted`, `practice`, `failed` or `left_out`. `upload` is `sent`, `queued` or `skipped`.
  A left-out attempt may be retried with a higher `attempt`.
- `loop_end.status` is `finished`, `stopped` or `cancelled`. After it comes one last `loop_state` with phase `ended`.
- When the engine restarts the PC there is **no `loop_end`**: the process ends `ok` with the loop still open.

`loop_state.phase` is `checking`, `settling`, `running`, `cooling`, `sending`, `countdown`, `restarting`, `paused` or
`ended`. `reason` codes:

| Where | Codes |
|---|---|
| `settling` | `settle_boot`, `settle_update`, `settle_wake`, `settle_signin` |
| `cooling` | `cooldown` |
| `countdown` | `activity` (someone used the PC, so the countdown waits) |
| `paused` | `pause_requested`, `locked`, `watch_not_running`, `watch_running` (both with `entries`, the watch list positions), `restart_stopped`, `restart_refused`, `other_signed_in`, `others_signed_in`, `server_restarts_off`, `agent_too_old`, `pc_lock_admin`, `pc_lock_failed` |
| iteration | `cancelled`, `locked`, `wake_during_test`, `wake_unreadable`, `test_failed`, `restart_during_test` |
| end | `cancelled`, `cancelled_server`, `install_failed`, `two_failed`, `deadline`, `unlock_timeout`, `wake_unreadable`, `practice_failed`, `engine_changed`, `suite_changed`, `restart_refused`, `restart_limit`, `engine_stopped`, `state_unwritable` |

| Loop result | Exit |
|---|---|
| Every planned iteration counted | 0 |
| Some counted | 5 |
| None counted | 1, with `error{run_failed or install_failed, detail.reason}` |
| Cancelled | 4 |

A loop with no restarts, two iterations, paused during the cooldown and resumed (the runs' own events left out):

```json
{"v":1,"type":"loop_start","seq":2,"ts":"2026-12-14T16:01:27.466Z","run":"20261214T160127Z-d508e7","boot":{"at":"2026-12-14T13:38:00.000Z","id":"0123456789abcdef0123456789abcdef"},"cooldown_min":1,"deadline":"2026-12-15T16:01:27.460Z","fresh":false,"kind":"session","loop":"20261214T160127Z-851c67","planned":2,"settle_min":10}
{"v":1,"type":"loop_state","seq":3,"ts":"2026-12-14T16:01:27.466Z","run":"20261214T160127Z-d508e7","iteration":0,"loop":"20261214T160127Z-851c67","phase":"checking"}
{"v":1,"type":"loop_state","seq":7,"ts":"2026-12-14T16:01:27.472Z","run":"20261214T160127Z-d508e7","iteration":1,"loop":"20261214T160127Z-851c67","phase":"running"}
{"v":1,"type":"loop_state","seq":22,"ts":"2026-12-14T16:01:33.499Z","run":"20261214T160127Z-d508e7","iteration":1,"loop":"20261214T160127Z-851c67","phase":"sending"}
{"v":1,"type":"loop_iteration","seq":23,"ts":"2026-12-14T16:01:33.502Z","run":"20261214T160127Z-d508e7","attempt":1,"iteration":1,"loop":"20261214T160127Z-851c67","outcome":"counted","result":"loop-20261214T160127Z-851c67-i1","run_id":"20261214T160127Z-11e862","upload":"sent"}
{"v":1,"type":"loop_state","seq":24,"ts":"2026-12-14T16:01:33.512Z","run":"20261214T160127Z-d508e7","iteration":2,"loop":"20261214T160127Z-851c67","phase":"cooling","reason":"cooldown","until":"2026-12-14T16:02:33.502Z"}
{"v":1,"type":"loop_state","seq":25,"ts":"2026-12-14T16:01:33.519Z","run":"20261214T160127Z-d508e7","iteration":2,"loop":"20261214T160127Z-851c67","phase":"paused","reason":"pause_requested"}
{"v":1,"type":"loop_state","seq":26,"ts":"2026-12-14T16:01:45.533Z","run":"20261214T160127Z-d508e7","iteration":2,"loop":"20261214T160127Z-851c67","phase":"cooling","reason":"cooldown","until":"2026-12-14T16:02:33.502Z"}
{"v":1,"type":"loop_state","seq":27,"ts":"2026-12-14T16:02:33.510Z","run":"20261214T160127Z-d508e7","iteration":2,"loop":"20261214T160127Z-851c67","phase":"running"}
{"v":1,"type":"loop_end","seq":44,"ts":"2026-12-14T16:02:39.555Z","run":"20261214T160127Z-d508e7","counted":2,"failed":0,"left_out":0,"loop":"20261214T160127Z-851c67","planned":2,"status":"finished"}
{"v":1,"type":"loop_state","seq":45,"ts":"2026-12-14T16:02:39.555Z","run":"20261214T160127Z-d508e7","iteration":2,"loop":"20261214T160127Z-851c67","phase":"ended"}
{"v":1,"type":"done","seq":46,"ts":"2026-12-14T16:02:39.555Z","run":"20261214T160127Z-d508e7","status":"ok","exit_code":0}
```

Restart loops (`countdown`, `restarting`, `continued`) are described from the engine's code. They need Windows and were
not run for this page.

### Why a start is refused

The error is `usage` unless noted, with `detail.reason`: `needs_built_suite`, `bad_side`, `bad_label`, `bad_measure`,
`bad_watch`, `secrets_on_command_line`, `loop_off`, `loop_settings_invalid`, `suite_blocked`, `start_blocked` (with
`blocks` and `notes`), `restarts_not_available`, `restarts_need_windows`, `needs_client`, `client_path_invalid`,
`name_not_supported`, `agent_too_old`, `pc_lock_admin`; `suite_changed` and `suite_gone` (`not_found`); `from_agent`
(`permission`, a server job can't start a loop directly). Server-started loops add `not_offered` (`not_found`),
`not_restart_suite`, `server_restarts_off`, `too_soon`, `busy`, `others_signed_in` and `needs_desktop_agent`.

### What the server is told

A paired engine also reports the loop to its server with `POST /api/v2/loops/<loop id>`, at each phase change and every
minute while the loop's process is alive. The body is `{v: 1, kind, planned, phase, suite {id, revision, tests_sha256}}`
with, when known, `reason`, `iteration`, `outcome`, `outcome_reason`, `run`, `started`, `deadline`, `side`, `label`,
`engine` and `start_job`. The reply `{cancel: true}` stops the loop. A failed report never holds the loop up.

## Authoring events

The `test` commands are for writing tests. They also work at a terminal without `--json`.

| Command | Events |
|---|---|
| `test templates` | `templates {schema, templates[], categories[]}` |
| `test new <dir>` | `scaffold {dir, files[], id?, template?, notes?}` |
| `test wizard` | `host`, `steam_app`, `capture_tool`, `wizard_state` |
| `test validate <dir>` | `diagnostic` per finding, then `validate_end {profile, errors, warnings, hints, request_seq?}` |
| `test run <dir>` | the validation events, the usual install and run events, `parse_trace` per trial, then `tryrun_verdict` |
| `test parse <dir>` | `parse_trace` per trial of the last `test run` |
| `test files add <dir> <url>` | download events, `file_added` |
| `test publish <dir> --local` or `--to <folder>` | `diagnostic`s, `publish_preview`, `published {target, id, version, dir, files}` |
| `test info <dir>` | `host`, `test_options`, `publish_preview` |
| `test probe --steam` or `--capture` | `steam_app` or `capture_tool` |
| `test settings ...` | `settings_captured`, `log` |

**`diagnostic`** is `{severity, code, message, file, line, column, end_column, key, action, display_code?}`; match on
`code`.

```json
{"v":1,"type":"diagnostic","seq":5,"ts":"2026-12-14T16:03:25.805Z","severity":"error","code":"run_script_missing","message":"the test lists windows but there is no run.ps1","file":"benchy-test.toml","line":1,"column":1,"key":"platforms","end_column":1,"action":null,"display_code":"run_script_missing"}
```

**`parse_trace`** is `{trial, warmup, entries[], missing[], undeclared[], missing_prereqs[], info, notes[]}`. An entry is
`{source, metric, unit?, rule, line_no, line, captured, value, matched, closest_line_no, closest_line, suggestion?}`.
**`tryrun_verdict`** is `{status, message, trial, metric, missed?, log?}` with `status` `steady`, `noisy`, `failed` or
`stopped`. It is left out after a single good trial. In `test run`, `test_result` also has `cv_pct` and
`target_cv_pct`.

## Engine updates

The engine can replace itself with a newer build held by the server it is paired with. There's no URL or file argument,
and the engine checks the publisher's signature itself.

- `engine update --check`, `engine update --apply` and `engine rollback [--allow-revoked]` each send one
  **`engine_update`** `{status, current, available, current_revoked, applied, from?, to?, restart_requested,
  rolled_back_from?}`. `status` is `up_to_date`, `available` or `no_index`. `available` is `{version, notes, size,
  sequence}` or null.
- With `--components` (capability `component-updates`), the event also lists `components[{name, from?, to, notes,
  needs_admin, busy}]`. After an apply that staged any, it carries `applier_required` and `plan` (Windows) or
  `linux_apply {program, arguments}` (Linux), which the desktop client runs.
- **`engine_keys`** `{keys[], denied_key_ids[], test_keys}` lists trusted key IDs, never key material.
- `engine update --reset-state --yes` clears the engine's memory of retired keys and withdrawn versions.

A refusal is `engine_update_refused` and nothing changed. `detail.reason` is one of `bad_index`, `rollback`,
`same_pair_differs`, `downgrade`, `revoked_version`, `below_floor`, `no_artifact`, `protocol_mismatch`,
`same_version_differs`, `bad_download`, `bad_archive`, `smoke_failed`, `path_not_writable`, `protected_engine`,
`no_previous_engine`, `rolled_back`, `running_as_previous`, `install_broken`, or a signature reason (`bad_signature`,
`unknown_key`, `denied_key`, `retired_key`, `bad_envelope`, `limit`). Only `engine keys` was run against a real state
for this page; applying an update needs a paired server with signed builds.

## Errors and exit codes

**`error`** is `{code, message, fatal, detail?, request_seq?}`. A fatal error is followed by `done`. Branch on `code`
and `detail.reason`, not on `message`.

**`log`** is `{level, text, source}`; `level` is `info`, `notice`, `warning` or `error`.

Codes: `usage`, `unsupported_command`, `unsupported_schema`, `not_found`, `prompt_required`, `license_required`,
`dependency_missing`, `network`, `download_failed`, `install_failed`, `run_failed`, `permission`, `cancelled`, `locked`,
`server`, `internal`, `partial` (`agent reset` left something behind), `catalog_refused`, `catalog_state_corrupt`,
`engine_update_refused`, `engine_update_state_corrupt`.

| Exit | Meaning |
|---|---|
| 0 | ok |
| 1 | error |
| 2 | usage, unsupported command or protocol |
| 3 | a prompt needed an answer |
| 4 | cancelled |
| 5 | partial: some succeeded, some failed or were skipped |
| 6 | `agent run` only: it stopped to restart on a new engine after an update or rollback, and systemd started it (Linux, engine 1.0.0) |

`agent run` ends 4 when cancelled and 1 on a fatal error (revoked token, not enrolled, already running). It never ends 5. After an engine update or rollback it finishes its job and ends `done` with status `ok`: exit 6 when systemd started it, so a unit with `Restart=on-failure` starts it again, and exit 0 otherwise (always 0 on Windows).

A `network` error for a certificate that doesn't verify carries `detail.tls` (`verify_failed`, `hostname_mismatch` or
`expired`). Nothing is sent in that case, and there is no fallback to HTTP.

## Common errors

| You see | Why | Fix |
|---|---|---|
| `usage`, "The command must come right after --json" | A flag sits where the command goes. | `--json <command> ...` |
| `usage`, "Unknown option --x." | The native engine doesn't take that flag on that command. | See [Prompts and flags](#prompts-and-flags). |
| `prompt_required` | A test option or result name is missing. | `--defaults` or `--option`; `--name` or `--no-save`. |
| `locked` | Another run or an open loop holds the machine. | Wait, or `cancel <run>` / `loop cancel`. |
| `permission`, `not_enrolled` | The machine isn't paired. | `agent enroll`. |
| `not_found`, "No test or suite called ..." | Wrong ref, or the catalog isn't there yet. | `list-available-tests`; `catalog refresh`. |
| `dependency_missing` | Something the test needs isn't installed. | `detail.missing[].fix`. |
| `run_failed` | No test produced a result. | Read the log named in the message, or `trial_log.tail`. |

## The classic engine

`benchy --json` is the classic engine (`engine.name` `benchy-pts`; its version is Benchy's). It speaks protocol 1 with
the same envelope, run events and exit codes, and these differences:

- Commands: `hello`, `system-info`, `list-available-tests`, `list-available-suites`, `info`, `install`, `benchmark`,
  `cancel`, `result show`, `private-repo-refresh`, `phoromatic.upload-result [server] <id>`, and on Windows
  `setup cygwin`. No agent, loop, catalog, `test` or `engine` commands.
- Capabilities: `cancel`, `prompt_answers`, `private_repo`, `json_args`, `run_lock`, and `no_phone_home` when on.
  `capabilities_detail` has `php_version` and `os_detail`.
- `--answer <ID>=<value>`, `--accept-license(s)`, `--skip-missing-dependencies` and `--force-append` are its flags for
  the prompts the native engine doesn't have (`INSTALL_AGREEMENT`, `MISSING_DEPENDENCIES`, `HW_MISMATCH`,
  `SW_MISMATCH`).
- `trial_end`, `run_end` and `test_result` don't carry the newer fields (`duration_s`, `install_reused`, `source`), and
  there is no `trial_log`.
- Extra events: `repo_refresh {repo, status, items, generated, cached}`, `setup {component, phase, status}`, and an
  `upload` with `message` in place of the native fields.
- On Windows, `hello.setup_needed` is `["cygwin"]` when Cygwin is missing; run `setup cygwin`.
- Only `benchmark`, `install` and `setup` ever install anything.

Only `hello`, `private-repo-refresh` and `phoromatic.upload-result` of this engine were run again for this page.
