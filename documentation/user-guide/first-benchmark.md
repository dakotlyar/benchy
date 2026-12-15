# Your first benchmark

This page takes you from a fresh install to one saved result, with every question Benchy asks along the way. It has two tracks, and you only need the one for your computer. On Linux you use the command line and a well-known test of processor speed, `pts/sysbench`. On Windows you use the desktop client and `benchy/compress-7zip`, a test of how fast the machine compresses and decompresses data. Both tests are free and neither needs administrator rights to run. Before you start, install Benchy as [Installing Benchy](install.md) describes. On a company Windows PC, read its [On a work PC](install.md#on-a-work-pc) section first.

## On Linux

We use `pts/sysbench`. It needs a compiler on the machine, builds in under a minute, and runs for a few minutes. The output below was captured on Benchy 0.19.0 on Ubuntu 26.04; yours will differ in the numbers and in the details of your hardware.

### 1. Look at the test first

Before installing anything, you can ask Benchy about a test:

    benchy info pts/sysbench

You get the test's full name, its version (`pts/sysbench-1.1.0`), what it measures, how big the download is, an estimate of how long it takes, and the system packages it needs:

    Sysbench 1.0.20

    Run Identifier:          pts/sysbench-1.1.0
    Test Type:               System
    Supported Platforms:     Linux
    Estimated Run-Time:      90 Seconds
    Estimated Install Time:  25 Seconds
    Download Size:           1.44 MB
    Environment Size:        30 MB
    ...
    Test Installed: No

    Software Dependencies:
    - C/C++ Compiler Toolchain
    - Libtool
    - Linux AIO

The estimates are rough. On the machine used for this page the run took about twice as long as Benchy predicted. Treat them as a ballpark.

### 2. Run it

    benchy benchmark pts/sysbench

`benchmark` does everything in one go: it installs the test if needed, then runs it. (The `install` and `run` commands do the two halves separately.) The sections below are what you will see, in order.

#### Installing what the test needs

If the test needs system packages you do not have, Benchy lists them and installs them with your distribution's package manager:

    The following dependencies are needed and will be installed:

    - build-essential
    - autoconf
    - libtool
    - libaio-dev
    ...

You will be asked for the root password (or your `sudo` password) at this point, because installing packages needs it. If Benchy cannot install them, it says which are still missing and offers four choices: ignore and carry on, skip the tests that need them, try again, or quit. Install the packages yourself in another window and choose "try again". See [When something goes wrong](troubleshooting.md#there-are-dependencies-still-missing-from-the-system).

Then it downloads and builds the test:

    pts/sysbench-1.1.0:
        Test Installation 1 of 1
        1 File Needed [1.44 MB]
        Downloading: sysbench-1.0.20.tar.gz                         [1.44MB]
        Approximate Install Size: 30 MB
        Estimated Test Install Time: 25 Seconds
        Installing Test @ 14:06:25

Tests are installed once and stay installed, in `~/.benchy/installed-tests/`. The next run skips this step.

#### Choosing the options

Most tests have options. Sysbench asks which part you want:

    Sysbench 1.0.20:
        pts/sysbench-1.1.0
        System Test Configuration
            1: CPU
            2: RAM / Memory
            3: Test All Options
            ** Multiple items can be selected, delimit by a comma. **
            Test:

Type a number and press Enter. `1` is the processor test. Typing `1,2` runs both.

Benchy then prints a *System Information* table, the same one `benchy system-info` gives you. Benchy saves it with the result so that you can tell later what machine and software produced it.

#### Saving the result

    Would you like to save these test results (Y/n):

Press Enter for yes. Then it asks three things:

| Question | What to type |
|---|---|
| Enter a name for the result file | A name for this whole result, such as `kitchen-laptop`. It becomes a folder under `~/.benchy/test-results/`. It cannot be the name of a test, and it can be at most 126 characters. |
| Enter a unique name to describe this test run / configuration | A label for *this particular run*, such as `stock-settings` or `after-bios-update`. When you later add a second run to the same result, this label is what tells the two apart in the graphs. |
| New Description | Optional free text. Press Enter to keep the one Benchy wrote for you. |

Pick the labels with the comparison in mind. A result called `kitchen-laptop` that holds runs called `stock` and `performance-governor` reads better than two results with unrelated names.

#### The run

Benchy may print a performance tip first (for instance, that your processor's frequency governor is not set to *performance*), and waits five seconds. Press Ctrl+C in that window if you want to stop and change it. Then the test runs, usually three times:

    Sysbench 1.0.20:
        pts/sysbench-1.1.0 [Test: CPU]
        Test 1 of 1
        Estimated Trial Run Count:    3
        Estimated Time To Completion: 2 Minutes [14:08 UTC]
            Started Run 1 @ 14:06:40
            Started Run 2 @ 14:08:14
            Started Run 3 @ 14:09:48

        Test: CPU:
            66854.97
            66445.22
            66304.48

        Average: 66534.89 Events Per Second
        Deviation: 0.43%

The three numbers are the three runs. The *average* is the result. The *deviation* says how much the runs disagreed with each other: under a few percent is healthy. If a test is noisy, Benchy may add extra runs on its own to settle it. Leave the machine alone while it runs; moving windows or starting other work spoils the numbers.

#### The end

    Do you want to view the text results of the testing (Y/n):
    Would you like to upload the results to OpenBenchmarking.org (y/n):

The first question shows the result as a small text chart. The second is about the *public* OpenBenchmarking.org website, which is not your Phoromatic server. **Answer `n`** unless you really mean to publish the result there for anyone to see. When you run tests by hand like this, Benchy asks every time.

Your result is now saved. To see that:

    benchy list-saved-results

    1 Saved Results

    kitchen-laptop kitchen-laptop
        - stock-settings

The next chapter, [Finding and running tests](finding-and-running-tests.md), shows how to pick tests, and [Reading and comparing results](results.md) shows how to add a second run to this result and compare.

## On Windows

On Windows the desktop client is the friendly way in, and it needs no terminal. A new install starts on the native engine, which runs the tests in Benchy's own catalog. We use `benchy/compress-7zip`, which runs 7-Zip's built-in benchmark. Its definition says it is for Windows only and free; it downloads 7-Zip (about 2 MB) the first time, runs for about four minutes, and runs as you, not as an administrator. The steps below follow the client's screens. Windows machines that are locked down can stop a step; see [On a work PC](install.md#on-a-work-pc).

1. Open **Benchy** from the Start menu. The window opens on the **Run tests** page. A narrow rail down the left edge holds **Run**, **Loop**, **Results** and, at the bottom, **Settings** and a moon button that switches between the light and dark look. A strip along the bottom, the status bar, shows the **Server agent** (a small chip that reads "Not paired" for now), the engine in use (**Benchy native**) and the client's version. If a card at the top says "Benchy found a server on your network", you can press **Not now**, or **Use this computer on its own**, for the moment; pairing is the subject of [Pair this machine](pair-this-machine.md).

   ![The Run tests page with 7-Zip Compression selected and in the queue](images/client/run-tests.png)

   The rail at the left, from the top: the Benchy logo (it opens the About box), **Run**, **Loop**, **Results**, and at the bottom **Settings** and the light and dark button.

   ![The rail](images/client/rail.png)

2. A table of tests fills most of the page. Type `7-Zip` in **Search tests**. The row **7-Zip Compression** appears, with the repository `benchy` and the platform Windows. The round buttons above the table (**All tests**, **Free tests**, **Suites** and the categories) narrow the list further. If the table is empty and a line says no tests are listed, press **Refresh** at the top right.
3. Click the row. The card on the right shows the test's name, a **Version** menu and the line "This test has no options." A test that installs a product for all users, or runs as administrator, says so here in plain lines. This one says nothing of the kind, because it needs no administrator rights.
4. Press **Add to queue**. The test appears under **Queue**.
5. Press **Run queue**. The **Run the queue** box shows how many tests, about how many minutes, and how much will be downloaded. It also asks for:

   | Field | What to type |
   |---|---|
   | Result name | A name for this whole result, such as `office-pc`. Benchy saves it under a simplified name (spaces and symbols are replaced); the name as typed is kept as the title. |
   | Identifier | A label for this particular run, such as `stock-settings`. Leave it blank for Benchy's default, which is the computer's name. |
   | Description | Optional free text. |

   Leave **Don't save results** switched off. **Upload to the server when done** is unavailable until the computer is paired, and says "Pair with a server first". Press **Start**.

   ![The Run the queue box](images/client/run-dialog.png)

6. Benchy installs the test, then runs it. The top of the page turns into a progress card: a ring with the overall percentage, "Running", "Trial 1 of 3" and so on, and a **Stop** button. Under it, the queue and a **This run** card list each trial as it finishes. The **Activity** strip at the bottom of the window is the engine's log; press it to open it. The first run downloads and unpacks 7-Zip, so expect a minute or two more than the estimate. Leave the computer alone while it runs; other work spoils the numbers.

   ![A run in progress](images/client/running.png)

7. When it ends, the **Finished** card on the right shows a green "ok", your result name and the time, and lists each measurement: **Compression Rating** and **Decompression Rating**, in MIPS (millions of instructions per second), with an up arrow because higher is better, and an "SD" figure that says how much the three trials disagreed. A small SD, under a few percent, is healthy. **Copy as text** copies the table; **Back to the queue** returns to the table. If Benchy had to simplify the name you typed, the card also says "Saved as" followed by the name it used.

   Sometimes a test is marked "ok" although one of its trials did not work. A test runs its measurement a few times and reports the average of the trials that worked, so a trial that failed or timed out is left out of the average and the row still reads ok. When that happens, the row says so in orange under the figures, for example "1 of 3 trials failed". If the engine stopped before the last trials, it adds how many never ran: "1 of 3 trials failed · 1 not run". The value and the SD are the ones for the trials that worked, so treat a figure with this line as less certain, and run the test again. The log has the reason; the line does not say why a trial failed, and a trial that ran out of time reads as failed. **Copy as text** carries the same line.

   ![The Finished card](images/client/finished-panel.png)

Your result is saved on this computer. **Results** in the rail opens **Saved results**, which lists it with **Open**. (The **Results** item is only there while the native engine is the one in use.) After you pair the machine, the same list has an **Upload** button for results that have not been sent, and "Upload to ... when done" in the Run box does it for you. If you see "Pair with a server to upload…" on the Finished card, that is why.

If a step fails, the Finished card names the test and gives the reason, with **Open log**. The usual causes on a work PC are a blocked download (the test fetches two small files from github.com) or security software stopping a script; [On a work PC](install.md#on-a-work-pc) and [When something goes wrong](troubleshooting.md#windows) cover them. If a test you pick on Windows is a `pts/` test, it runs on the older PHP engine, which needs Cygwin; the client offers to set it up, and Windows asks for approval once. Only about a hundred Phoronix tests have Windows versions.

The next chapter, [Finding and running tests](finding-and-running-tests.md), shows how to pick tests, and [Reading and comparing results](results.md) shows how to add a second run to a result and compare.
