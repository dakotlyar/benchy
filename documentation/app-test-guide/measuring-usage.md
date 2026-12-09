# Recording usage in a test

This short page is for someone who has written a test and wants it to report what the whole PC was doing while it ran, such as how busy the processor was or how much was written to disk, next to or instead of a time. It covers the `[measure]` section of `benchy-test.toml`, the usage metrics that read from it, and the `min_engine` setting that goes with both. It applies to Windows tests on engine 0.18.0 and later. What the meter is, and how a person turns it on from the command line, is on the user guide's page [Measuring what a Windows PC is doing](../user-guide/usage-meter.md).

You do not need any of this to have a test measured. A person can ask for the meter with `--measure` on any test, and nothing in the test changes. Add a `[measure]` section when the readings are part of what the test reports.

## The `[measure]` section

    min_engine = "0.18.0"

    [measure]
    components = ["cpu", "memory", "disk"]
    interval_ms = 1000

`components` lists what to read. The names are `cpu`, `memory`, `disk`, `network`, `interrupts`, `paging` and `latency`, and at least one is needed. `interval_ms` is the time between readings, from 500 to 10000; leave it out for one second. The meter wraps each counted trial. Warm-up trials are not measured.

There are no other keys. A test cannot say which programs to watch: that comes from the person at the command line and nowhere else, so a test can never name a program on someone's PC. `test validate` reports a key such as `watch` as an error (`measure_key`), and an engine skips a test that has one.

If the person running the test gives `--measure` themselves, their list replaces yours for that run. A usage metric that needs a reading they left out then fails the trial, naming it. Say so in the test's description if that is likely to matter.

## Usage metrics

A metric normally takes its value from what the script prints. A metric with a `usage` key takes it from the meter instead:

    [[metrics]]
    name = "Disk written"
    unit = "MB"
    direction = "lower"
    usage = "system.disk_write_mb"

The `usage` key is one of a fixed list, and each needs its component in `components`:

| Key | Needs |
|---|---|
| `system.cpu_busy_pct`, `system.cpu_busy_peak_pct` | `cpu` |
| `system.mem_used_mb`, `system.mem_used_peak_mb`, `system.mem_commit_mb` | `memory` |
| `system.disk_read_mb`, `system.disk_write_mb`, `system.disk_read_ops`, `system.disk_write_ops`, `system.disk_peak_mb_s` | `disk` |
| `system.net_rx_mb`, `system.net_tx_mb`, `system.net_peak_mb_s` | `network` |
| `system.dpc_pct`, `system.interrupt_pct`, `system.ctx_switches_per_s` | `interrupts` |
| `system.pages_hard_per_s`, `system.page_faults_per_s` | `paging` |
| `system.disk_read_ms`, `system.disk_write_ms` | `latency` |

A usage metric has no `[[parse]]` rule, and the script cannot report it: a script that prints a value for one fails the trial. A line the script prints with a key that starts `usage.` is ignored, because the engine writes those lines itself.

When the meter has no number for a usage metric, the trial fails and the message says why, for example `the usage meter has no reading for "CPU busy" (system.cpu_busy_pct): the meter's window is void: ...`. A window is void when, for instance, the PC went to sleep during the trial. A test that waits should keep the PC awake with `Start-BenchyKeepAwake` from the authoring kit, as `benchy/quiet-window` does. Because a void window fails the trial, a test whose results are all usage metrics, like that one, is best run with one counted trial and no warm-up, which is what it sets in `[trials]`.

## `min_engine`

A test with a `[measure]` section or a usage metric must set `min_engine = "0.18.0"` or newer. An older engine would ignore the section and run the test with nothing measured, so `test validate` refuses a test that leaves it out:

    error   benchy-test.toml:9  measure_min_engine
            a test with [measure] or a metric with a usage key must set min_engine = "0.18.0" or newer: an older engine ignores them

The other checks are `bad_usage_metric` (a usage key that is not in the list, a metric whose component is missing from `components`, a `usage` key with a `[[parse]]` rule, or a usage metric with no `[measure]`) and `bad_measure` (no components, an unknown component, or an `interval_ms` outside 500 to 10000).

`benchy/quiet-window` is a complete small example: its script only waits, and its three results all come from the meter. A usage metric works on Windows only, so set `platforms = ["windows"]`; on another system the meter is not available and a trial with a usage metric fails, and the message ends with `the usage meter is not available on this system`.
