# Settings, and fixing "paired twice"

Benchy's desktop client has a Settings page where how the app looks, the server agent, the engines, uploads and clean-up live. This page is for someone at a Windows desktop who has paired the machine with a Benchy server and wants to change how it behaves, answer a scheduled test that is waiting for approval, or repair a machine that Benchy says is paired twice. By the end you will know what each Settings page does, what the band at the top of the Benchy window means, and how to fix a double pairing. It covers desktop client 0.22.0 and engine 0.21.0, the versions in the Windows installer that goes with Benchy 0.25.0.

If you have not paired the machine yet, start with [Pair this machine](pair-this-machine.md). The pairing form is on the Server agent page of Settings.

## Open Settings

Settings is a page of the main Benchy window, not a window of its own. The rail at the left stays where it is, and a list of the five settings pages sits beside it. There are four ways in, and each opens Settings on the page it names. The same works from a command line: `BenchyClient --settings` opens Settings on the **Server agent** page, and `--settings=PAGE` opens another page. If Benchy is already running, it brings its window forward and opens the page there.

- Click **Settings** at the bottom of the rail.
- Right-click the tray icon and choose **Settings...**. That opens the **Server agent** page.
- Click the server chip in the status bar along the bottom (it reads "Not paired", "Server: idle" and so on), or **Details** beside it. Either opens the **Server agent** page.
- Click the engine at the right of the status bar (for example "Benchy native 0.21.0"). That opens the **Updates** page.

![The status bar along the bottom of the window](images/client/status-bar.png)

There is no OK button: a change takes effect as soon as you make it. A small amber dot beside a page name means that page wants a look.

## The five pages

| Page | What it is for |
|---|---|
| General | How Benchy looks (System, Dark or Light), whether it brings its window forward for an approval, **Only show tests for this OS**, and whether the **Build** page for writing tests is shown. |
| Server agent | The server agent: its state, whether it runs at the desk or unattended, starting at log on, and pairing. |
| Updates | Which engine runs tests from the window, engine updates from your server, and the signed test catalog. |
| Results and uploads | Where results are kept, what gets uploaded after a run, and what is waiting. |
| Reset and uninstall | Everything Benchy has on this computer, with buttons to reset the server agent or uninstall. |

### General

**Appearance** has three choices. **System** follows your computer's light or dark setting. **Dark** and **Light** stay as they are. The moon (or sun) button at the bottom of the rail is a shortcut: it flips the look between dark and light, and Benchy remembers your choice from then on, even after a restart. Choose **System** here to follow Windows again.

![The General page, with Appearance set to Light](images/client/settings-general.png)

![The Run tests page in the dark look](images/client/dark-theme.png)

**Bring the window up when a scheduled test needs me** controls what happens when an approval starts (see [The alert band](#the-alert-band)). With it on, which is the default, the taskbar button flashes and a hidden window comes forward behind the one you are using. Off, the taskbar button only flashes. The same box is on the Server agent page. **Only show tests for this OS** hides tests that cannot run on Windows from the Run tests page. **Show test authoring (Build in the sidebar)** puts **Build** in the rail, for people who write their own tests (see the [application test guide](../app-test-guide/index.md)). It is off until you turn it on.

### Server agent

![The Server agent page of a paired computer](images/client/settings-server-agent.png)

The top of the page lists the facts: the state, the server, this computer's name and when it was paired, the engine, and what the agent runs as, under **Runs as** ("from this app's tray" or "a Task Scheduler task at log on, as administrator"). On a machine set up to run unattended the facts also show **Set up by**, the account and the date. Under that:

- **How it runs** has two choices. **At the desk** runs the agent while you are logged in, and before each test that needs administrator rights Benchy asks you in the window and Windows asks once more. **Unattended** starts the agent at log on as administrator and runs administrator tests you accepted with nobody at the desk. Other tests still run as a standard user. **Set up unattended...**, **Update it to ...** and **Stop running unattended...** each ask Windows for permission once. [Pair this machine](pair-this-machine.md#running-without-asking-unattended) explains the unattended setup. For a bench machine, use a dedicated local account. Unattended starts at that account's log on, and it does not work on machines where a privilege-management tool hands out administrator rights; see the page above.
- **Scheduled loops** has one box, **Benchy may restart this PC for scheduled loops**. It is off until you switch it on, and it only changes at this PC's own screen. When it is on, your server can start a Baseline mode loop that restarts this PC, while you are signed in; a window opens first and you can cancel. The box is not shown while the machine runs unattended. [Loops started from the server](baseline-mode.md#loops-started-from-the-server) explains what happens.
- **Startup** has **Start the server agent when I log in** and **Bring the window up when a scheduled test needs me**. While the machine runs unattended, the first is off, because the unattended task starts the agent.
- **Pairing** holds the pairing form itself: on a machine that is not paired it is open, with the list of servers on your network, a box for the join code or pairing string, and **Pair**. On a paired machine, **Pair with a different server...** opens the same form and **Forget this server...** asks before it forgets. While the machine runs unattended both are off, **Pair** is off too, and the line "The unattended agent holds this computer's pairing. Stop running unattended first." stands beside them. [Pair this machine](pair-this-machine.md) walks through the form.
- At the bottom, **Start server agent** or **Stop server agent**, **Cancel server job** (only while a server job is running), and **Copy details**, which puts the agent's state on the clipboard as text, handy for a bug report.

If the engine on this computer cannot run the server agent, the page says "This engine can't run the server agent."

### Updates

![The Updates page, with the two engines and the Engine updates card](images/client/settings-updates.png)

Benchy has two engines, the native one and the older PHP one, which is frozen. A computer that has never used the PHP engine shows only the native engine here, with a **Check again** button, and there is nothing to choose between. A computer that has used the PHP engine shows both, whether each is ready and where each is, and lets you choose which one runs tests from the Benchy window; **Check both again** looks again. Switching while tests are queued asks first, because the queue belongs to the engine that built it. On a computer with both, the page also says that the server agent always uses the native engine, and that switching here does not touch it or its pairing. [The PHP engine is hidden for new work](../admin-guide/php-engine.md#on-the-desktop-client) explains how a computer decides which of the two it is, and how to change that.

Under each engine is a line that says whether it has everything the app knows how to use: "Everything the app uses is there.", or "Missing:" and a list. An older client showed "Missing: private-repo-refresh" under Benchy native, and that was expected. It is the PHP engine's command for reloading its private test repository; the native engine gets its tests from the signed catalog and has no such command. Nothing was broken, and there was nothing to install.

The page also has an **Engine updates** section. When the server you are paired with has been given a signed engine that is newer than yours, it says so and offers **Update to ...**; **Update all** also brings up the other parts Benchy relies on, and **Update after this run** waits for a running test to finish first. **Check for a newer engine** asks the server again. Nothing is changed while a test is running.

The same section also lists component updates: a newer desktop client or newer Benchy program files that your server has been given. They need a current engine on this computer, and **Update all** installs them with the engine. The window closes and comes back by itself when it is done, and nothing starts while a test is running. If something goes wrong, the computer is put back as it was.

Which engines a computer shows: a computer that has never used the PHP engine starts on the native engine and does not offer the PHP one. A computer that has used it keeps both, and the client never switches it from the one it is on. "Used it" means the PHP engine is the one in use, a path to it is saved, or the `~/.benchy` folder (`.benchy` in your user folder on Windows) holds installed tests or results. Whatever you pick on this page is saved and always wins. To show or hide the PHP engine yourself there is one key in the client's settings file, described in [The PHP engine is hidden for new work](../admin-guide/php-engine.md#on-the-desktop-client).

### Updates on Linux

On a Linux desktop that runs the AppImage and is paired with a Benchy server, **Update all** also brings the Benchy app (the AppImage itself) and the PHP engine up to date, as long as the server holds a Linux components bundle and this computer has engine 0.16.0 or newer. The PHP engine needs root, so Benchy shows one administrator password prompt for it. That one prompt covers it whether Benchy's files came from the `.deb` package or from `install-sh`. The app is replaced in place without a prompt. The Updates page names the two pieces "Benchy app" and "Benchy PHP engine". A computer that does not use the PHP engine is not offered it here, and a computer that already has its files still gets their updates.

When it finishes, the page says "Benchy was updated." If the app itself was replaced, it adds "Restart the app to use the new version." and offers **Restart now**.

Two things can go differently:

- **You close the password prompt.** The PHP engine stays as it was and is offered again next time. The page says "Cancelled; nothing changed." if nothing was installed, or "Part of the update was done; the rest is below." if the app was updated anyway.
- **No password prompt is available**, for example on a desktop without a polkit agent. The page says that no password prompt is available here and shows the exact `sudo` line to run in a terminal.

Nothing is installed while a test is running. If another update is already under way, the page says Benchy is busy and to try again in a few minutes.

Some Linux machines are not covered. A headless machine (no desktop client) updates the PHP engine by hand with `sudo apt install ./benchy_<version>_all.deb`, as described in [Installing Benchy](install.md); its native engine still updates itself. A desk on a client older than 0.18.0 cannot use the new channel, so download the current AppImage (`BenchyClient-0.19.0-x86_64.AppImage`) from the release page once by hand; later updates then arrive through **Update all**. A machine with no Benchy tree at all is not offered the PHP engine this way: the banner at the top of the window installs it the first time.

### Signed catalog

With the native engine chosen, the **Signed test catalog** section shows the catalog this computer holds and has three buttons: **Check for a newer catalog**, **Import a catalog file...** (a `benchy-catalog-*.zip`) and **Reset to the built-in catalog...**. The reset warns that it also forgets which catalog keys and versions were retired, so an old or stolen-key catalog could be accepted again until a current one arrives.

### Results and uploads

![The Results and uploads page](images/client/settings-results.png)

**Saved results** shows how many native results are saved and when the oldest is from, with **Open results...** and **Show the folder**. **After a run here** has one box, **Upload to `<server>` when a run finishes**, which sets what the Run dialog starts with; you can still change it for a single run. **Waiting to upload** lists results that have not been sent, each with the reason, and **Upload now** (or **Upload all now**) sends them. **Naming** sets the default identifier for a run; blank uses the computer name. Runs the server agent does for a schedule always upload, whatever is set here.

### Reset and uninstall

This page is covered in [Resetting and uninstalling](reset-and-uninstall.md).

## The alert band

When the server agent is waiting on you, a band appears across the top of the page. It does not matter whether the tray icon is visible. Only one band shows at a time; the most urgent one wins.

| The band says | What it means | Buttons |
|---|---|---|
| A scheduled benchmark needs administrator approval | A schedule holds a test that needs administrator rights, and the server agent is waiting for you. | **Not now**, **Review and approve...** |
| A scheduled benchmark needs you to accept a test once | A schedule is held until you accept a test version on this computer. | **Later**, **Review and accept...** |
| This computer is paired twice | See [below](#fix-a-computer-that-is-paired-twice). | **Fix in Settings...** |
| The server agent stopped on its own | The agent stopped and nobody asked it to. | **Start**, **Pair again...** |
| A scheduled benchmark was put off | You did not answer an approval in time. **Ready to run now...** lets the next run of that schedule go straight to Windows' prompt, for one run. | **Dismiss**, **Ready to run now...** |

The approval band counts down the minutes you have left, in red under five minutes. **Review and approve...** opens the Approval dialog described in [Pair this machine](pair-this-machine.md#asking-you-at-the-desk). **Not now** declines at once, and the server holds the run for later.

When an approval or an acceptance starts, the taskbar button flashes. If the Benchy window was hidden in the tray or minimized, it comes forward behind the window you are using. Benchy never takes the keyboard focus, so typing in another program is not interrupted; click the Benchy button on the taskbar to answer. The tray balloon still appears too.

Along the bottom of the window, the status bar shows the agent's state, the server, whether it runs at the desk or unattended, and **Details**, which opens the Server agent page. During an approval it also shows **Approve...**, and when the agent is stopped, **Start**. On the Run tests page, the **Rights** column marks a catalog test "runs as administrator" or "standard", so you know before you queue it that Windows will ask.

## Fix a computer that is paired twice

A machine is "paired twice" when an unattended setup from earlier is still on it and your own account was then paired again afterwards. Both hold a pairing for the same system, and only one of them can take jobs, so Benchy stops the agent and shows the band "This computer is paired twice". Until you fix it, you cannot set up or stop the unattended agent either, and a command line `agent run` or `agent setup-elevated` is refused with "This computer is paired twice."

With an engine too old to know the fix, the page says "Update Benchy to fix this here."

1. Click **Fix in Settings...** in the band, or open **Settings**, **Server agent**.
2. Under **This computer is paired twice**, read the two pairings in the list. Each shows its server, the name of the system, and when it was paired or set up. The unattended one also shows the account it runs as. The newer pairing is already selected.
3. Choose the one to keep. Usually that is the newer one, since it is the one you paired on purpose.
4. Press the button under the list. Its name follows your choice.
   - **Keep this account's pairing** removes the unattended setup: its task, its protected folder and its copy of the pairing. The agent then runs from the tray, at the desk. Windows asks for permission once.
   - **Keep the unattended agent** forgets this account's pairing. The agent then runs unattended. No prompt is needed.
5. If Windows asks, say yes. If its prompt does not come to the front, look for its blinking button on the taskbar.
6. The page lists what was removed and names anything it could not remove. When it ends, the pairing form or the mode choice is back.


Nothing changes on the server. Both pairings belong to the same system there, so the server's list stays as it is. If you decline Windows' prompt, nothing changes at all and the page says "The administrator approval was declined. Nothing changed." You can press the button again.

A **Found** list below the two pairings shows what Benchy found on the computer, so you can see what each choice would remove. If the repair leaves something behind because a file is in use, it is listed with the reason and removed at the next restart when possible.

If the repair button is missing, the engine is too old for it. At a command prompt the same fix is `benchy-engine --json agent reset --keep user` or `benchy-engine --json agent reset --keep unattended`, which mean the same as the two buttons. 