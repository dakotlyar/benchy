# Installing Benchy

Benchy runs from a folder, so installing it is mostly a matter of getting PHP on the machine and putting the folder somewhere sensible. This page covers Linux and Windows, and ends with a quick check that it works. On Ubuntu and Debian the quickest route is the Debian package that comes with each release, so that is where the Linux section starts. It covers Benchy 0.21.0.

## Before you start

You need a copy of Benchy 0.21.0. On Ubuntu and Debian that is the package `benchy_0.21.0_all.deb`. On other Linux systems it is a folder (or archive) containing the files `benchy` and `install-sh`. On Windows it is the installer `Benchy-Setup-0.20.0.exe` from the 0.20.0 release (0.21.0 changed only the server), which brings the desktop client (0.19.0) and the native engine (0.17.0) with it. All of these are attached to the releases on the project's GitHub page, [github.com/dakotlyar/benchy](https://github.com/dakotlyar/benchy), under **Releases**, and that is the only place the Windows installer is published. The Linux desktop client and the Linux engine are attached to every release too (see [below](#the-linux-desktop-client)). If your network blocks GitHub, see [On a work PC](#on-a-work-pc).

You also need a few gigabytes of free disk space for the tests you download, and an internet connection the first time, because Benchy fetches its list of tests and each test's files from OpenBenchmarking.org. This is a request for files only; see [what Benchy sends out](good-to-know.md#what-benchy-does-and-does-not-send-out).

## Installing on Linux

There are two ways to install Benchy on Linux. On Ubuntu and Debian, use the package: one command installs Benchy and everything it needs. On any other distribution, install PHP yourself and run Benchy from its folder or with `install-sh`.

### On Ubuntu or Debian: the .deb package

The package was built and checked on a minimal Ubuntu 26.04 server with no display. It also installs on Ubuntu 24.04 and Debian 13, where only the install and `benchy version` were tried. Debian 12 has not been tried.

1. Download `benchy_0.21.0_all.deb` and `benchy_0.21.0_all.deb.sha256` from the 0.21.0 release on the [Releases page](https://github.com/dakotlyar/benchy/releases).

2. Check that the download is intact. The `.sha256` file holds the checksum the package should have:

        sha256sum -c benchy_0.21.0_all.deb.sha256

   It should print:

        benchy_0.21.0_all.deb: OK

3. Install it with `apt`, giving the path to the file:

        sudo apt update
        sudo apt install ./benchy_0.21.0_all.deb

   Keep the `./` in front of the name. It tells `apt` this is a file and not the name of a package in the archive, and it lets `apt` fetch whatever else the package needs. On a brand-new server, run `apt update` first so that `apt` knows what is available.

4. Check that it works. Do this as yourself, not as root:

        benchy version

   The first command you run fetches Benchy's list of tests, so it prints a long list of tests before the version. It ends with:

        Benchy v0.21.0

What the package brings with it depends on what `apt` is allowed to add.

**A normal install** pulls in PHP and the PHP extensions Benchy uses, a compiler toolchain (`build-essential` and `pkgconf`, because most tests are built on your machine), the archive tools (`tar`, `gzip`, `bzip2`, `xz-utils`, `unzip`) and CA certificates. It also brings four recommended extras:

| Package | What you get from it |
|---|---|
| `php-sqlite3` | The database the Phoromatic server needs. You do not need it to run tests. |
| `php-gd` | PNG and PDF graphs. The SVG graphs in the result viewer do not need it. |
| `pciutils` | `lspci`, so Benchy can name your graphics card, chipset and network card. |
| `iproute2` | The `ip` command, which Benchy uses when it describes the network. |

On a fresh Ubuntu 26.04 container this added 205 packages in all, counting PHP itself and the compilers.

**A lean install** leaves the four extras out:

    sudo apt install --no-install-recommends ./benchy_0.21.0_all.deb

On the same fresh container this added 111 packages. Tests install and run the same way. What you lose is PNG and PDF graph export, the server's database support, and some detail in `benchy system-info`: the graphics line shows only the kernel's name for the display (for example `amdgpudrmfb`), and the chipset, audio and network lines are missing. If you want any of these later, install the package from the table, for example `sudo apt install php-gd`. `php-gd` is the only package in the list that brings in any X11 libraries, and those are shared libraries only, not an X server or a desktop.

The package never starts anything. It puts the Phoromatic server's and the server agent's systemd service files in place but does not enable or start them, so installing Benchy runs nothing until you ask for it. Setting up a Phoromatic server is a job for an administrator, and it has a package of its own, `benchy-server`; the [administrator's guide](../admin-guide/new-server.md) walks through it, and you do not need it to run tests or to pair a machine with someone else's server. To remove the package, run `sudo apt remove benchy`. Your settings and results are in your home folder and stay. To upgrade, install the newer `.deb` the same way.

The release carries a second package, `benchy-server_0.21.0_all.deb`. It is for the one machine in a house that runs the Phoromatic server, and it is not needed on a desktop or on any machine that only runs tests or is paired with a server. It adds a service user, the server's settings and a setup command; the [administrator's guide](../admin-guide/new-server.md) explains it.

#### Headless machines

A headless machine is one with no display session and no graphics hardware Benchy can see, meaning no render node under `/dev/dri` and no NVIDIA device. A plain server is headless, and so is a container unless a graphics device has been passed in to it. When a test needs system packages, Benchy also installs a short list of general tools. On Ubuntu and Debian that list would include the OpenGL and Vulkan information tools (`mesa-utils` and `vulkan-tools`), which on a server pulled in around 130 packages of GTK, Mesa and Wayland libraries that nothing would use. Benchy leaves those two out when the machine is headless. Installing `pts/sysbench` on a minimal Ubuntu 26.04 container added 15 packages: the build tools it lists (`build-essential`, `autoconf`, `libtool`, `libaio-dev`) and `unzip` and `apt-file`, with their libraries.

A desktop you reach over SSH still counts as a desktop, because its graphics hardware is there, and it still gets the tools. If a machine does have a display but Benchy cannot see its graphics (a virtual machine with an emulated graphics card, say), install them yourself with `sudo apt install mesa-utils vulkan-tools`. See [When something goes wrong](troubleshooting.md#opengl-or-vulkan-details-are-missing-on-a-headless-machine).

One more thing a server needs: a normal user account with `sudo`. Benchy asks for your password whenever a test needs a system package, and it should not be run as root (see [Where Benchy keeps things](#where-benchy-keeps-things)).

### On any other Linux distribution

There is no package for other distributions yet. An RPM for Fedora and Red Hat systems has been built but has only been tried on Fedora, and only as far as installing it and running `benchy version`, so it is not released and this guide does not cover it. Use the route below.

Benchy needs only the command-line version of PHP, not a web server. The package is usually called `php-cli` or `php`. It also needs a handful of PHP extensions. The launcher prints the likely command if PHP is missing; for the common families it is:

| Distribution | Command |
|---|---|
| Debian, Ubuntu (without the package above) | `sudo apt-get install php-cli php-xml php-zip php-curl php-mbstring php-sqlite3 php-gd` |
| Fedora, Red Hat | `sudo dnf install php-cli php-xml php-json` |
| Arch | `sudo pacman -S php` |

On Debian and Ubuntu that command installs everything the package would: `php-xml` (DOM and SimpleXML), `php-zip`, `php-curl`, `php-mbstring`, `php-sqlite3` (only needed for a Phoromatic server) and `php-gd` (PNG and PDF graphs). At the end of an install, `install-sh` warns about any of the first five that is missing.

Four extensions are required: DOM, ZIP (or zlib), JSON and SimpleXML. Benchy also wants OpenSSL, because it is how it talks to HTTPS servers, including your Phoromatic server. Curl, GD, POSIX and PCNTL are recommended. Each time you start Benchy it lists any that are missing, marked `REQUIRED` or `OPTIONAL`, so you do not have to guess. Most tests are built on your machine, so you also want a C and C++ compiler and `make`.

Then get the Benchy folder (a release archive or a copy of the source) and use one of the two options below. They work on Ubuntu and Debian too, if you would rather not use the package.

#### Option 1: run it from its folder

Unpack Benchy anywhere you like and run it in place:

    cd benchy
    ./benchy version

Nothing is installed system-wide. This is the easiest way to try it. To type just `benchy` from anywhere, add the folder to your `PATH` (for example `export PATH="$PATH:$HOME/benchy"` in your shell's startup file).

#### Option 2: install it

From the Benchy folder, run `install-sh` as root to put the `benchy` command in `/usr/bin`:

    sudo ./install-sh

That puts the command in `/usr/bin/benchy`, the program files in `/usr/share/benchy/` and the documentation in `/usr/share/doc/benchy/`. If you cannot or would rather not use root, use Option 1 and add the Benchy folder to your `PATH` instead. (`install-sh` does accept a folder of your own as its first argument. It keeps everything inside that folder, but it installs the bash completion and the systemd units only for `/usr` and `/usr/local`; for any other folder it says so and skips them.) The install folder must not contain a space, `&` or `|`; `install-sh` stops with an error if it does.

If `install-sh` prints a line beginning `ERROR:`, it did not replace the `benchy` command you already had. Read the message; it is usually a folder it cannot write to.

To upgrade, unpack the new version and run `./install-sh` again. Your settings and saved results are in your home folder and are not touched.

## Installing on Windows

Run `Benchy-Setup-0.20.0.exe`. The installer works for your user account only, so it does not need administrator rights.

1. Start the installer. The first page names what it is about to do: install, reinstall, upgrade or (after a confirmation) downgrade Benchy. A new install lists what will be put on the computer. An upgrade shows a small table of what you have now and what you will have after, and says that your results, settings, installed tests and pairing are kept. If Benchy is running, a note on this page says what will be closed.

2. Click **Install** (or **Upgrade**). Windows may ask once for permission to install the Microsoft Visual C++ Runtime if it is missing or too old. Say yes. If it asks for a restart, restart and run the installer again. The next page lists the steps (checking the files, the Visual C++ Runtime, copying, adding the Start menu and log on entries, and starting both engines) as they happen, with the log behind **Show details**. On an upgrade where the unattended agent is older than the new engine, the first page has a ticked box, **Update the unattended agent too**; leaving it ticked makes Windows ask once more at the end.
3. After the install, a page titled **Connect to a Benchy server (optional)** looks for Benchy servers on your network. The search runs in the background and the page never waits for it, so **Next** is available at once; servers it finds appear as choices. Pick one, type another address (`host` or `https://host:port`) in the box, or leave **Don't connect to a server** selected and press **Next**. This only remembers a suggestion. Nothing is paired and no code is asked for here: when you open Benchy's **Server** dialog later, the suggested server is already listed, and you type the join code from the server's Systems page there ([Pair this machine](pair-this-machine.md#pair-a-machine-desktop-client)).
4. The last page says "Benchy is installed" and lists what was installed, with the native and PHP engines marked "both start". Tick **Open Benchy now** if you like, and click **Finish**. If the install failed it says "Benchy was not installed" with an exit code, what state the computer is in, and the log path; **Copy details** copies the message. An exit code of 21, for example, means the Visual C++ prompt was cancelled (see [On a work PC](#on-a-work-pc)).

For installs without a wizard, `Benchy-Setup-0.20.0.exe /S` takes `/SERVER=` to do the same thing: `/SERVER=https://server.example:39443` remembers that address, `/SERVER=none` remembers "don't connect", and `/SERVER=auto` searches after the install and remembers the server if there is exactly one (or one your administrator named, see below), otherwise it saves nothing and says why in the install log (`%TEMP%\Benchy-install.log`, or the file you gave with `/LOG=`). An invalid address, or one that starts `http://`, ends the install with exit code 2 before anything is changed. Without `/SERVER=` a silent install searches nothing and leaves any earlier suggestion alone.

An administrator who manages many Windows machines can name the server for all of them instead, with two values under `HKEY_LOCAL_MACHINE\SOFTWARE\Policies\Benchy`: `Server` (the address, `https://host:port`) and `DisableDiscovery` (1 stops Benchy searching the network, so only that server and an address a person types are used). The example file `deploy/windows-installer/benchy-server-policy.example.reg` in the Benchy source shows both. The named server is listed first and marked as set by the administrator; it is still only a suggestion, and nothing pairs without a join code or pairing string.

Benchy goes into `%LOCALAPPDATA%\Benchy`. The installer brings its own copy of PHP, the desktop client, and the native engine (in the install folder under `engine\native`, where the client finds it without being told). It adds Benchy to your `PATH` and creates two Start Menu shortcuts:

| Shortcut | What it opens |
|---|---|
| Benchy | The desktop client (see below). |
| Benchy Command Prompt | A command prompt where the `benchy` command works. |

Open a new terminal after installing, so that it sees the new `PATH`, and use `benchy` exactly as the Linux examples in this guide do. Where a Windows difference matters, the chapters say so.

Installing over an existing Benchy upgrades it and keeps your settings, your results and, if the machine was paired with your server, the pairing.

After the first install, new engines and the other parts Benchy relies on come from the server your machine is paired with, and you update them from the **Updates** page in Settings (see [Settings](settings.md)). The installer itself is for first installs. It keeps an engine or desktop client that has already updated itself past the installer's, and it refuses to replace a newer Benchy with an older one (the silent installer needs `/DOWNGRADE=1` for that). A machine that is not paired with a server keeps using the installer.

You do not have to quit Benchy first. If Benchy is running, the installer closes it and starts it again the way it was after the install: it asks the client to quit, stops a server agent that the client started, and, when the agent is in the middle of a server job, cancels the job and uploads the tests that finished first (the first page tells you which). A test running in the Benchy window is stopped and its partial result is kept. The installer waits for you only when it cannot do this safely: a `benchy.bat` console window, or a client that does not quit. Its page names what to close and keeps **Next** off until you have. A silent install closes Benchy without asking, and exits with code 3 if it cannot. [When something goes wrong](troubleshooting.md#windows) has the messages.

The engine keeps its own data (saved native results and the server pairing) in `%LOCALAPPDATA%\benchy-engine`, outside the install folder on purpose, so upgrading leaves it alone and the uninstaller keeps it unless you untick **Keep my results and settings**. If you retire a paired machine, read [Forget the server before you retire a machine](pair-this-machine.md#forget-the-server-before-you-retire-a-machine) before you uninstall.

A fresh install starts on the native engine, which runs the tests in Benchy's own catalog and does not use Cygwin. The older PHP engine, which runs the Phoronix tests (`pts/sysbench` and the rest) and the `benchy` command in this guide, needs Cygwin, a set of Unix tools that Benchy puts in `C:\cygwin64`. Windows asks for administrator approval once for that. About a hundred of the tests have Windows versions; the rest are Linux only.

Only the commands that need Cygwin set it up: installing or running a test on the PHP engine, and the `setup cygwin` command that the desktop client uses. Looking around (listing tests, `system-info`, checking the version) does not start the install, so Benchy opens at once on a fresh machine and nothing pops up behind your back.

When the client is using the PHP engine on a machine without Cygwin, its **Run tests** page shows a panel that says "Benchy needs Cygwin to run tests on Windows." It installs once, takes about two minutes, and Windows asks for administrator approval once. Press **Set up Cygwin** to start it. Press **Later** to browse the tests first: the panel folds into one line, "Cygwin isn't set up yet, so tests can't run.", with its own **Set up Cygwin** button. Browsing works either way, but Run is blocked with "Set up Cygwin first." until Cygwin is there. While the setup works, the client says that Windows asks for approval first and that, if the prompt isn't on screen, you should click the blinking shield on the taskbar. After you approve, Cygwin's own window shows its progress. When the setup is done, Benchy comes back to the front. If it does not finish, for example because you declined the prompt, the panel says "The setup didn't finish:" and why, and you can press **Set up Cygwin** again.

If Cygwin is already on the machine but part of it is missing, Benchy says which file and which Cygwin package, because Cygwin's setup counts the package as installed and will not put it back by itself. Run Cygwin's setup program again (Benchy keeps a copy as `cygwin-setup-x86_64.exe` in your Downloads folder), search for the package named in the message, choose **Reinstall**, and try again.

### The desktop client

Benchy Client is a desktop app. On Windows the installer includes it, as version 0.19.0, and the Start Menu shortcut **Benchy** opens it. The client lets you browse the tests, set a test's options, run it with a live progress bar and log, stop it, and upload the result. It does not replace the command line. It drives the same `benchy` underneath, so everything it does is stored in the same `.benchy` folder. This guide describes the command line, which does everything; the client is a friendlier way to do the "find and run" steps. Two things to know: it runs one test at a time, and trusting an HTTPS server for uploads is still done with the `benchy server-trust` command, not in the client ([the Phoromatic server chapter](phoromatic-server.md#1-trust-the-servers-certificate-once)). Pairing a machine so the server can send it work is different, and is done in the client; that is the subject of [Pair this machine](pair-this-machine.md).

The client also lives in the system tray, the row of small icons at the right of the taskbar. Closing its window does not quit it; right-click the tray icon and choose **Quit** for that. [Pair this machine](pair-this-machine.md#the-tray-icon) explains the icon, and [The Settings window](settings.md) explains the settings and the band that appears when the client needs you.

### The Linux desktop client

On Linux the client is an AppImage, a single file that you make executable and run, so it needs no installation. Every Benchy release carries it, so on the [Releases page](https://github.com/dakotlyar/benchy/releases) open the release that matches your Benchy version and download the file whose name starts with `BenchyClient-` and ends in `-x86_64.AppImage`. The `.sha256` file with the same name beside it is the checksum to check it against. Then, in the folder you saved it to (replace `<version>` with the number in the name you downloaded):

    sha256sum -c BenchyClient-<version>-x86_64.AppImage.sha256
    chmod +x BenchyClient-<version>-x86_64.AppImage
    ./BenchyClient-<version>-x86_64.AppImage

The client looks for the command-line Benchy (`benchy` on your `PATH`, then `/usr/bin/benchy`) to run tests, so install Benchy as above first. The AppImage also carries both engines and sets them up for you. The first time you run it, the native engine, `benchy-engine`, is copied to `~/.local/bin/benchy-engine`, which is what pairing the machine with a server needs. On later starts it only checks versions: an older engine is replaced by the one in the AppImage, and the same or a newer one (say, one your Benchy server has already updated) is left alone. Benchy's PHP engine lives under `/usr`, so it needs your password: when it is missing or older, a banner offers **Install**, and the system password prompt appears once, only after you press it. If you installed Benchy from the `.deb`, apt keeps that engine and the client leaves it alone. The AppImage also keeps itself and the PHP engine current: once your server holds a Linux components bundle, **Update all** in Settings, Updates installs the new app and the new PHP engine with one administrator password prompt (see [Updates on Linux](settings.md#updates-on-linux)). An older AppImage cannot do that, so download the current one by hand once. A headless machine has no client, so it updates the PHP engine with `sudo apt install ./benchy_<version>_all.deb` as above. If you would rather not use the AppImage, the engine is still attached to each release as `benchy-engine-<version>-linux-x64.tar.gz` (or `-linux-arm64.tar.gz`) with a `.sha256` file; unpack it with `tar xzf` and put `benchy-engine` on your `PATH`. The top bar shows which engine is in use ("Benchy (PHP)" or "Benchy native"). Everything about pairing is in [Pair this machine](pair-this-machine.md#linux-the-terminal-route-and-keeping-the-agent-running).

## On a work PC

Many Windows computers at work are managed: you are a standard user, a privilege-management tool (BeyondTrust Privilege Management, for example) decides which programs may ask for administrator rights, security software looks at every new program, and the network may block some sites. Benchy installs and runs for a standard user, but a few steps depend on what your company allows. This section says what you will be asked, what to ask your IT team for, and what still works if the answer is no. If your company runs the Benchy server, the person who set it up can hand you the installer and the code you need to pair.

### Getting the installer

`Benchy-Setup-0.20.0.exe` is published with the 0.20.0 release on the project's GitHub releases page and nowhere else; the Benchy server does not hold it. If your network blocks GitHub, ask the administrator of your Benchy server, or your IT team, to download the file on a computer that can, and give it to you. The release has a small `Benchy-Setup-0.20.0.exe.sha256` file beside the installer. To check the copy you were given, open a Command Prompt in the folder that holds it and run:

    certutil -hashfile Benchy-Setup-0.20.0.exe SHA256

Compare the number it prints with the one in the `.sha256` file. If they differ, do not run it; get the file again. If Windows or your security software warns about a program it does not recognize when you start the installer, that check is the way to know you have the right file; your IT team can then allow it.

### What you will be asked to approve

| Step | What happens |
|---|---|
| The install itself | Runs as you and puts Benchy in `%LOCALAPPDATA%\Benchy`. It needs no administrator rights. |
| The Visual C++ runtime | Benchy needs Microsoft's Visual C++ runtime. The installer carries a copy and runs it only if your computer's is missing or too old. Windows asks for approval once, and a privilege-management tool may ask for its own approval. |
| Pairing with a server | Needs no approval. The computer only has to reach the server on its HTTPS port (39443 unless your administrator chose another). |
| Running tests from the Benchy window | Runs as you. Each test's scripts run under PowerShell with its execution policy set to Bypass for that script alone, so a "scripts are disabled" setting does not stop them. Tests download their files from the internet when they are installed, so the network has to allow that. |
| Cygwin | Only if you use the older PHP engine. Windows asks for administrator approval once. A new install starts on the native engine, which does not use Cygwin. |
| Tests marked "runs as administrator" or "installs for all users", an unattended setup, a reset or an uninstall of the machine-wide parts | Each asks Windows for approval, once. On a computer where nobody is an administrator, your privilege-management tool has to approve them. |

If the Visual C++ prompt is cancelled or blocked, the installer stops with "Benchy was not installed (exit code 21)" and changes nothing of Benchy. Ask IT to install the Microsoft Visual C++ Redistributable (x64), or to approve the prompt, and run the installer again.

### What still works if something is blocked

You can still browse the tests, pair the computer, and run any test that needs no administrator rights, then send the results to your server. Administrator tests are held until Windows' prompt can be answered. An unattended setup does not work on a computer that uses a privilege-management tool, because the log-on task never gets administrator rights; use **At the desk** instead (see [When something goes wrong](troubleshooting.md#windows)).

### For the person rolling Benchy out

The installer takes these switches for a silent install. All of them are optional:

| Switch | What it does |
|---|---|
| `/S` | No wizard. A silent install by a standard user does not install the Visual C++ runtime by itself, and stops with exit code 20 if it is missing. |
| `/VCREDIST=auto` | Install the runtime when it is needed, with Windows' approval prompt. `/VCREDIST=never` fails with exit code 20 instead. |
| `/SERVER=https://host:port` | Remember this server as the suggestion in Settings. `/SERVER=auto` searches and remembers the server only when it finds exactly one, and `/SERVER=none` remembers "don't connect". Nothing is paired and no code is stored. An invalid address, or one that starts `http://`, stops the install with exit code 2. |
| `/DOWNGRADE=1` | Allow the installer to replace a newer Benchy. Without it a silent install stops with exit code 5. |
| `/LOG=path` | Write the install log to this file (the default is `%TEMP%\Benchy-install.log`). |

To name the server for every user of a computer, write two values under `HKEY_LOCAL_MACHINE\SOFTWARE\Policies\Benchy`: `Server` (text, `https://host:port`) and `DisableDiscovery` (number, 1 stops Benchy searching the network). The named server is listed first in the pairing form and marked as set by the administrator; it is still only a suggestion, and each computer is paired with a join code or pairing string made on the server (see [Handing over a server, or a machine](../admin-guide/operations.md#handing-over-a-server-or-a-machine)). If Windows PowerShell does not run the installer's own script (a group-policy execution policy can block it), the installer ends with exit code 1 and Benchy is not changed.

The other exit codes you may see: 0 installed, 3010 installed and the runtime asks for a restart, 2 the installer refused (bad switch, or not 64-bit Windows), 3 Benchy is running and could not be closed, 21 the runtime prompt was cancelled or failed, 22 the runtime installer failed its check and was not run. Every one of them from 2 to 22 means Benchy itself was not changed.

## Check that it works

On either system, open a terminal and run:

    benchy version

It should print `Benchy v0.21.0`, or `Benchy v0.20.0` after the Windows installer. Then try:

    benchy system-info

This prints what Benchy detected about your machine: processor, graphics, memory, disk, operating system and so on. It does not change anything, so it is a good first check that detection works.

## Where Benchy keeps things

When you run Benchy as an ordinary user, everything it keeps is under `~/.benchy/` (on Windows, `.benchy` in your user folder).

| Path | What is in it |
|---|---|
| `~/.benchy/user-config.xml` | Your settings. |
| `~/.benchy/installed-tests/` | Tests you have installed. |
| `~/.benchy/test-results/` | Saved results, one folder per result. |
| `~/.benchy/download-cache/` | Files downloaded for tests, kept so a reinstall is quick. |

The folders appear when Benchy first needs them, not at install time.

**Do not run benchmarks as root.** When Benchy runs as root it switches to system locations instead (`/var/lib/benchy/` for data and `/etc/benchy.xml` for settings), so you would end up with a second, separate set of tests and results. Run it as yourself. When a test needs a system package, Benchy asks for the root password at that moment.

## Removing Benchy

On Ubuntu and Debian, if you installed the package, run `sudo apt remove benchy` (add `~/.benchy` to what you delete if you also want to drop your results; the PHP and compiler packages `apt` installed alongside stay unless you run `sudo apt autoremove`). On other Linux systems, delete the files `install-sh` listed at the end of its output, and `~/.benchy` if you also want to drop your results. The desktop client AppImage is a single file: delete it. The engine's data, if you used it, is in `~/.local/share/benchy-engine`.

On Windows, use **Apps & Features** (Settings, Apps), or the **Uninstall Benchy...** button in the client's Settings. The uninstaller is a wizard, `%LOCALAPPDATA%\Benchy\uninstall.exe`, and you do not need to quit Benchy first: it closes it for you. It shows everything Benchy put on the computer, including the parts for all users (an unattended agent, its scheduled task and folders, the policy files), and removes them with one Windows prompt. It keeps your results and settings by default, and removes installed tests, which can be downloaded again; two boxes on its first page change that. [Resetting and uninstalling](reset-and-uninstall.md) walks through it, explains the keep choices, what stays behind and the silent form. Before you retire a paired machine, [forget the server](pair-this-machine.md#forget-the-server-before-you-retire-a-machine). A Benchy put on by `install.bat` keeps `uninstall.ps1`, which does the same job from a prompt.
