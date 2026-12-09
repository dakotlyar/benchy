# Measuring what a Windows PC is doing

Benchy can record what a PC is doing while a test runs, or while nothing runs at all: how busy the processor is, how much memory is in use, how much the disk is written to and how much crosses the network. If you name them, it also records what particular programs use. This is the usage meter. It is for someone who wants to know what a PC does when nobody touches it, what a test costs the machine, or how much of that a particular program is responsible for. By the end of this page you will have measured a quiet PC, measured a test while it runs, watched one program, and know how to read the numbers and what to do when Benchy says a measurement is void.

This page covers **Benchy 0.22.0**, with **engine 0.18.0**. The meter works on Windows only. On other systems Benchy tells you it is not available and runs the test without it.

## What the meter is, and what it is not

The meter reads the same counters Windows keeps for Task Manager and Performance Monitor, once a second by default, from the start of a measured stretch to its end. It never changes a setting, never installs a driver and does not need administrator rights. It uses a small fraction of one percent of the PC while it reads, and it checks itself: if it ever used more than a tenth of a percent it adds a warning to the result, and above half a percent it marks the measurement void.

The numbers are averages over the whole stretch, with a peak or two beside them. They are good for comparing two stretches on the same PC, such as before and after you installed a program. They are not a verdict on a PC, and one PC's numbers say little about another's. A single second can swing a long way when something wakes up for a moment, which is why Benchy shows averages and not individual seconds.

## Measure a quiet PC

`benchy/quiet-window` is a test that does nothing. It waits for 5, 10 or 30 minutes while the meter records the whole PC, so you can see what the machine does when nobody uses it. It reports three results, all where lower is better:

| Result | What it is |
|---|---|
| CPU busy | The share of the whole processor that was busy, averaged over the window, in percent |
| Memory in use | Memory in use, averaged over the window, in MB |
| Disk written | How much was written to the disks during the window, in MB |

Before you start, close what you can and plug in a laptop. On battery Windows saves power in ways that change the readings, and the test warns you if it sees that. Then leave the PC alone until it finishes.

1. Open a terminal in the engine's folder, which is `engine\native` inside the Benchy install folder (`%LOCALAPPDATA%\Benchy` by default), or anywhere if `benchy-engine` is on your `PATH`.
2. Run the test. The option `minutes` takes 5, 10 or 30, and 10 is the default:

        benchy-engine --json benchmark benchy/quiet-window --option benchy/quiet-window.minutes=5 --name quiet-office

3. Wait. The run prints events as it goes, ending with `"status":"ok"`. The three results arrive in `test_result` events.

You do not give `--measure` here. The test turns on the whole-PC meter by itself. Do not give it either unless you also want to watch a program (see below), because `--measure` replaces the test's own list of readings and a test result that needs a reading you left out fails.

For something worth comparing, run it twice on the same PC and look at the two. In our own checks, two five-minute runs on one PC differed by a few hundredths of a percentage point of CPU and a few MB of memory. If two runs of yours differ a lot, something on the PC woke up in one of them; see [Find what woke the PC](#find-what-woke-the-pc).

You can stop a run at any time with `benchy-engine --json cancel RUNID`, using the run id from the first event. A cancelled window is not kept.

### The PC stays awake

While `benchy/quiet-window` waits, and while the PhotoCraft and Office tests run, the PC does not go to sleep, turn the screen off or start the screen saver. This is how engine 0.18.0 and later run them. The hold ends with the test, however the test ends: when it finishes, when you cancel it, even if the engine is killed or the PC restarts.

## Measure during a test

Any test can be measured, not only `quiet-window`. Add `--measure` with the readings you want, separated by commas:

    benchy-engine --json benchmark benchy/photocraft-bench --measure cpu,memory,disk,network

The readings are `cpu`, `memory`, `disk`, `network`, `interrupts`, `paging` and `latency`. The meter wraps each counted trial of each test you name and leaves out warm-up trials. The test itself needs no change, and the scores are not affected.

Each test finishes with a few extra lines in its information (the `info` of the result entry), starting with `usage.`: `usage.cpu_busy_pct`, `usage.mem_used_mb`, `usage.disk_read_mb`, `usage.disk_write_mb`, `usage.net_rx_mb` and `usage.net_tx_mb`. They are the averages over the test's good windows. Only the readings you asked for appear.

The whole record, with every reading and the sample series, is saved in the result file (see [Where the numbers go](#where-the-numbers-go)). A result you run with `--no-save` keeps no usage record.

## Watch a program

To see what a program or a service uses, name it with `--watch`. A watch always goes with `--measure`, which says which readings to take for it:

    benchy-engine --json benchmark benchy/quiet-window --measure cpu,memory,disk --watch service:ExampleAgent --watch name:examplescan.exe

There are two forms. `service:NAME` follows a Windows service by its service name. `name:program.exe` follows every running program with that file name. Names are matched exactly and without regard to capital letters. There are no wildcards, no paths, at most 16 entries, and each name can appear once. A program's child programs count with it, and a program that is started while the window is open is picked up.

For each watch the result has:

| Reading | Needs | What it is |
|---|---|---|
| CPU, and its peak | `cpu` | The share of the whole PC the program used, in percent. This is a share of all the processors together, like CPU busy, so a program using one of eight processors flat out reads 12.5 |
| Memory in use, and its peak | `memory` | The program's private memory, averaged, and its peak |
| Read and written | `disk` | Everything the program read and wrote, in MB. This counts all input and output, not only the disk |

If you leave out a reading, the matching fields are left out of the result for every watch.

Two things return no numbers, and say why instead of showing a zero. A watch that matched nothing while the window was open, because the program did not run, is reported with a reason, and the run log says once `Watch no. 2 matched no running program in trial 1 of benchy/quiet-window, so it has no numbers there.` A service that shares a process with other services, as many do inside `svchost.exe`, is refused, because its numbers would include the others'. Watch it by a `name:` entry only if you mean the whole process.

If a watch entry is wrong, Benchy names it by its number and says what is wrong, for example `--watch: watch entry no. 1 has one of \ / : * ? " < > |; names are matched exactly, give the name only.` It does not repeat the text you typed. `--watch` without `--measure` stops with `--watch needs --measure, to say which readings to take.`

`--measure` and `--watch` work only when you type them. A job your server sends to a paired machine never carries them, so the server cannot turn the meter on or point it at a program. A scheduled `quiet-window` still measures the whole PC, because that is what the test is.

## Reading the numbers

For a first look, the three results of `quiet-window` or the `usage.*` lines are enough. Compare them with another run of the same test on the same PC. For more, the result file holds one record, called a window, for each measured trial. These are the whole-PC fields in a window:

| Field | Reading | What it is |
|---|---|---|
| `cpu_busy_pct`, `cpu_busy_peak_pct` | `cpu` | Share of the whole processor that was busy: the average, and the busiest moment |
| `mem_used_mb`, `mem_used_peak_mb`, `mem_commit_mb` | `memory` | Memory in use (average and peak), and memory the system has promised to programs |
| `disk_read_mb`, `disk_write_mb`, `disk_read_ops`, `disk_write_ops`, `disk_peak_mb_s` | `disk` | Disk traffic over the window, in MB and in operations, and the fastest second |
| `net_rx_mb`, `net_tx_mb`, `net_peak_mb_s` | `network` | Bytes received and sent by the PC's own network adapters. VPNs and virtual switches are left out so traffic is not counted twice |
| `dpc_pct`, `interrupt_pct`, `ctx_switches_per_s` | `interrupts` | Time spent in drivers and interrupts, and how often the processor switched between tasks |
| `pages_hard_per_s`, `page_faults_per_s` | `paging` | How often Windows had to go to the disk for memory |
| `disk_read_ms`, `disk_write_ms` | `latency` | How long a disk read or write takes |

A window also says how long it was (`seconds`), how many readings it holds (`samples`), how many were missed (`missed`), and where the CPU figures came from (`cpu_source`). `cycles` means they were counted from processor cycles, which is exact even for a program that uses a tiny share. `times` means Windows' own program timers, which are charged in coarse 15.6 millisecond steps, so a small program can read zero; the field `cpu_source_why` says why Benchy fell back. `meter_cpu_pct` is what the meter itself used.

A number that could not be read is `null` and has a reason beside it, under `missing`. It is never a zero. When a field is missing, the reason is the thing to read.

## Void and warnings

A window is **void** when Benchy cannot stand behind it. The window then holds a `void` line with the reason, and it is left out of the `usage.*` averages. These are the reasons:

| What the window says | What happened |
|---|---|
| `fewer than two readings` | The meter could not take enough readings. Very short trials can do this. |
| `the PC went to sleep for ... s during the window` | The PC slept for more than a second. A PC that sleeps is not running the test during that time. |
| `the meter had no reading for ... s, over the ... s limit` | A long gap in the readings, longer than five intervals and at least ten seconds. |
| `... of ... expected readings were missing, over the ... allowed` | More than a tenth of the readings are missing. |
| `the meter used ...% of the PC, over the 0.5% limit` | The meter itself was too busy for its numbers to be trusted. |

What void means for you depends on the test. For `quiet-window` the numbers are the result, so a void window fails the trial, with a message such as `the usage meter has no reading for "CPU busy" (system.cpu_busy_pct): the meter's window is void: ...`. Run it again. For any other test the score is what you measured and it stands; only the usage record carries the void, so ignore the usage numbers for that trial.

A **warning** is smaller. The window is still good and says what to keep in mind: the meter used more than 0.1% of the PC, a counter was reset and a short stretch is missing from the totals, or Benchy could not check whether the PC slept. If a counter was reset for more than one twentieth of the window, a result that reads that counter fails instead, naming the reading. A trial that was cancelled keeps no window.

If the meter cannot start for a trial, the run still finishes. The log says so once, and the result records that a measurement was asked for and could not be taken.

## Find what woke the PC

The result file names no program except the ones you watch. When a quiet window is busier than expected, the engine's logs folder has what you need. Each measured trial writes `usage-trial-1.jsonl` (the number is the trial's), one line per sample, under `%LOCALAPPDATA%\benchy-engine\logs\RUNID\`, in a folder named after the test. Each line has the running totals and the five busiest programs in that second, with their share of the PC. Search for the second the CPU jumped and read the names. The file stays on the PC. It is never uploaded, and it is cleaned up with the other logs, which keep the newest runs. All the sample files of a run together stop at 10 MB.

## Where the numbers go

| Place | What it holds |
|---|---|
| The `test_result` events and the result entries | The test's own results, and the `usage.*` averages in their information. No program names. |
| The saved result file, `%LOCALAPPDATA%\benchy-engine\results\ID.json` | The full usage record: every window, with its warnings and void, a CPU series of up to 60 points, and each watch **with the name you gave it**. Read it with `benchy-engine --json result show ID --run RUNID --document`. |
| The logs folder on the PC | The sample files, which name the busiest programs. They stay on the PC. |
| A result you upload to your server | The same result file, so the server keeps the full record including the names of any programs you watched. |
| The server's result page and its text, HTML, JSON and CSV exports | Only the test's results, and its `usage.*` averages among the system notes. The usage record and watch names are not shown there. |

Watch names are kept out of everywhere they could travel by accident: the events, the run log, error messages and the information lines. If you do not want a program's name to leave your PC, do not upload a result that watched it.

## Known limits

- The meter works on Windows only. A comparison page and a way to set a PC's own baseline are not part of this release.
- It measures one PC. Compare windows from the same PC, with the same test and the same length, run in the same state, such as plugged in. Two different PCs say little to each other.
- Only the hardware network adapters are counted, so traffic between a PC and its own virtual machines is not.
- It reads the counters Windows keeps. It does not read the contents of files, command lines, window titles or the paths other programs use.

For writing a test that records usage results of its own, see [Recording usage in a test](../app-test-guide/measuring-usage.md).
