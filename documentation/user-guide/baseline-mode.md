# Measuring what a program costs your PC: Baseline mode

Say you want to know whether installing a security agent, a backup tool or a new version of some software makes a PC slower. Running a benchmark once before and once after is not enough: a PC's speed moves around by a few percent from one start-up to the next, so a single run on each side can look like a big difference when nothing changed. Baseline mode is Benchy's way around that. It runs the same set of tests again and again, restarting the PC in between, so that you end up with several numbers for the PC without the software and several with it. This page is for the person at the PC who runs those loops. By the end you will know how to start one, what the PC does while it runs, how to stop or pause it, what makes Benchy refuse to start, and where the results show up.

This page covers **Benchy 0.26.0**, with **engine 0.22.0** and **desktop client 0.23.0**. The 0.26.0 installer puts engine 0.22.0 on a PC; a PC that is already paired gets it through the server's engine update (Settings, Updates, **Update all**). The server needs the matching release too, because the server is where the suite's Baseline mode settings live and where the results are grouped. Restarting the PC automatically works on **Windows only**. If your PC has an Unattended agent, also read [Baseline mode and Unattended PCs](../admin-guide/baseline-mode.md) in the administrator's guide, because a loop that restarts the PC affects it.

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
| Iterations | Set on the suite, 3 unless the administrator chose another number, plus the practice run, one restart before each | Set on the suite in the same way, 3 by default, with no practice run |
| Loops | One loop per side does the job | Benchy asks for 3 loops per side, each after a restart you make |

Which kind you get is decided by the suite, which an administrator builds on the server. The suite also fixes how many iterations there are, the cooldown between tests and, for a loop with restarts, how long to wait after a start-up. If you build suites yourself, see [Build a suite with Baseline mode](../admin-guide/baseline-mode.md#build-a-suite-with-baseline-mode).

## Start a loop

You need a paired computer, and a suite that has Baseline mode switched on. Such a suite shows a **Baseline mode** pill in the list on the **Run tests** page.

1. Open **Run tests** and select the suite. In the options panel on the right a **Baseline mode** box says how it runs, for example "8 iterations, each after an automatic restart. Plus one practice run. About 5 h 42 min." or "3 iterations, no automatic restarts. Restart this PC by hand first."

   ![A suite with Baseline mode selected on the Run tests page, with the Baseline mode box and Set up the loop](images/client/run-suite-baseline.png)

2. Press **Set up the loop…**. If you only want to run the suite once, press **Run once** instead. That is an ordinary run and not a loop.
3. Benchy checks the PC. This takes a moment, and the dialog says "Checking this PC…". If something has to be fixed first, the dialog lists it under **Fix these before you start:**. See [When Benchy won't start a loop](#when-benchy-wont-start-a-loop).
4. Under **What is this loop?** choose a side. **No side is chosen for you**, and **Start** stays off until you pick one, so you cannot record the wrong side by accident.
5. Type a **Label** if you want one. Use it for the software and its version, for example "Acme Agent 4.2". It can be up to 200 characters. The label is how the server later tells the loops of one piece of software from another.
6. Press **Start**.

![The loop start dialog for a loop with automatic restarts](images/client/loop-start-dialog.png)

The dialog also tells you how long it expects the loop to take ("Should end"), the latest it can run ("Never runs past", always 24 hours from now), and, for a loop that restarts the PC, how to stop it. Read the box at the top: it says how many times the PC will restart and that the first restart comes one minute after you press **Start**.

**Save your work before you press Start.** A loop with automatic restarts restarts the PC once for the practice run and once for every iteration. A loop of 8 iterations restarts it 9 times.

**Check who else is signed in.** If another person has an account signed in on this PC, the dialog adds a note to a loop with automatic restarts: "Someone else is signed in to this PC. The restarts will sign them out, and anything they haven't saved is lost." It is a warning and not a block, so **Start** stays available, and the loop does sign them out when it restarts. Ask them to save their work and sign out before you press **Start**, or use another PC. (A loop that the server starts is different: it never signs anyone out. See [What it will not do](#what-it-will-not-do).)

### Record what the PC is doing

Under the sides there is a box, **Record what the PC is doing (CPU, memory, disk, network)**. Turn it on to have Benchy's usage meter record those numbers during the tests, so that the comparison can show what the software costs the machine as well as how the tests score. The box remembers your choice on this PC.

Turning it on opens a space for **Programs to watch, one per line**. Write each program as `service:` and a Windows service name, or `name:` and a program file name:

    service:AcmeAgent
    name:acmescan.exe

You can list up to 16. The list stays on this PC and is kept out of emails and exports. Before every iteration Benchy checks it again: a loop on the "with" side wants at least one of the programs to be running, and one on the "without" side wants none. How the meter works, and what its numbers mean, is in [Measuring what a Windows PC is doing](usage-meter.md).

### Starting by hand

A loop without automatic restarts only means something if the PC has just been restarted, because the whole idea is that every iteration starts from a fresh start-up. So the start dialog first looks at when this PC last restarted.

If the PC restarted within the last hour and nothing from Benchy has run since, the dialog says "Restarted 4 minutes ago. This loop will count." Windows is busy for a few minutes after it starts, so Benchy waits until the PC has been on for 10 minutes before the first iteration (by hand it is always 10 minutes, whatever the suite says): "Testing starts in 6 min, once the PC has been on for 10." You then see "This is loop 1 of 3 without the software". Do three of these for each side, restarting each time.

If the PC has not been restarted lately, you get **Restart this PC first.** instead. Choose **Restart** in the Start menu. Do not choose **Shut down**: Windows often keeps part of the PC asleep across a shutdown and a power-on, and the next start-up is then not a fresh one. After you sign in, open Benchy and start again. You can also press **Start without a restart**. The loop then runs, and you see its numbers, but it does not count toward the comparison.

![The Restart this PC first message, with Start without a restart](images/client/loop-restart-first.png)

When a by-hand loop finishes, the last panel lists what to do next, including "Sign in and open Benchy within an hour", and says that doing the next loop on another day is even better, because it shows how much the PC changes by itself.

## What happens during a loop

Once you press **Start**, Benchy gets every test in the suite ready ("Getting the tests ready (2 of 3)…"), saves its place, and gets on with it. A panel on the **Run tests** page, the **Loop** page in the rail, and a separate small window all show where the loop is.

![The Loop page while a loop is open](images/client/loop-page.png)

The picture shows the Loop page during the practice run. The small loop window says the same. Along the top a row of boxes marks the practice run (**P**) and each iteration, filled in as they finish.

For each iteration Benchy goes through the same steps:

1. **Countdown and restart** (loops with automatic restarts). The PC restarts, as described in the next section.
2. **Settling.** Windows does a lot of housekeeping just after it starts, and that would color the numbers. So Benchy waits, "Waiting for Windows to settle. Iteration 3 starts in 8:41." With automatic restarts the wait is the suite's setting, 10 minutes unless the administrator changed it; a loop you restart by hand always uses 10. After an automatic restart it counts from when Benchy carries on after you sign in (normally right away; later if you open Benchy by hand), however long the PC sat at the sign-in screen ("You just signed in. Waiting for Windows to settle."). It starts over after a wake from sleep ("This PC woke up. Waiting for it to settle.") and after Benchy itself was updated ("Benchy was just updated. Waiting for it to settle.").
3. **Running.** Each test in the suite runs, and the panel shows the test and its trial, for example "7-Zip Compression · trial 3 of 3".
4. **Cooling down.** A pause between tests, one minute unless the suite says otherwise (10 minutes at most): "7-Zip Compression starts in 0:45. Please leave the PC alone."
5. **Sending results.** The iteration's results go to the server. If the server cannot be reached, they are kept on the PC and sent when it can.

![The loop panel while it cools down between two tests](images/baseline/panel-cooling-down.png)

Leave the PC alone from the moment you press Start until the loop ends. Anything you do on it changes the numbers. Plug a laptop in; a PC running on its own battery will not start a loop. Only the PC's own battery counts. The battery in a wireless mouse, keyboard, headset or game controller does not, so a desktop with those starts a loop as usual. (On Linux, engine 0.21.0 and older did count them; update to 0.21.1 if a desktop is refused for that.)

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

After every restart the PC comes back to the sign-in screen and the loop waits there until someone signs in. Before the restart, the loop window says "This PC is restarting" and "Benchy carries on when you sign in." Benchy never signs in for you and never stores or asks for your password, so plan to be at the PC for every restart: the practice run and each iteration. The very first restart also needs the PC to be unlocked when the first restart comes, or the loop waits until you unlock it. The waiting is allowed to last until the loop's 24-hour limit, and after that the loop ends itself. However long you take to sign in, a restart the loop asked for still counts, and the settle wait before testing counts from the moment you sign in.

![The loop window while the PC restarts and waits for you to sign in](images/client/loop-restarting-sign-in.png)

The moment your account signs in, Windows starts Benchy again, and a small window, **Benchy: Baseline mode**, opens by itself: "Carrying on", then "You just signed in. Waiting for Windows to settle". It is a small window, not the whole Benchy.

![The loop window carrying on after the PC came back](images/baseline/loop-window-after-sign-in.png)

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

## Loops started from the server

An administrator can put a suite with automatic restarts on a schedule on the server. When the time comes, the server asks your PC to start the loop, and the loop then runs exactly as one you started yourself, with the same countdowns, restarts and waits at the sign-in screen. Only you can allow this, and only at the PC.

### Allow it, or don't

Open **Settings**, then **Server agent**. Under **Scheduled loops** there is a box, **Benchy may restart this PC for scheduled loops**, with the note "Lets your Benchy server start a Baseline mode loop here while you are signed in. A window opens first, and you can cancel." It is **off** until you switch it on. It can only be changed at the PC's own screen: over Remote Desktop, from another Windows session, or by a job from the server, it is refused. The message reads "This can only be changed at this PC's own screen, not over Remote Desktop or from another session." The box is not shown on a PC whose agent runs Unattended, because scheduled restart loops are not offered to those PCs. See [Baseline mode and Unattended PCs](../admin-guide/baseline-mode.md#unattended-pcs).

### What you see

A loop started this way needs you signed in, with the Benchy app running. Its small window, **Benchy: Baseline mode**, opens first and says "Started from the server. Benchy restarts this PC in a minute unless you cancel." That is your chance to say no: press **Cancel loop**, or let the countdown run only if you are ready.

![The loop window of a loop started from the server](images/client/loop-window-server-started.png)

After that it is an ordinary loop, and the restarts and sign-ins work as described in [Loops that restart the PC](#loops-that-restart-the-pc). Save your work first, as for any restart.

### What it will not do

- **It never signs anyone else out.** If another account is signed in, even one that is only disconnected, the loop pauses instead of restarting: "Someone else is signed in to this PC, so Benchy won't restart it. A loop started from the server never signs them out. Sign them out, then press **Continue**." This is different from a loop you start yourself, which does sign other accounts out.
- **It does not restart if you have switched the box off.** If you turn it off after the loop has started, the loop pauses: "\"Benchy may restart this PC\" is switched off, so Benchy won't restart it. Switch it on in Settings, Server agent, then press Continue. Or cancel the loop."
- **It starts at most once every 20 hours on a PC.** A second start inside that time is turned down without asking you. You see nothing at the PC; the server shows the start as **Not started**, with "A loop started from the server already ran on this PC in the last 20 hours."
- **It does not wait for you forever.** If nobody signs in to take the start within 1 hour of its time, the server shows it as **Not started** and does not try again.

An administrator can also cancel the loop from the server. That reaches your PC the next time it talks to the server, so it does not work while the server cannot be reached. The 24-hour limit, or **Cancel loop** at the PC, still end it then.

## Pause, continue and cancel

**Pause** holds a loop, and **Continue** lets it go on. You can find both on the **Run tests** page, on the **Loop** page and in the loop window. A loop that is paused waits until the 24-hour limit and then ends by itself: "The loop ends by itself Tomorrow, about 8:30 PM if nobody does." The loop pauses by itself when it needs you:

| What you see | What to do |
|---|---|
| A program stopped Windows from restarting | Save or close what is open, then press **Continue**. |
| Windows wouldn't restart this PC | Close what is open, then press **Continue** to try again. |
| Windows wouldn't restart while another person is signed in | Ask them to sign out, then press **Continue**. |
| Another person is signed in, and the loop was started from the server | The same. Benchy will not sign them out for you. |
| This PC is locked | Unlock it. The loop carries on. |

**Cancel loop** asks "Cancel the loop?" and tells you that the iterations that finished stay on the server and that this PC will not restart again. A cancelled loop is final. Cancelling during the 60 seconds before a restart means the restart does not happen.

![The question that Cancel loop asks](images/client/loop-cancel-confirm.png)

When the loop is cancelled before any iteration has finished, the window says "The loop was cancelled" and "Nothing was counted. This PC won't restart again." It offers **Close** and **Start a new loop…**.

![The loop window after a cancel](images/client/loop-cancelled.png)

## When Benchy won't start a loop

Before it does anything, Benchy checks the PC. It will not start in these cases, and the dialog tells you what to do.

| What you see | Why |
|---|---|
| This PC is on battery. Plug it in. | The PC is running on its own battery, and power saving changes the numbers. A wireless mouse or keyboard battery doesn't count. |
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

A loop that finishes shows **The loop is done**, with how many iterations count, for example "8 of 8 count". If a by-hand loop started on a PC that was not freshly restarted, the badge says "no verdict" instead, and the panel adds that the results are on the server but "won't count toward a verdict". The picture shows that case.

![The finished loop window, for a loop that did not start from a fresh restart](images/baseline/finished.png)

It also says "All results are in. Safe to install or restore." once every result has reached the server. That is your cue to install the software, or take it off again. If some are still waiting because the server could not be reached, it says so, and they are sent the next time the server answers.

Keep the same version of Benchy until both sides are done. If Benchy updates between the two sides, the loops were measured with different tools and can not be compared. The same goes for Windows updates. A loop with automatic restarts says this on the last panel, and a by-hand loop says it in the list of next steps after the last loop without the software.

A loop can also end early. The message says why: "2 failures in a row", "the practice run failed in 7-Zip Compression", "it ran out of time (24 hours)", "a test couldn't be installed", "Benchy stopped unexpectedly", "Benchy was updated in the middle of the loop", "the suite changed in the middle of the loop", "it reached its limit of restarts", "the PC stayed locked", "the server canceled it" or "it was cancelled". In each case the iterations that finished are saved and on the server, and the PC will not restart again. Editing the suite on the server while a loop runs does not change the running loop, which keeps the copy it started with.

## Reading the results on the server

The loops you run show up on your Phoromatic server within seconds of pressing Start, under **Results**, **Loops**. Each loop gets a number ("Loop 32").

![The Loops list on the server](images/baseline/server-loops-list.png)

The list shows the PC, the suite, the side and label, one square per iteration (green for counted, red for failed) and the state:

| State | Meaning |
|---|---|
| Running | The loop is going. |
| Waiting for sign-in | A restart loop is at the Windows sign-in screen. |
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

## Compare without and with

Once both sides have finished, the server can put them side by side. Open one of the finished loops (**Results**, **Loops**, then the loop) and press **Compare without and with**. The button shows on any loop that has ended.

![A finished loop with the Compare without and with button](images/baseline/server-loop-page.png)

The page opens as "Without and with". The server looks at the loops on the same PC, with the same tests and the same way of restarting. Every loop marked Without goes on the "without" side, and the loops marked With that carry the same label as the newest With loop go on the "with" side. If you want something different, use the picker at the bottom of the page, described below.

![The comparison page](images/baseline/compare-page.png)

### What the page shows

**What is compared** lists the loops on each side, with the label of the "with" loops, and how many restarts count on each side. A loop that is still running is counted for the runs it has finished so far, and the page says so.

**What differs** lists, as plain facts, anything that was not the same on the two sides: for example "Power plan changed: Balanced to Best performance", "AC adapter unplugged", "Windows build changed", or "Graphics changed". The page shows this list and does not draw a conclusion from it. The section is left out when nothing differs.

**One block for each of the first three tests** of the suite, each with one line:

> Slower by 22% (20 to 23)

or "Faster by ...". Below it are the two averages, "Without 49,541 MIPS (3 restarts). With 38,885 MIPS (3 restarts).", and a chart with one dot for each restart on each side (circles for without, diamonds for with) and a short bar at each side's average.

Here is what the numbers are:

| On the page | What it is |
|---|---|
| One dot | One restart. The scores of the runs after that restart are averaged into a single number, so a restart counts once however many runs followed it. |
| The average | The average of those numbers over all the counted restarts of that side. |
| The percentage | How far the "with" average is from the "without" average. A higher score is better for some tests and a lower time is better for others, and "slower" and "faster" follow that. |
| The two numbers in brackets | The 95% range of the percentage, worked out from how much the restarts differ from one another. It needs at least two restarts on each side. With fewer, the percentage shows alone. |

The page gives the percentage and nothing else. It does not say whether a result is good, bad or large enough to matter. That is for you to decide, and the dots show how far apart or close together the restarts were.

**More scores** lists the rest of the suite's tests in a table, with the average without, the average with and the same "Slower by" or "Faster by" line.

**Usage** is shown when the loops recorded what the PC was doing (see [Record what the PC is doing](#record-what-the-pc-is-doing)). It lists the usage readings, such as CPU and memory, as the PC reported them, without and with, and no percentage. A reading recorded on only one side says "Recorded on one side only".

**Watched programs** is shown when you gave a list of programs to watch. For each entry it lists CPU, Memory and Disk written, without and with: the average, then the lowest and highest over the restarts, and how many restarts that covers, for example "29.43 % (29.02 to 29.86, 3 restarts)". Entries are shown by number, "Watch entry 1", in the order you wrote them, because the list of names stays on the PC. Disk written is the amount the program wrote to disk during the runs. A reading with no data on one side says "Recorded on one side only", and one with none on either side says "Not recorded".

**Left out of the numbers** lists each run that was not counted, with its loop, its iteration, the side and the reason, for example "The run failed.", "It did not start right after a restart." or "AC adapter unplugged during this run.". The practice run is never counted and is not listed.

### Pick the loops yourself

At the bottom, **Pick the loops** lists every loop on this PC with the same tests, with when it started and which side it was marked with. For each one choose **Without**, **With** or **Leave out**, then press **Compare these loops**. Use it when you ran a side twice and want to look at one run only, or when a loop was marked wrongly. **Start over** goes back to the page's own choice.

Loops that ran on another PC, ran a different list of tests or restarted the PC the other way (by hand or automatically) are listed greyed out, with the reason, and can not be chosen. If your "with" loops carry different labels, the page notes that they may not be the same software.

If a loop was started from a schedule, nobody said at the PC which side it was. An administrator marks it. See [Baseline mode: suites, the Loops pages and Unattended PCs](../admin-guide/baseline-mode.md#marking-a-loop-and-the-comparison-page).

### Checking the watched programs

If you gave a list of programs to watch, Benchy checks it before each iteration. A loop on the "with" side pauses if none of the watched programs is running, and a loop on the "without" side pauses if one is. The loop window names the entry by number and says what to do, for example:

> This loop is for the PC with the watched software, but none of it is running (watch entry 1). Start it, or check the entry for a typo, and the loop carries on by itself. Or cancel the loop.

> This loop is for the PC without the watched software, but some of it is running (watch entry 1). Stop it, and the loop carries on by itself. Or cancel the loop.

The server's loop page shows the same reason as "None of the watched software is running on the PC, and this loop needs it running." or "Some of the watched software is running on the PC, and this loop needs it stopped."

## What this does not do

- Benchy never signs in for you. Every restart ends at the sign-in screen until someone signs in, so a loop that restarts the PC needs a person at the PC for each restart, whether you started it or the server did.
- A loop started from the server needs the box in Settings switched on, a person signed in at that moment, and the Benchy app's own agent. PCs with an Unattended agent are not offered scheduled restart loops. A schedule that holds a Baseline mode suite without restarts runs it once, as an ordinary run.
- Automatic restarts are for Windows. On Linux, only loops without restarts are available, and the by-hand way is the only one.
- It does not run over Remote Desktop.
- It does not interpret the numbers. The comparison page shows the percentage and the range, and what they mean is up to you.
