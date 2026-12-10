# Measuring what a program costs your PC: Baseline mode

Say you want to know whether installing a security agent, a backup tool or a new version of some software makes a PC slower. Running a benchmark once before and once after is not enough: a PC's speed moves around by a few percent from one start-up to the next, so a single run on each side can look like a big difference when nothing changed. Baseline mode is Benchy's way around that. It runs the same set of tests again and again, restarting the PC in between, so that you end up with several numbers for the PC without the software and several with it. This page is for the person at the PC who runs those loops. By the end you will know how to start one, what the PC does while it runs, how to stop or pause it, what makes Benchy refuse to start, and where the results show up.

This page covers the Baseline mode release: **engine 0.19.0** and the desktop client that comes with it. The server needs the matching release too, because the server is where the suite's Baseline mode settings live and where the results are grouped. Restarting the PC automatically works on **Windows only**. If your PC has an Unattended agent, also read [Baseline mode and Unattended PCs](../admin-guide/baseline-mode.md) in the administrator's guide, because a loop that restarts the PC affects it.

## The idea: with and without

A **loop** is one run of a suite under Baseline mode. A loop has a side:

| Side | What it means |
|---|---|
| Without the software I'm measuring | The PC as it is now, before you install anything. |
| With the software | The same PC after you installed it and let it finish its first scan or set-up. |
| Just a baseline, nothing to compare | You only want the numbers. Benchy keeps them and compares nothing. |

You run a loop for each side, on the same PC with the same suite, and the server groups them. Each loop is made of **iterations**. One iteration is the whole suite run once, after the PC has started fresh. In a loop with automatic restarts, Benchy restarts the PC before every iteration, so every iteration begins from a clean start-up. That is the point: the numbers you compare are one per restart, not several from one long session.

A loop with automatic restarts also does one **practice run** first, which is not counted. The first run after a restart is often slower while Windows finishes starting up, and the practice run absorbs that and also shows early if one of the tests cannot run on this PC.

There are two kinds of loop:

| | Automatic restarts | Restart by hand |
|---|---|---|
| For | Your own test PCs | Company PCs, where restarts are not yours to automate |
| Benchy restarts the PC | Yes, before every iteration, including the practice run | No. You restart it, then start the loop |
| Iterations | Set on the suite, often 8, plus the practice run, one restart before each | 3 loops per side, each after a restart you make. Each loop runs the suite 3 times |

Which kind you get is decided by the suite, which an administrator builds on the server. The suite also fixes how many iterations there are, the cooldown between tests and how long to wait after a start-up. If you build suites yourself, see [Build a suite with Baseline mode](../admin-guide/baseline-mode.md#build-a-suite-with-baseline-mode).

## Start a loop

You need a paired computer, and a suite that has Baseline mode switched on. Such a suite shows a **Baseline mode** pill in the list on the **Run tests** page.

1. Open **Run tests** and select the suite. In the options panel on the right a **Baseline mode** box says how it runs, for example "8 iterations, each after an automatic restart. Plus one practice run. About 5 h 42 min." or "3 iterations, no automatic restarts. Restart this PC by hand first."
2. Press **Set up the loop…**. If you only want to run the suite once, press **Run once** instead. That is an ordinary run and not a loop.
3. Benchy checks the PC. This takes a moment, and the dialog says "Checking this PC…". If something has to be fixed first, the dialog lists it under **Fix these before you start:**. See [When Benchy won't start a loop](#when-benchy-wont-start-a-loop).
4. Under **What is this loop?** choose a side. **No side is chosen for you**, and **Start** stays off until you pick one, so you cannot record the wrong side by accident.
5. Type a **Label** if you want one. Use it for the software and its version, for example "Acme Agent 4.2". It can be up to 200 characters. The label is how the server later tells the loops of one piece of software from another.
6. Press **Start**.

The dialog also tells you how long it expects the loop to take ("Should end"), the latest it can run ("Never runs past", always 24 hours from now), and, for a loop that restarts the PC, how to stop it. Read the box at the top: it says how many times the PC will restart and that the first restart comes one minute after you press **Start**.

**Save your work before you press Start.** A loop with automatic restarts restarts the PC once for the practice run and once for every iteration. A loop of 8 iterations restarts it 9 times.

### Record what the PC is doing

Under the sides there is a box, **Record what the PC is doing (CPU, memory, disk, network)**. Tick it to have Benchy's usage meter record those numbers during the tests, so that the comparison can show what the software costs the machine as well as how the tests score. The box remembers your choice on this PC.

Ticking it opens a space for **Programs to watch, one per line**. Write each program as `service:` and a Windows service name, or `name:` and a program file name:

    service:AcmeAgent
    name:acmescan.exe

You can list up to 16. The list stays on this PC and is kept out of emails and exports. Before every iteration Benchy checks it again: a loop on the "with" side wants at least one of the programs to be running, and one on the "without" side wants none. How the meter works, and what its numbers mean, is in [Measuring what a Windows PC is doing](usage-meter.md).

### Starting by hand

A loop without automatic restarts only means something if the PC has just been restarted, because the whole idea is that every iteration starts from a fresh start-up. So the start dialog first looks at when this PC last restarted.

If the PC restarted within the last hour and nothing from Benchy has run since, the dialog says "Restarted 4 minutes ago. This loop will count." Windows is busy for a few minutes after it starts, so Benchy waits until the PC has been on for 10 minutes before the first iteration: "Testing starts in 6 min, once the PC has been on for 10." You then see "This is loop 1 of 3 without the software". Do three of these for each side, restarting each time.

If the PC has not been restarted lately, you get **Restart this PC first.** instead. Choose **Restart** in the Start menu. Do not choose **Shut down**: Windows often keeps part of the PC asleep across a shutdown and a power-on, and the next start-up is then not a fresh one. After you sign in, open Benchy and start again. You can also press **Start without a restart**. The loop then runs, and you see its numbers, but it does not count toward "slower" or "no measurable difference".

When a by-hand loop finishes, the last panel lists what to do next, including "Sign in and open Benchy within an hour", and says that doing the next loop on another day is even better, because it shows how much the PC changes by itself.

## What happens during a loop

Once you press **Start**, Benchy gets every test in the suite ready ("Getting the tests ready (2 of 3)…"), saves its place, and gets on with it. A small panel on the **Run tests** page, and a separate small window, show where the loop is. Along the top a row of boxes marks the practice run (**P**) and each iteration, filled in as they finish.

For each iteration Benchy goes through the same steps:

1. **Countdown and restart** (loops with automatic restarts). The PC restarts, as described in the next section.
2. **Settling.** Windows does a lot of housekeeping just after it starts, and that would colour the numbers. So Benchy waits, "Waiting for Windows to settle. Iteration 3 starts in 8:41." The wait counts from the last start-up, so it is the suite's setting, 10 minutes unless the administrator changed it. It starts over after a wake from sleep ("This PC woke up. Waiting for it to settle.") and after Benchy itself was updated ("Benchy was just updated. Waiting for it to settle.").
3. **Running.** Each test in the suite runs, and the panel shows the test and its trial, for example "7-Zip Compression · trial 3 of 3".
4. **Cooling down.** A pause between tests, one minute unless the suite says otherwise: "7-Zip Compression starts in 11:59. Please leave the PC alone."
5. **Sending results.** The iteration's results go to the server. If the server cannot be reached, they are kept on the PC and sent when it can.

![The loop panel while it cools down between two tests](images/baseline/panel-cooling-down.png)

Leave the PC alone from the moment you press Start until the loop ends. Anything you do on it changes the numbers. Plug a laptop in; a PC on battery will not start a loop.

A test that fails does not end the loop straight away. The iteration is marked failed and the loop goes on. Two failed iterations in a row end it, and so does a failure in the practice run. A loop also ends if it would run past 24 hours.

If the PC is locked while a test runs, tests that need no screen carry on and tests that need the screen wait for you to unlock it ("This PC has been locked since 9:14 PM. 7-Zip Compression needs the screen, so Benchy waits for you."). A lock during a test that needs the screen throws that attempt away, and the iteration starts again after you unlock. That is waiting, not a failure.

## Loops that restart the PC

### The countdown

About a minute before each restart, a small window counts down: "This PC restarts in 59 seconds".

![The countdown before a restart](images/baseline/countdown.png)

The countdown is also your last chance to change your mind. You have three ways to stop it:

- **Touch the mouse or keyboard.** The countdown stops, with the message "Someone is using this PC, so it won't restart." It starts again after 10 minutes without any use of the PC. This is for the night you bump the desk, and for the person who wanders in and sits down.
- Press **Pause**. The loop holds until you press **Continue**.
- Press **Cancel loop**.

Even when the countdown runs out, a program on your own session that has unsaved work can still hold the restart. Windows then asks you what to do. If nobody answers, the loop pauses with "A program stopped Windows from restarting, probably because it has unsaved work. Save or close it, then press **Continue**."

**Other people who are signed in are signed out.** If another account is signed in on this PC, including one that is only disconnected, the restart signs that account out, and anything they had not saved is lost. The countdown says so while it runs: "Someone else is signed in to this PC. Restarting signs them out, and anything they haven't saved is lost." Ask other people to save their work and sign out before you start a loop on a shared PC.

![The countdown when another account is signed in](images/baseline/countdown-others-signed-in.png)

### Signing back in

After the restart the PC comes back to the sign-in screen. Benchy does not turn on automatic sign-in for you. If your PC is set up to sign in on its own (Windows calls this automatic log-on), the loop carries on by itself. If it asks for a password, the loop waits until you sign in. That waiting is allowed to last until the loop's 24-hour limit; after that it ends itself.

The moment your account signs in, Windows starts Benchy again, and a small window, **Benchy: Baseline mode**, opens by itself: "Carrying on", then "Waiting for Windows to settle". It is a small window, not the whole Benchy.

![The loop window after sign-in](images/baseline/loop-window-after-sign-in.png)

If you have Benchy set to start at sign-in and it lives in the tray, that copy carries the loop on and you will not see two of them. You can close the loop window; the loop keeps going. If you close the main Benchy window while a loop is open, a question comes up:

| Button | What happens |
|---|---|
| **Back** | Nothing. The window stays. |
| **Keep running in the tray** | Benchy goes to the tray and the loop carries on there. |
| **Cancel loop and close** | The loop ends and Benchy closes. |

The tray choice is only offered when Benchy's tray icon is available. Without the icon, the message reads "Closing Benchy ends the loop. The iterations that finished stay on the server." Choosing **Quit** from the tray while a loop is open asks "Cancel the loop and quit?".

If Windows did not start Benchy after the restart, open Benchy yourself. It finds the open loop and carries on from there. If it cannot, you see **The loop didn't carry on** with **Try again**, and "The loop is still open on this PC and nothing was lost."

### What a restart loop needs

The loop starts Benchy again after each restart through Windows' own once-only start-up entry for your account. Two things matter:

- **Use the installed Benchy.** A copy you downloaded and unpacked, without running the installer, carries a mark from Windows that makes it skip the entry. Benchy says "This copy of Benchy was downloaded, so Windows would not start it again after a restart. Install Benchy with its installer and start the loop from there." The engine's own message also allows unblocking the downloaded file.
- **Sign in on the PC itself.** A loop cannot carry on in a Remote Desktop session. See below.

## Pause, continue and cancel

**Pause** holds a loop, and **Continue** lets it go on. You can find both on the **Run tests** page and in the loop window. A loop that is paused waits until the 24-hour limit and then ends by itself: "The loop ends by itself Tomorrow, about 8:30 PM if nobody does." The loop pauses by itself when it needs you:

| What you see | What to do |
|---|---|
| A program stopped Windows from restarting | Save or close what is open, then press **Continue**. |
| Windows wouldn't restart this PC | Close what is open, then press **Continue** to try again. |
| Another person is signed in, so Windows won't restart | Ask them to sign out, then press **Continue**. |
| This PC is locked | Unlock it. The loop carries on. |

**Cancel loop** asks "Cancel the loop?" and tells you that the iterations that finished stay on the server and that this PC will not restart again. A cancelled loop is final. Cancelling during the 60 seconds before a restart means the restart does not happen.

## When Benchy won't start a loop

Before it does anything, Benchy checks the PC. It will not start in these cases, and the dialog tells you what to do.

| What you see | Why |
|---|---|
| This PC is on battery. Plug it in. | Power saving changes the numbers. |
| Windows is waiting to restart for an update. Restart it, then come back. | Windows would restart the PC in the middle of the loop. |
| A Baseline mode loop is already open on this PC. | Only one loop runs at a time. Open it with **Open the loop**. |
| This loop would run past 24 hours. Use fewer iterations. | The most a loop may take is 24 hours. |
| Baseline mode can't run over Remote Desktop. Sign in at the PC itself. | The loop needs the PC's own screen and its idle check. |
| This copy of Benchy was downloaded, so Windows would not start it again after a restart. | See [What a restart loop needs](#what-a-restart-loop-needs). Install Benchy with its installer and start the loop from there. |
| Benchy is running as administrator, and a loop that restarts this PC can't run that way. | On a PC with an Unattended agent, Benchy must be opened the usual way. Close Benchy, open it normally, and start the loop. |
| This PC's Unattended agent is too old for a loop that restarts the PC, or its loop folder is missing. | The agent that runs scheduled tests must be updated first. See [Baseline mode and Unattended PCs](../admin-guide/baseline-mode.md). |
| Restarts need Windows. This suite can't run as a loop on this PC. | Loops that restart the PC are Windows only. |
| Baseline mode needs a newer engine. This suite can be run once. | Update Benchy. |
| The label is too long. Use 200 characters or fewer. | Shorten the label. |

Some findings do not stop you but are shown as notes under the sides: less than 10 GB free, the PC is not paired with a server so the results stay here, Windows has file changes waiting for the next restart, or the power mode is not **Best performance**. Best performance is not required, but use the same power mode for both sides.

## When the loop ends

A loop that finishes shows **The loop is done**, with how many iterations count, for example "8 of 8 count".

![The finished panel](images/baseline/finished.png)

It also says "All results are in. Safe to install or restore." once every result has reached the server. That is your cue to install the software, or take it off again. If some are still waiting because the server could not be reached, it says so, and they are sent the next time the server answers.

The panel gives one more warning. Keep this version of Benchy until both sides are done. If Benchy updates between the two sides, the loops were measured with different tools and can not be compared. The same goes for Windows updates between by-hand loops.

A loop can also end early. The message says why: "2 failures in a row", "the practice run failed in 7-Zip Compression", "it ran out of time (24 hours)", "a test couldn't be installed", "Benchy stopped unexpectedly", "Benchy was updated in the middle of the loop", "the suite changed in the middle of the loop", "it reached its limit of restarts" or "it was cancelled". In each case the iterations that finished are saved and on the server, and the PC will not restart again. Editing the suite on the server while a loop runs does not change the running loop, which keeps the copy it started with.

## Reading the results on the server

The loops you run show up on your Phoromatic server within seconds of pressing Start, under **Results**, **Loops**. Each loop gets a number ("Loop 32").

![The Loops list on the server](images/baseline/server-loops-list.png)

The list shows the PC, the suite, the side and label, one square per iteration (green for counted, red for failed) and the state:

| State | Meaning |
|---|---|
| Running | The loop is going. |
| Paused, or Waiting for unlock | It is held, and the loop page says why. |
| No word | The server has heard nothing from the PC for 30 minutes. The PC may be off, asleep or offline. |
| Done | The loop ended and every result is in. |
| Waiting for results | The loop ended, but some results have not reached the server yet. |
| Stopped: 2 failures, Stopped, Canceled | The loop ended early. |

Open a loop to see its iterations.

![A loop page](images/baseline/server-loop-page.png)

Each row says when the PC restarted (or, for a by-hand loop, when the iteration started), links to its result and has an outcome:

| Outcome | Meaning |
|---|---|
| Counts | The iteration counts toward a comparison. |
| Not counted | The practice run. |
| Failed | A test failed. |
| Left out | The iteration ran, but something about the PC differed (for example, the PC woke from sleep during a test), so it is not used. |

The box on the right records what the loop ran on: the PC, the suite, the software and label, whether the restarts were automatic, the Windows build, the power source and mode, and the engine version. Microsoft Office and Edge versions are recorded only if a test in the suite says it opens them, so a browser update does not spoil a comparison of tests that never use a browser.

The green box **All results are in. Safe to install or restore.** appears only when the loop has ended and every finished iteration has its result stored.

The server groups the loops, keeps their numbers and shows each iteration's result. It does not draw a with-and-without comparison page in this release. To look at two iterations side by side today, open their results and compare them the ordinary way, described in [Reading and comparing results](results.md#compare-two-runs). Compare an iteration from the "without" side with one from the "with" side, never the practice run. One pair of results is the kind of single comparison this page is meant to avoid, so look at all the counted iterations of each side before you decide anything: if they sit close together on both sides and apart from each other, the software made a difference. If they overlap, it did not make one you can measure.

## What this does not do

- It runs on the PC in front of you. A loop cannot be started from the server in this release, and a schedule that holds a Baseline mode suite runs it once, as an ordinary run.
- Automatic restarts are for Windows. On Linux, only loops without restarts are available, and the by-hand way is the only one.
- It does not run over Remote Desktop.
- It will not say "no impact" or "safe". A comparison tells you what was measured on this PC on those nights.
