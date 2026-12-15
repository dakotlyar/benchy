# Finding and running tests

Benchy's catalog holds several hundred tests, and a number of ready-made suites that group them. This page shows how to find the ones you care about, how to run several at once, and how to run without being asked questions, which is how you would script a regular run.

## Browsing the catalog

| To see | Run |
|---|---|
| Every test Benchy can run on this machine | `benchy list-available-tests` |
| The ready-made suites | `benchy list-available-suites` |
| Tests that other users run most on hardware like yours | `benchy list-recommended-tests` |
| Tests you have installed | `benchy list-installed-tests` |
| What you have run, and how long each took | `benchy list-test-usage` |

`list-available-tests` prints one line per test: the name you type to run it (`pts/aircrack-ng`), its title and what it exercises (Processor, Graphics, System, Disk and so on). The `pts/` part is the repository the test comes from; for the tests in this guide it is always `pts/`.

To find a test by name or topic, search:

    benchy search zstd

    TEST PROFILES
    pts/compress-zstd-1.6.0     Zstd Compression  Processor
    system/compress-zstd-1.5.0  Zstd Compression  Processor

If you see `[NOTICE] Unable to obtain ... from OpenBenchmarking.org` lines while searching, Benchy could not fetch a few test descriptions; the results that matched are still listed.

Suites are named the same way, and run the same way. For instance `pts/compilation` runs the "Timed Code Compilation" tests together. Suites can take hours, so look inside first with `benchy info pts/compilation` and ask for an estimate with `benchy estimate-run-time pts/compilation`.

To find out what one test does, how big it is and what it needs, use `benchy info`, as in [the first benchmark](first-benchmark.md#1-look-at-the-test-first). `benchy list-unsupported-tests` shows the tests that exist but cannot run on your kind of machine, such as Linux-only tests on Windows.

## The signed catalog in the desktop client

When the client uses the native engine it shows the signed catalog that your server (or a file you import) provides. The tests are in a table on the **Run tests** page. A row of round filter buttons sits above it: **All tests**, **Free tests** (anyone may run them), **Non-free tests** (products with their own license terms, which you bring), **Local tests** (ones on this computer that are not in the catalog) and **Suites**, then the categories such as CPU and Memory. Each button shows how many tests it holds, and **Clear filters** puts them all back. **Tags** opens a list of tags, and **Any length**, **Short**, **Medium** and **Long** narrow the table by how long a test runs. The table has a **Version** column. **Search tests** filters it, and the switch **Only tests for this OS** hides the ones that cannot run here.

![The Run tests page, with the filter buttons above the table and the Queue on the right](images/client/run-tests.png)

Select a test and the card on the right has a **Version** menu. The newest version is first and marked "Newest"; a version the publisher has withdrawn is shown as "(withdrawn)" with its reason and cannot be queued. Under the menu the card says what the test needs of you, in plain lines such as "Installs `<product>` for all users of this computer.", "Its tests run as administrator.", "Not installed yet: Benchy installs it during the first run.", "This computer's policy blocks it." and "Benchy asks you to accept it when you press Run." (or "Accepted on this computer."). A test that needs administrator rights is accepted once, with Windows' own prompt; see [Scheduled tests that need administrator rights](pair-this-machine.md#scheduled-tests-that-need-administrator-rights).

A status block above the table says what catalog the computer holds. The round arrow beside it (and **Refresh** at the top right of the page) fetches the newest one from the server you are paired with, **Import a catalog file…** takes a `benchy-catalog-*.zip` file instead (for a computer with no server, or no network), and **Details** shows more. When the catalog changed while the page was open, a line says "The catalog changed." with a **Reload** button. On a computer that is not paired, refreshing says "This computer isn't paired with a server, so it can't fetch the catalog. Pair it (Settings, Server agent) or import a catalog file." If the client is using the PHP engine, it shows "Signed catalog tests run on Benchy native. Switch engine to see them." with a **Switch engine** button. (Only a computer that has used the PHP engine is ever in that state; a new computer starts on the native engine and does not offer the other. See [The PHP engine is hidden for new work](../admin-guide/php-engine.md#on-the-desktop-client).) Everything the catalog holds is listed, with what each test needs, in [The native tests](native-tests.md).

Under **Suites** you see the suites the engine knows on this computer, and the suites built on your server's **Build a suite** page, which show up there with "server" in the **Repo** column. [Run a suite built on the server](#run-a-suite-built-on-the-server) below says how they get here and what to do when one is grayed out.

### Run a suite built on the server

An administrator can build a suite on the server: a named set of catalog tests with their settings. If your computer is paired with that account, the suite is in the client under **Suites**, and you can run it like any other. This needs desktop client 0.19.0 or later and engine 0.17.0 or later on the computer, and a server at 0.20.0 or later. With an older client, engine or server the suite is simply not listed.

Built suites are for a computer set up **At the desk**, which is how a paired computer works unless someone has set it up to run unattended (see [Scheduled tests that need administrator rights](pair-this-machine.md#scheduled-tests-that-need-administrator-rights)). On an unattended computer the person at the desk does not see them.

1. Open **Run tests** and press the **Suites** button above the table. Look for a row with "server" in the **Repo** column. Its **Version** column reads "rev" and a number, such as "rev 3": the revision, which goes up each time someone saves a change to the suite on the server.
2. If the suite is not there yet, press **Refresh** at the top of the page. Benchy also asks the server by itself when the client starts and when its window is shown. In those two cases it does not change the list under you: if something changed, the page says "The catalog changed." and offers **Reload**.
3. Select the suite and read its details, then press **Add to queue** and **Run queue**.

The computer keeps its own copy of the list, so a suite you can already see still runs when the server is switched off or out of reach.

A row marked "runs as administrator" in the **Rights** column holds a test that needs administrator rights. The first time you run it, Benchy asks you to accept the test, as described [below](#running-a-test-that-needs-administrator-rights); on later runs you only see Windows' own prompt.

A suite that cannot run on this computer is grayed out, and **Add to queue** is off. Select it and the details say why: for example that a test in it does not run on this operating system, that a test version is not available on this computer, or that it needs administrator rights and an account administrator has not confirmed the suite. Press **Refresh** first, since the computer may only be out of date. If the message still stands, update Benchy, or ask whoever built the suite to change it on the server.

If someone saves a change to a suite after you queued it, what happens depends on whether the client has asked the server since. Until it has, the run uses the revision you queued. Once it has, **Run queue** does not start and says: "*Suite title*" was changed on the server after you added it. Remove it from the queue, press Refresh and add it again. Do that and the new revision runs. A suite that was deleted on the server gets "This suite is no longer on the server, or this computer's list is out of date. Remove it from the queue and press Refresh."

The same test can be in a suite twice, at different settings, and both results are kept. If two suites in one run hold the same test with the same settings, it runs once. A test that needs administrator rights can be planned only once in a run, so if a suite holds one twice, Benchy says so and does not start; the administrator can make one suite for each setting.

### Running a test that needs administrator rights

Some catalog tests, PassMark for example, install for all users of the computer or run as administrator. The first time you press **Run queue** on one, on a Windows computer that has not accepted it yet, Benchy does not start it. A dialog titled **Accept a test on this computer** (or **Accept tests on this computer** when you queued several) names the test and its version, shows the engine's own explanation, and says what accepting allows: "Accepting lets it run as administrator, and install for all users of this computer if it needs to." or "Accepting lets it install for all users of this computer."

You have two buttons.

- **Don't accept** closes the dialog and nothing runs. The Run page says "Not run: *test* wasn't accepted on this computer." You are asked again the next time you press **Run queue**.
- **Accept and run again** records that you accept this version of the test on this computer and starts the same run. Windows then shows its own administrator approval prompt; say yes. If the prompt doesn't come to the front, look for its blinking button on the taskbar.

You accept each version of a test once; a newer version asks again. This is the same acceptance the server's scheduled runs need (see [Scheduled tests that need administrator rights](pair-this-machine.md#scheduled-tests-that-need-administrator-rights)). Manual runs of this kind need desktop client 0.18.1; on 0.18.0 and earlier the run stopped with "has not been accepted on this computer", and the fix is to update (see [Settings](settings.md#updates)).

## Running tests

The command you will use most is:

    benchy benchmark <test or suite> [<test or suite> ...]

It installs whatever is missing and runs everything you named. Give it several names and the results all go into one saved result:

    benchy benchmark pts/sysbench pts/compress-zstd

Related commands, if you want the steps apart:

| Command | What it does |
|---|---|
| `benchy install <test>` | Install only. Good for preparing a machine ahead of time. |
| `benchy run <test>` | Run a test that is already installed. |
| `benchy force-install <test>` | Reinstall it, for example after you installed a compiler. |
| `benchy remove-installed-test <test>` | Delete the test's installed files to free space. |
| `benchy finish-run <result>` | Pick up a run that was interrupted and do the tests that are still missing. |

You can leave out the `pts/` and the version: `benchy benchmark sysbench` works.

If you do not know where to start, `benchy shell` and `benchy interactive` are guided menus that walk you through the same steps. They are meant for people new to Benchy.

## Stopping a run

Press Ctrl+C in the terminal. If the result was being saved, `benchy finish-run <result name>` is the command for picking it up again and running the tests that are still missing. In the desktop client, use its Stop button.

## Running without questions

Interactive prompts are the right way to start, but not for a machine that runs every night. There are two ways to avoid them.

### Defaults for everything: `default-benchmark`

    benchy default-benchmark pts/sysbench

This runs the test with each option set to its default and does not ask you to choose. Benchy still asks whether to save the result and what to call it, unless you answer those in the environment (below).

### Answering in the environment

Benchy reads some settings from environment variables, which is the easiest way to script it. The ones that cover the questions in [the first benchmark](first-benchmark.md) are:

| Variable | Answers |
|---|---|
| `TEST_RESULTS_NAME` | "Enter a name for the result file" |
| `TEST_RESULTS_IDENTIFIER` | "Enter a unique name to describe this test run" |
| `TEST_RESULTS_DESCRIPTION` | "New Description" |
| `FORCE_TIMES_TO_RUN` | How many times to run each test (overrides the test's own number) |

For example, to add a quick extra run to an existing result:

    TEST_RESULTS_NAME=kitchen-laptop TEST_RESULTS_IDENTIFIER=bios-update \
      TEST_RESULTS_DESCRIPTION="After the BIOS update" \
      benchy benchmark kitchen-laptop

Passing a saved result's name (`kitchen-laptop`) instead of a test name re-runs that result's tests with the same options, and adds the new run to it. That is the simplest way to measure "before" and "after", and it is how [comparison](results.md#compare-two-runs) is done. Using the same result name with a new run label also works. Each run in a result needs its own label, so if you reuse one Benchy asks you for another (and if the hardware or software has changed since the earlier run with that label, it says so).

`benchy variables` prints every supported environment variable with its current value, and the [older reference](../benchy.md) describes many of them in its "Environment Variables" section.

### Batch mode

Batch mode suppresses most of the questions and uses answers you gave once:

    benchy batch-setup
    benchy batch-benchmark pts/sysbench

`batch-setup` asks things like whether to save results, whether to prompt for a name, and whether to run every option combination of a test. When it asks whether to auto-upload results to OpenBenchmarking.org, say no. (With Benchy's default settings that upload is blocked anyway; see [what Benchy sends out](good-to-know.md#what-benchy-does-and-does-not-send-out).)

### Trying things without keeping them

`benchy dry-run <test>` runs a test in batch mode and saves nothing. It is meant for checking that a test works on your machine.

## One run at a time

Benchy only wants one `benchmark` or `install` going at a time per user, because two runs on one machine spoil each other's numbers. If you start a second from a terminal while one is running, it prints a warning and goes on. See [the run lock](good-to-know.md#one-run-at-a-time-the-run-lock).
