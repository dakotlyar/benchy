# Benchy user guide

Benchy is a benchmarking tool for your own computers. You tell it which test you want, it downloads and builds the test, runs it a few times, and gives you a result you can look at, compare with other runs, and send to a central server. This guide is for someone who sits at a Linux or Windows desktop or laptop and wants to do that, and who is comfortable in a terminal but has never used Benchy, or the Phoronix Test Suite it is built on. By the end you will have installed Benchy, run a benchmark, read and compared results, paired the machine with your server so it can send results and take scheduled work on its own, and, if you like, uploaded results from the command line.

This guide covers **Benchy 0.26.0**. It comes with **engine 0.22.0** and **desktop client 0.23.0**. It does not cover running the server itself, which is a job for an administrator (see the [administrator's guide](../admin-guide/index.md)), or writing your own tests (see the [application test guide](../app-test-guide/index.md)).

## What Benchy is

Benchy is a fork of the [Phoronix Test Suite](https://www.phoronix-test-suite.com/), renamed. If you already know the Phoronix Test Suite, almost everything carries over: the commands, the tests and the result files are the same. The command is called `benchy` on Linux and `benchy` or `benchy.bat` on Windows. Your settings, downloaded tests and saved results live in a folder called `.benchy` in your home folder.

A few words you will meet:

| Word | What it means |
|---|---|
| Test (or test profile) | One benchmark, such as `pts/sysbench`. Benchy knows several hundred of them. |
| Suite | A named collection of tests that run together, such as `pts/compilation`. |
| Result | What a run produces. A saved result has a name, and can hold several runs side by side so you can compare them. |
| Phoromatic | The result server. Machines send results to it and you read them on its web pages. This guide calls it "your Phoromatic server". |
| Pairing | Introducing a machine to the server once, with a code the administrator makes, so the machine can take scheduled work. See [Pair this machine](pair-this-machine.md). |
| Server agent | A small background program that, once a machine is paired, asks the server for work and runs it. |
| Bench | A Phoromatic term for a physical test rig whose parts get swapped. Most people never need one. See [Things worth knowing](good-to-know.md). |

## The chapters

1. [Installing Benchy](install.md): Linux (the Debian package first), Windows, what a work PC will ask you to approve, and how to check it worked.
2. [Your first benchmark](first-benchmark.md): one test from start to finish, with what you will see on screen, on Linux and on Windows.
3. [Finding and running tests](finding-and-running-tests.md): searching the catalog, running several tests, running without questions.
4. [Reading and comparing results](results.md): looking at a result, comparing runs, exporting.
5. [Pair this machine and let it take scheduled work](pair-this-machine.md): finding your server, pairing with a join code, the tray icon, approving scheduled tests that need administrator rights, running them unattended, sending your own results, start at login, quitting, and forgetting the server before you retire a machine.
6. [Settings, and fixing "paired twice"](settings.md): the client's Settings pages, the alert band that asks for approval, and the repair for a computer paired twice.
7. [Resetting and uninstalling](reset-and-uninstall.md): putting a Windows machine back to a clean state, the uninstaller and what it keeps.
8. [Things worth knowing](good-to-know.md): what Benchy does and does not send out, the run lock, JSON mode, and test benches.
9. [When something goes wrong](troubleshooting.md): messages people hit and what to do about them.
10. [Sending results from the command line, and older servers](phoromatic-server.md): trusting the server's certificate, uploading with `benchy phoromatic.upload-result`, and looking at your results on the web. Pairing (chapter 5) replaces most of it.
11. [Measuring what a Windows PC is doing](usage-meter.md): the usage meter (Benchy 0.22.0, engine 0.18.0): measuring a quiet PC with `benchy/quiet-window`, recording what a test uses with `--measure`, watching a program with `--watch`, reading the numbers, and what "void" means. PhotoCraft, Office and quiet-window keep the PC awake while they run from engine 0.18.0.
12. [Measuring what a program costs your PC: Baseline mode](baseline-mode.md): running a suite again and again with restarts in between, so you can compare a PC with and without some software (engine 0.19.0): starting a loop, the countdown before each restart, signing back in, pause and cancel, what stops a loop from starting, and the Loops pages on the server.
13. [The native tests](native-tests.md): every test in the catalogs, with what it measures, where it runs, about how long it takes, its license, which catalog it is in, and what a few of them need first, such as build tools, a real graphics card, a large download or an administrator.

## Where to look next

This guide links to the reference pages in this folder rather than repeating them.

| Page | What it is for |
|---|---|
| [`benchy.md`](../benchy.md) | The older reference: the full command and setting list, inherited from the Phoronix Test Suite. It isn't kept up to date; where it disagrees with this guide, go by this guide. |
| [`https.md`](../https.md) | How the server's HTTPS works. The "Clients" section is the part that matters to you. |
| [`json-events.md`](../json-events.md) | The machine-readable output mode that the desktop client and scripts use. |
| [`test-profile-creation.md`](../test-profile-creation.md) | Writing your own tests. |

Every command also describes itself: `benchy help` lists them all, and `benchy commands` prints the same list in a plainer form.
