# Baseline mode: suites, the Loops pages and Unattended PCs

Baseline mode runs a suite of tests many times on one PC, restarting the PC between runs, so that you can tell what a piece of software costs that PC. People run the loops at the PC; you, the administrator, build the suites that allow it, read the loops on the server, and look after the one thing it disturbs: a PC that also runs the Unattended agent. This page is for administrators of the Phoromatic server and of test PCs. It shows how to build a Baseline mode suite, where the loops appear, and what a loop that restarts the PC does to a PC with an Unattended agent, which you need to know before anyone starts one. If you want the person's side, hand them [Measuring what a program costs your PC: Baseline mode](../user-guide/baseline-mode.md).

This page covers **Benchy 0.26.0**, with **engine 0.22.0** and **desktop client 0.23.0**, and the matching server. The 0.26.0 installer puts engine 0.22.0 on a PC; a PC that is already paired gets it when you import the 0.22.0 engine bundle on the server and people press **Update all** (see [Engine updates from the server](catalog.md#engine-updates-from-the-server)). Loops that restart the PC work on Windows only.

## Build a suite with Baseline mode

Baseline mode is a setting on a suite. A suite without it behaves exactly as before.

1. Open **Tests**, then **Build a suite**, and build a native suite as usual (see [The signed test catalog](catalog.md#suites-of-catalog-tests)).
2. In the box beside the suite's tests, tick **Baseline mode**.
3. Set the numbers.
4. Press **Save suite**.

![The Baseline mode box in the suite builder](../user-guide/images/baseline/server-builder-box.png)

| Setting | Range | Default | What it does |
|---|---|---|---|
| **Iterations** | 1 to 20 | 3 | How many times the suite runs and counts. With restarts, there is one more, uncounted practice run. |
| **Cooldown between tests** | 0 to 10 minutes | 1 | The pause between tests, and between iterations in a loop without restarts. |
| **Restart before each iteration** | on or off | off | Whether Benchy restarts the PC before every iteration. |
| **Wait after a restart** | 5 to 30 minutes | 10 | How long testing waits after the latest of: start-up, an update of Benchy, a wake from sleep, or, after an automatic restart, Benchy carrying on after sign-in. Shown when restarts are on. A loop restarted by hand always waits 10. |

Some things worth knowing:

- A restart that the loop itself asked for counts however long the sign-in takes: an iteration is not left out because the PC waited at the sign-in screen. A restart the loop did not ask for counts only if Benchy carries on within an hour of start-up; the settle wait that follows may run past the hour.
- Only an **account administrator** can tick **Restart before each iteration**, or save a change to a suite that has it on. The box is greyed out for anyone else. Each such save is written to the audit.
- A suite with restarts starts at 3 iterations, the same as one without. Each iteration costs a restart and a sign-in, so raise the number only when you mean it.
- Two failed iterations in a row, or running past 24 hours, ends a loop. These are fixed; the builder says so.
- Changing only the Baseline mode settings of a suite raises its revision, but a person who had already confirmed the suite does not have to confirm it again if its tests are the same.
- A loop that is already running keeps the copy of the suite it started with, so editing the suite does not change it.
- A suite with restarts can be started by a person at the PC or by a schedule (see [Scheduling a restart loop](#scheduling-a-restart-loop)). A schedule that holds a suite without restarts runs it once, as an ordinary run, and the builder says "With restarts, a schedule starts the loop at the PC. Without them, a schedule runs this suite once, like any other suite."
- A suite with restarts needs a Windows PC. On Linux the PC offers the suite as a loop without restarts only.

A suite does not decide whether the usage meter runs. The person starting the loop does that at the PC. A suite that contains `benchy/quiet-window` records whole-PC numbers anyway, through that test's own settings.

### Microsoft Office and Edge

A loop records the Windows build, the power source and mode, and whether the screen was locked. It records the installed Microsoft Office and Edge versions only for a suite where a test says it uses them. A test says so with a flag in its entry in the signed catalog, so a new test that opens Office needs no new Benchy release, only a new catalog. This matters because Edge updates itself often, and a loop of tests that never open a browser should not be thrown out because the browser updated.

## Scheduling a restart loop

An account administrator (level 1) can put a suite with **Restart before each iteration** on a schedule. Add the suite to a schedule as you would any other. At the schedule's time the server asks each PC on it to start the loop, once. The person at the PC decides whether that is allowed, and each restart still ends at the sign-in screen until someone signs in. Benchy never signs in for anyone and never stores a password, so nothing here runs overnight by itself: someone has to be at the PC for each restart (see the user guide's [Loops started from the server](../user-guide/baseline-mode.md#loops-started-from-the-server)).

The rules:

- **Only a level 1 administrator** can add a restart suite to a schedule or press **Run Now** on it. The change is written to the audit.
- **The restart suite gets a schedule of its own.** A start is one loop, so tests beside it would never run. If a schedule holds the restart suite and anything else, its PCs are held with "give the suite that restarts the PC a schedule of its own".
- **The PC must be a desk PC whose person has allowed it.** The person switches on **Benchy may restart this PC for scheduled loops** in Settings, Server agent. It is off by default and can only be changed at the PC.
- **A start has 1 hour.** If nobody takes it up within an hour of its time, it is shown as **Not started** and is not tried again.
- **A PC takes at most one server-started loop every 20 hours.**
- **A loop started from the server never signs other people out.** It pauses until they sign out and someone presses **Continue**.
- **Unattended PCs are not offered scheduled restart loops.** They are held with "needs the Benchy app's agent (desktop mode)". A loop someone starts by hand on such a PC still signs the agent's account out; see [Unattended PCs](#unattended-pcs).

### Why a PC is held

A schedule page lists each PC it could not give the start to, as "*schedule name*: *reason*." Each reason has one fix.

| Reason | Fix |
|---|---|
| give the suite that restarts the PC a schedule of its own | Move the restart suite onto its own schedule. |
| not on a test bench | The PC is in a bench session. Finish the session first. |
| needs the Benchy app's agent (desktop mode) | The PC's agent runs Unattended, or the Benchy app isn't running its agent. Scheduled restart loops need a desk PC. |
| needs a newer Benchy app and engine | The minimum is engine 0.20.0 with desktop client 0.21.0. Update the PC to the current release, which is what we recommend: engine 0.22.0 and client 0.23.0. |
| switch on 'Benchy may restart this PC' at the PC | Ask the person at the PC to switch the box on in Settings, Server agent. |

### What the schedule page tells you afterwards

A **Loop starts** table on the schedule lists each start, the PC and what happened: "Loop started" (with a link to the loop), "Waiting" while it is being held, or "Not started" with the reason. The reasons include nobody being signed in within an hour of the start time, the PC needing a newer Benchy, and the PC turning it down: the box being off, someone else signed in, a loop already open, or one already started in the last 20 hours.

### Following and canceling the loop

Under **Results**, **Loops**, the loop shows "Started <time>" and a **Schedule** row, "Started from schedule <name>". (If the schedule was deleted, the row is gone and the page says "by a schedule" after the time.) After a restart the loop shows **Waiting for sign-in** with "Waiting for someone to sign in at *PC* since *time*. Ends by itself at *time*." If nobody signs in before the limit, it shows **Ran out of time**.

**Cancel loop** on the loop's page is for account administrators at level 1 and 2. The PC hears it the next time it talks to the server, so **a cancel isn't heard while the server can't be reached**; the loop then carries on until its 24-hour limit or until someone cancels it at the PC. A PC whose engine is older than 0.20.0 can't hear a server cancel, and the page says "Cancel this loop at the PC: its Benchy engine can't be canceled from the server." The loop shows **Cancel asked** until the PC answers, then **Canceled**.

## Reading the loops on the server

**Results**, then **Loops**, lists the loops of the account, newest first, with the PC, suite, side, label, one square per iteration and the state. Opening one shows each iteration, whether it counts, and a box of facts about the PC. The user guide's [Reading the results on the server](../user-guide/baseline-mode.md#reading-the-results-on-the-server) walks through both pages, and you will see the same pills and messages there.

Three messages matter to you:

- **No word since ...** means the server has heard nothing from the PC for 30 minutes. It may be off, asleep or offline, or the PC may be waiting at a sign-in screen after a restart.
- **All results are in. Safe to install or restore.** appears only when the loop has ended and every finished iteration has its result stored. Tell people not to install the software, or remove it, before they see it.
- **Still waiting for N results.** The loop ended, but results are still on the PC. They arrive when it is next online.

A loop is shown within seconds of being started, because the PC reports to the server at each change and every five minutes. That report is accepted from a PC's upload-only credential too, so it works on a PC with an Unattended agent, where the person's own copy of Benchy has nothing else. Reports carry fixed reason codes, and the server writes the sentences. No text a person typed, such as the label or a watched program, is sent in a report.

The loop commands, events and report calls are in the reference: see [`json-events.md`](../json-events.md).

## Marking a loop, and the comparison page

A loop started at the PC records its side (Without or With) and its label, because the person typed them. A loop started by a schedule has neither, and it shows **Not marked**. Open the loop under **Results**, **Loops**. On a loop a schedule started, an account administrator sees a **Mark this loop** box with a **Side** (Not marked, Without the software, With the software) and a **Label** of up to 200 characters. Press **Save**. Each change is recorded in the account's audit log as "Loop marked Without or With". A loop that is not marked is not in the comparison unless someone picks it by hand.

A finished loop has a **Compare without and with** button that opens the comparison page. The user guide's [Compare without and with](../user-guide/baseline-mode.md#compare-without-and-with) explains the page: the percentage and its range for each test, what differs between the sides, the watched programs' own use, and the runs left out. Anyone who can see the loop can open it, and opening it changes nothing. The page uses the account's own loops only.

## Unattended PCs

The Unattended agent runs tests for the server, as an account of its own, without anyone at the PC (see [Running without asking: unattended](../user-guide/pair-this-machine.md#running-without-asking-unattended)). A loop that restarts the PC is run by a person, in a different account, on the same PC. Two things follow, and the second is the one to tell people about.

Scheduled restart loops are not offered to PCs whose agent runs Unattended (see [Scheduling a restart loop](#scheduling-a-restart-loop)). What follows is about a loop someone starts by hand on such a PC.

### The agent holds its jobs while a loop is open

While a loop is open on the PC, the agent takes no job from the server. A job that falls due waits on the server and starts within one poll of the loop ending. The Systems page shows the PC as "Busy with a local run: a Baseline mode loop is open".

How does the agent know, when the loop belongs to a different Windows account? While the loop's process is running, it holds Benchy's ordinary run lock for the whole PC, and the agent already respects that. The gap is the stretch between a restart and the person signing in, when no process of the loop is alive. For that stretch the loop leaves a small file in a folder every account on the PC can see, `C:\ProgramData\Benchy\loops`, and the agent reads the folder before every poll. The file is named after the person's Windows account, holds only the loop's id, its deadline and the account's identifier, and is removed when the loop carries on, ends or is cancelled. It is never left for a by-hand loop, which ends if the PC restarts.

The folder is made when the agent is set up, and again when the agent is updated or repaired:

| Where you do it | What it is |
|---|---|
| **Set up unattended…** on the Server agent page, or `benchy-engine agent setup-elevated --logon-task --user ACCOUNT` | First-time setup |
| **Update it to …**, or `agent setup-elevated --update` | Brings the protected engine to the installed version |
| **Repair permissions…**, or `agent setup-elevated --repair` | Repairs the agent's folders |

A PC with no Unattended agent has no folder and needs none. An administrator elevated prompt is needed for the three actions, as the user guide says.

### What a restart does to the accounts on the PC

A loop that restarts the PC asks Windows to restart it and to sign out everyone else. **A restart signs other accounts out, including the Unattended agent's account.** Anyone signed in loses their unsaved work. After the loop, someone must sign the agent's account back in, so that it takes jobs again.

This is how it is designed, because the agent's own account is signed in whenever it is running (it starts at log on), and Windows would otherwise refuse every restart after the first. The loop's own account is never forced: a program of the person running the loop that has unsaved work still holds the restart, and the loop pauses with a message.

What to do about it:

- **Tell people at a shared PC** to save their work and sign out before starting a loop. The countdown in the client warns when another account is signed in, but it cannot ask for their permission.
- **Plan for the agent.** After a loop ends, check the Systems page. If the PC still shows as offline or idle with no recent poll, sign the agent's account in (at the PC, or over Remote Desktop and disconnect rather than sign out) and it picks up the jobs that waited. Benchy never signs an account in, so the agent's account stays out until a person signs it in.
- **Do not run a loop at a time the agent has a job** you care about. The job waits, but it does not run until the loop is over.

### The agent must be new enough

A loop that restarts the PC needs an Unattended agent whose engine is **0.19.0 or newer**. An older agent does not read the folder, so a job could start in the gap after a restart and run while the PC was supposed to be idle. Benchy therefore checks at the start of a loop, and again before every restart, and refuses when the agent is older or its `loops` folder is missing:

> This PC's Unattended agent is too old for a loop that restarts the PC, or its loop folder is missing. Update the Unattended agent, or run its repair, then check again.

To fix it, open the PC's Settings, **Server agent**, and press **Update it to …** (the agent's engine is the protected copy, which Benchy's own update does not touch unless you ticked **Update the unattended agent too**), or **Repair permissions…** if the agent is already current but the folder is missing. A rolled-back agent counts as too old. A by-hand loop is not affected, because it never restarts the PC.

A loop that restarts the PC also will not start when Benchy itself is running as administrator on a PC with an Unattended agent: "Benchy is running as administrator, and a loop that restarts this PC can't run that way. Close Benchy, open it the usual way, then start the loop." The file would belong to Administrators, and the agent would skip it. And if Benchy cannot make its file, the loop pauses before restarting: "Benchy couldn't make the file that tells this PC a loop is open, so it didn't restart. Run the Unattended agent's repair, then press Continue. Or cancel the loop."

### Clearing a stuck marker

If a loop crashed after a restart and nobody signed in to cancel it, the file stays and the agent waits until the loop's deadline, which is at most 24 hours. The usual fix is to open Benchy in that person's account, which finds the loop and ends it, or cancel the loop there. As an administrator you can also remove the file yourself, from an elevated prompt:

    del C:\ProgramData\Benchy\loops\S-1-5-21-....json

The file is named after the account's identifier. Resetting the agent's data removes the whole folder.

## What loops cannot do on a PC like this

- They cannot be continued over Remote Desktop. A loop that restarts the PC is not supported in a Remote Desktop session, and a loop that comes back from a restart into one is refused: "Baseline mode can't run over Remote Desktop. Sign in at the PC itself."
- They need the installed Benchy, not an unpacked download, because Windows will not start a downloaded program after a restart.
- They need a person to sign in to the loop's account after each restart. Benchy never signs in for anyone and never stores a password, and the loop waits at the sign-in screen for up to its 24-hour limit.
