# The signed test catalog

A Phoromatic server can hold a signed list of tests, the test catalog, and hand it to the machines that run native agents. The catalog is made and signed by the publisher of the tests, not by your server, and a machine checks the signature itself before it trusts anything, so the server is only the post office. This page is for the people who run the server. It shows how the catalog gets onto the server, how to see what the server holds, how a schedule can pin a test to one version, what the labels on a test mean, and what happens to tests that need administrator rights. It covers **Benchy 0.26.0**.

The tests in the catalog can also be put together into suites on the **Build a suite** page, under **Tests** (see [Suites of catalog tests](#suites-of-catalog-tests)), and a schedule can run tests that need administrator rights on machines that are set up for it (see [Tests that need administrator rights](#tests-that-need-administrator-rights)). Nothing in this page has to be done for the server to work: a server installed from the packages imports the free catalog by itself.

## What is in the catalog

The catalog comes in two halves, called tiers. The free tier holds tests whose license lets anyone download and run them. The non-free tier holds tests for products with their own license terms. A bundle (one `.zip` file) holds one tier. Each carries a release number made of two parts, a generation and a sequence. The first catalog is generation 1, sequence 1, and every later release is higher. A server refuses a bundle that is older than the one it already holds, so a catalog can only move forward.

| Tier | Bundle file | Tests |
|---|---|---|
| Free | `benchy-catalog-public-1-5.zip` (the release number is part of the name and goes up with every release) | Linux tests such as blender, build-php, c-ray, the compression tests (lz4, pbzip2, zstd), cpuminer-opt, john-the-ripper, lzbench, openssl, redis, stockfish, stream, sysbench-cpu, x265 and Xonotic, and Windows tests such as 7-Zip, GIMP and PhotoCraft. |
| Non-free | `benchy-catalog-private-…zip` | Tests for products with their own license terms, such as PassMark and NovaBench. These are Windows tests. |

The free bundle comes with the `benchy-server` package and is also a file on every release page. The non-free bundle is not part of any package or public release. It is kept in a private repository, and you can only get it if you have access to that. The public catalog is made and signed by Benchy's maintainer. A server administrator cannot add a test to it; see [A server cannot add its own tests](#limits).

Machines use the catalog through the native engine; machines still on a very old engine ignore it and keep running the tests they already have. A machine that is not approved yet, or whose account is suspended, is not given the catalog.

## Getting the catalog onto the server

### A server installed from the packages

The `benchy-server` package carries the free bundle in `/usr/share/benchy/catalog/`. The first time the server starts it imports that file by itself, and again after an upgrade that brings a newer one. You do not have to do anything. To see that it happened:

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy server-catalog-status

The last line says what became of the bundle that came with this version, for example `The bundle that came with this version: imported (2026-11-17 13:32:10)`. If it says it was refused, the reason is on the line and on the server's catalog page, and the catalog you had is untouched.

The non-free bundle is never imported for you. If you want it, import it yourself as described next.

### Import from the command line

Run the commands on the server, as the user the server runs as. On a package server that is `phoromatic`:

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy server-catalog-import benchy-catalog-public-1-5.zip

The file has to be one the `phoromatic` user can read (a copy in `/tmp` will do). A good import prints one line that names the tier, the generation and sequence, and how many tests were added and withdrawn, and ends with "Agents pick it up when they next check in."

Every check passes before anything is stored, and the result is written to the server audit. The command takes bundles up to 128 MiB. For the rules about who may run server commands, and what the server says when you run one as the wrong user, see [When root runs the server commands](new-server.md#when-root-runs-the-server-commands) and [Running a command as the wrong user](new-server.md#running-a-command-as-the-wrong-user).

If you import a bundle the server already holds, nothing changes and the command says so:

    The free catalog is already imported (generation 1, sequence 5); nothing changed.

That is safe to do. It is also the repair: if a stored file of the catalog has gone missing or been damaged, importing the same bundle again puts it back, and the message then adds that the missing files were put back.

To look at a bundle first without importing it, use the check command. It tells you what is in the file, and writes nothing and needs no server database:

    benchy server-catalog-check benchy-catalog-public-1-5.zip

It prints one line, the tier, the generation, the sequence, and the number of tests, suites and withdrawn tests: `public 1 5 32 0 0`. If the bundle is refused it prints the reason and exits with status 1.

### Import in the browser

A server administrator can also import on the **Test catalog** page: **Test catalog** in the **Server** bar under the main menu (the address is `?server_catalog`; root finds the same section on **Admin Config**). Choose the `.zip` file next to **Import a catalog bundle** and press **Import**. The page limit is 24 MiB, which is plenty for a catalog (the free bundle is about 70 KB). A larger file is turned back with the message that it is bigger than the page accepts and the command to use on the server instead.

Importing a bundle replaces the server's built-in list of tests with the catalog's list, so the tests offered for a schedule change after an import.

The page shows, for each tier, whether it is served, the release, the date it was issued, how many tests, suites and withdrawn tests it holds, then the tests themselves with their versions and platforms, and the last 20 catalog events. A person who is not a server administrator cannot open it, and a forged form changes nothing.

### Fetch the bundles from GitHub

A server that is managed only from its web page can fetch the bundles itself. A server administrator opens **Server settings** in the **Server** bar and goes to the **Server updates** section, and presses **Check GitHub**. That does more than look for a server update. It also reads the GitHub release for the version the server runs now (not the newest release) and fetches its bundles from it: the engine bundle, the components bundle, the public catalog and the Linux components bundle. Only when the button is pressed does the server contact GitHub, and nothing about your server is sent.

The page then lists one line for each of Engine, Components, Components (Linux) and Public catalog. A line says the bundle was imported, or that it is already offered (the server holds that bundle or a newer one), or that it is not on the release, in which case you upload it on this page as above. A refused bundle shows in red with the reason, in the same words the import uses. Fetched bundles pass the same signature and file checks as uploaded ones, and the audit entry says they came from GitHub. The last line always reads "The gaming catalog is never on GitHub. Upload it on the Test catalog page.", because the gaming catalog is not a public file.

Every release carries all of these bundles, so each line normally says imported or already offered. Press the button again after each server update: the server only fetches bundles for the version it runs, so bundles of the new release are not taken until you do (see [Upgrade](new-server.md#upgrade)).

If the bundle holds a test you or a colleague wrote with the authoring kit, [Getting the test onto a server](../app-test-guide/getting-onto-a-server.md) explains how it got into the catalog and what a test that needs engine 0.15.0 needs from the machines.

## What the server says when it refuses a bundle

A refusal changes nothing, and is written to the server audit as `catalog_import_refused`. The command prints it as `Refused (reason): message` followed by `Nothing was changed.`; the page prints the same sentence in red. The words you are most likely to meet:

| Reason | What it means | What to do |
|---|---|---|
| `bad_signature`, `unknown_key` | The bundle is not signed by a key this version of Benchy trusts, or it was changed after signing. | Download it again from the release page. If it keeps failing, it is not an official bundle. |
| `denied_key`, `retired_key` | The key that signed it is known to be compromised, or has been retired. | Get a newer bundle. |
| `rollback`, `floor` | The bundle is older than the one already on the server, or older than this version of Benchy will accept. | You already have a newer catalog. Nothing to do. |
| `same_pair_differs` | Two different bundles claim the same release number. The page also shows a red notice. | Tell the publisher. Do not import either again. |
| `license_tier` | A bundle meant for the free tier holds a test that is not free. | Tell the publisher. |
| `zip_structure`, `zip_mismatch`, `bundle_unreadable` | The file is damaged, cut short, or cannot be read by the server. | Download it again and check the checksum. |
| `limit` | The file is bigger than 128 MiB, or an index holds more than the server accepts. | Not a catalog bundle. |
| `busy` | Another import is running, or the database is busy. | Wait a moment and try again. |
| `precondition` | PHP on the server lacks `openssl` or `zlib`, or the database has not been upgraded for the catalog yet. | Install the missing PHP part, or let the server finish its database upgrade (the reason is in the log), and try again. |

## Seeing what the server holds

`server-catalog-status` changes nothing and shows each tier:

    Free catalog (public): served
      release: generation 1, sequence 5; signed by key 4df551974840a54245bb240473ffb409; issued 2026-12-01T18:54:00Z
      holds: 32 tests, 0 suites, 0 withdrawn
      imported <date and time> by local:root (cli)
    Retired key generations: none

A tier that is stored but not given out says why in place of `served`, for example `NOT SERVED: the signing key is no longer trusted` or `NOT SERVED: the stored file is missing or damaged (import the same bundle again to repair it)`. The same words appear as red notices on the **Test catalog** page and on **Server settings**. Two more notices are worth knowing: one tells you that a catalog was issued more than a year ago and asks you to look for a newer release, and one says that some test packs are missing from storage, which importing the same bundle again fixes.

On the page, the **Signed by** column names the key generation that signed the release, for example "key generation 1", and adds "(retired)" if the server has retired that generation.

## Pinning a schedule to a version

By default a machine runs the newest version of a test that it has. A schedule can instead pin a test to one version, so that every machine in the schedule runs exactly that one and results stay comparable. Pins are for native tests on machines that use the catalog, and they are on the schedule page, under **Native Tests**.

When you add a test, the **Version** menu offers what the catalog holds. If every machine the schedule runs on has the same version now, that version is the default and the page says "Pinned to 1.1.0, the version every system has now." If the machines differ, the default is not to pin, and the page lists who has which version and says to pick one to make them match. You can always choose **Not pinned**.

A test that is already in the schedule shows either **Pinned to** and its version, with a menu and a **Change version** button, or **Not pinned** with a **Pin to** button that pins it to the version the machines have now. Choosing **Not pinned** in the menu takes the pin off again. Withdrawn versions are not offered; if the version you pinned is withdrawn later, the schedule page says so in red, with the reason the publisher gave, and the schedule is held until you pick another.

The schedule is held on a machine, and runs nothing there, in these cases:

- The machine's engine is older than 0.6.0 and cannot run a chosen version. The schedule page and the machine's page say `Schedule "NAME" pins test versions, and this system's engine (0.5.0) can't run a chosen version. Update it to engine 0.6.0 or later.`
- The pinned version was withdrawn: `benchy/pin 1.2.0 was withdrawn: REASON. Pick another version.`
- The pinned version needs a newer engine than the machine's: `benchy/pin 1.3.0 needs engine 0.9.0 or later, and this system runs 0.7.0. Update it, or pick an older version.` The message suggests an older version only when the catalog has one this machine can run. If only a newer one would run it says "pick another version", and if none would it just says "Update it."
- The test is not pinned, and no version of it in the catalog runs on the machine's engine: `benchy/quiet-window needs engine 0.18.0 or later, and this system runs 0.17.0. Update it to engine 0.18.0 or later.` A test that needs administrator rights also needs engine 0.7.0, so the message names whichever of the two is newer.

A held schedule behaves like a switched-off one: its newest trigger waits, older ones do not pile up, and it runs as soon as the reason is gone. Pinning and changing a pin are written to the account's audit (see below). A result records the version that ran.

A test the catalog holds but no machine has run yet is pinned to the catalog's newest version, and the page says "no system has reported the test yet". That is normal until the first machine checks in with an engine that can run it.

## When a test version is withdrawn

A signed catalog update can withdraw a version of a test, for example because it gave wrong results. A schedule or suite that names that version is then held, and runs nothing, until someone picks another. Benchy shows you where this has happened so you do not have to open every schedule to find out.

- **Main page.** A yellow notice reads "N schedules or suites use a withdrawn test version." with a **See the list** link. It goes to the schedules list, or to the suites list when only suites are affected. People with the viewer role do not see the notice.
- **Schedules list.** A schedule that is switched on and held for this reason has a **Withdrawn version** label and sits in its own group, **Uses a withdrawn test version**, above the other groups. Above it a line says these schedules are held until the version is changed. A schedule that is switched off stays under **Inactive**.
- **Suites list.** A banner at the top, "N suites use a withdrawn test version:", names each affected suite and links to it. Inside the suite, under **Tests in this suite**, each withdrawn test is marked in red with the publisher's reason and the words "Pick another version."
- **The Switch to button.** Next to each withdrawn test, on the schedule page, in the suites list and in the suite builder, **Switch to 1.2.1** (with the version it names) moves the test to the newest version the catalog holds. It is offered only when that newest version is in the same major series as the one being replaced (1.x to 1.y, not 1.x to 2.0), because a jump to a new major version is your decision. When the newest version is older than the withdrawn one, the button says "Switch to 1.1.0 (older)". With no button, choose the version yourself from the **Version** menu. Viewers do not get the button.

Each switch is written to the account's audit page as a change of the test's version. In the suite builder, **Update** and **Update all** never move a test that was withdrawn; use its **Switch to** button or pick another version. The reason shown for a withdrawal depends on which catalog tiers your account may see: a tier your account is not granted only ever shows "this version is not offered any more", and the schedule is held just the same.

## The labels on a test

Next to every native test on the schedule page, and in the add list, the server says what kind of test it is:

| Label | Meaning |
|---|---|
| Free test, Non-free test | Which tier the test comes from. A non-free test is for a product with its own license. This has nothing to do with an account's private test repository. |
| Installs *product* for all users | Running the test first installs the vendor's product for every user of the machine, which takes administrator rights once. |
| Runs as administrator | The test itself needs administrator rights each time it runs. |
| Not in this server's catalog | The machine reports a test the server holds no signed entry for. |

Of the tests in the first catalog, novabench and passmark install their product for all users, and passmark also runs as administrator.

## Catalogs beyond Free and Non-free

A server can hold more than the two tiers. Each extra one is a named catalog with its own bundle and its own release number, signed with the same key as the others. The first is **Games**: `benchy-catalog-gaming-1-1.zip` holds Cyberpunk 2077 and Xonotic. Xonotic is free software, so it is in the Free catalog too; Cyberpunk 2077 is a retail game and is only in Games. Like the non-free bundle, the Games bundle is kept in a private repository.

Import it the same way as the others, from the command line or on the **Test catalog** page:

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy server-catalog-import benchy-catalog-gaming-1-1.zip

### Who gets which catalog

Importing a catalog does not hand it to anyone. On the **Test catalog** page, the **Who gets which catalog** grid has a row for each account and a column for each catalog the server holds. Every account always gets Free, so that column can't be turned off. Every other box is a choice you make for that account, and a catalog you import later starts out off for everyone. An account you create gets Free only until you tick more.

Turning a catalog off for an account takes effect straight away for anything new: its tests drop out of the account's test picker, and the server stops serving that catalog to the account's machines. A schedule that already uses one of its tests is held, and the schedule says why (for example, that the test is in the Games catalog, which the account doesn't have). Machines keep the tests they already downloaded. Every change on the grid is written to the audit.

A machine with an old engine is never offered a named catalog and carries on with Free and Non-free; the machine's page on the **Systems** list says so.

## Suites of catalog tests

You can build a suite from the catalog's tests. A suite is a set of tests with their settings, saved under one name, so that a schedule can run them together and a change to the suite reaches every schedule that uses it. You build it on the **Build a suite** page (**Tests**, then **Build a suite**).

The page builds two kinds of suite. At the top an **Engine** switch chooses **Native engine** or **Phoronix engine**. The switch locks once the suite holds a test, because each engine runs only its own tests, so one suite is one kind. The rest of this section is about the native engine.

**Find tests.** The page lists the server's catalog directly, so you can build a suite before any machine has paired. The chips narrow the list: **Free tests**, **Non-free tests**, and **Reported by your systems**, which are built-in tests that machines report but the catalog does not hold (their version is whatever each machine has, so they cannot be pinned). Each test shows its platforms and the same labels as on the schedule page. **Add** puts the test in the suite with its newest version and each option's default.

**This suite.** Each member has a **Version** menu and its options. A suite remembers the version you chose and does not move it by itself: a new catalog release never changes what a schedule runs. When the catalog has a newer version of a member, the page says "*test* *old*: *new* is available." with an **Update to *new*** button, and an **Update all** button when there are several. A version the publisher has withdrawn, or that the catalog no longer lists, is marked and has to be replaced before the suite can run. Two members with the same test and the same options are a duplicate and are refused, whatever their versions. **Save suite** stores it; the server checks everything again then.

**One platform.** The first catalog is split by platform as well as by tier: every free test is Linux and every non-free one is Windows. A suite has to be able to run on one platform, so a test that would leave it with none (a Linux test and a Windows test together) is refused when you add it, naming the tests. The suite shows "Runs on:" the platforms it can run on.

**Tests that need administrator rights.** A test that installs for all users or runs as administrator (PassMark and NovaBench, for example) is listed and labeled, and an account administrator (a Group Administrator) can add it to a suite like any other. For other members of the account its **Add** is off and the test says "Needs an account administrator." with the reason. Before a suite with such a test is saved, or before **Update** moves it to a new version, Benchy shows a final check. It names each administrator test, says that it runs as administrator or installs for all users on every machine the suite is scheduled on, lists the schedules that use the suite, and warns that the other tests in the suite run as the signed-in user, as they do on their own. Nothing is saved until you tick the box under it ("Run *test* with administrator rights inside this suite.") and press **Save** or **Update**. Only put tests you trust in such a suite. A schedule that uses the suite shows its revision and says which of its tests runs as administrator; the machines hold it, and ask the person at the desk, exactly as for a single test (see [Tests that need administrator rights](#tests-that-need-administrator-rights)).

**On a schedule.** A schedule page has **Add A Native Suite** next to **Add A Native Test**, with a menu of the account's suites showing their test counts and platforms. A suite sits on the schedule as one row, "Suite: *title*, revision *N*, *n* tests", that opens to show the members, their versions, labels and what each machine says. The schedule holds the suite by reference, not a copy: change the suite on its own page and every schedule that uses it follows (the page says so under the suite). When a job is issued the suite is expanded into its tests, and the hold rules above look at every one of them. A suite never runs partly: if one member cannot run on a machine, the whole schedule waits there and says why. **Remove suite** takes it off the schedule; deleting a suite that a schedule still holds leaves the row on the schedule saying "this suite no longer exists, so it runs nothing."

**At the desk.** The same suites also reach the desktop client of every computer paired with the account, where they are listed under **Suites** with "server" in the **Repo** column and "rev *N*" as the version, and the person at the desk can run them without a schedule (see [Run a suite built on the server](../user-guide/finding-and-running-tests.md#run-a-suite-built-on-the-server)). That needs server 0.20.0, engine 0.17.0 and desktop client 0.19.0; with older ones the suite is not listed. A computer set up to run unattended does not list them. A suite that holds a test needing administrator rights can be run there only once an account administrator has confirmed it, as described above; until then the desk shows it grayed out and says so.

**The same test twice.** A suite or a schedule can hold the same test at different settings, and both results are kept. This needs engine 0.17.0 on the machine; an older engine refuses a job that names a test twice. Two suites on one schedule that share a test with the same settings run it once. A test that needs administrator rights can run only once in a job, at one setting, so a suite that holds one twice is refused where it would run, with a message saying so.

Two new reasons a schedule can wait, for suites and for pins alike:

| The schedule page says | What it means and what to do |
|---|---|
| *test version* is no longer in this server's catalog. Pick another version. | The pinned version is not withdrawn, but a newer catalog no longer lists it, so the machine could not fetch it. Pick another version in the suite or on the schedule. |
| *Suite title* runs on Linux only, and this system runs Windows. | Some member needs a platform this machine does not have. Run the suite on machines of the right platform. |

Pins on schedules get the same two checks.

Making, changing and deleting a suite is written to the account's audit (`native_suite_created`, `native_suite_changed`, `native_suite_deleted`). A catalog release that adds a new version of a test no longer drops the older one from the index, so a suite pinned to the older version keeps working until you choose to move it.

## Tests that need administrator rights

A test that installs for all users, or runs as administrator, cannot be run by an ordinary agent. The server never fails such a job. It holds the schedule on every machine that cannot run it yet, says why, and sends it the moment the machine can. The held schedule is listed on the machine's page under what will not run there.

A Windows machine with a current engine can run these tests in either of two ways: someone at the machine approves each scheduled run in the desktop client, or an administrator has set the machine up to run accepted tests unattended. Either way a person accepts the test once on the machine first, and ordinary tests are never run with administrator rights, even on an unattended machine. [Pair this machine](../user-guide/pair-this-machine.md#scheduled-tests-that-need-administrator-rights) describes what the person at the machine does. A machine whose engine is older than 0.7.0 is still held, with

    Schedule "NAME" has a test that needs administrator rights. Update the engine on this system to 0.7.0 or later. It can then run tests that need administrator rights.

The rest of the schedule does not run on that machine either: a schedule that mixes ordinary tests with an administrator test is held whole on a machine that cannot run the administrator test, because a partial result would quietly differ from what the schedule is meant to measure. Put such a test in a schedule of its own if you want the others to run now.

For a machine whose engine can run them, the server tells apart what is still missing, and each message has the fix in it:

| Held because | The schedule page says |
|---|---|
| The machine is not set up for administrator tests | `Schedule "NAME" is waiting: this system can't run tests that need administrator rights yet.` and the one-time setup for that machine. |
| Nobody at the machine has accepted the test | `Schedule "NAME" is waiting: someone at this machine has to accept TEST VERSION once.` and how: the tray offers it, or `benchy-engine machine-accept`. |
| The last run was put off by the agent | `Schedule "NAME" is waiting:` followed by why: nobody approved it at the machine, the machine is not set up, or nobody has accepted it. It is offered again when the cause changes, and in any case after at most six hours. |

A hold for a run nobody approved at the machine ends sooner than six hours in two cases: someone presses **Run Now** on the schedule (the run is offered again at the machine's next check-in), or the machine is switched to run unattended. The text says so: `Approve it from the tray (Approve scheduled run), press Run Now on the schedule, or it is offered again in about N hours.` A Run Now aimed at a different machine does not release this one, and a run that is missed again starts a new hold.

A machine set up to run unattended can also refuse administrator tests because its own folder, program or policy file is not safe. The **Systems** page then shows **Unattended agent refused** in red beside the machine, and hovering over it gives the fix, for example: `The unattended agent's folder isn't protected any more. At the machine, open Benchy, Settings, Server agent, and press Repair permissions. It asks for administrator approval once.` For an unprotected program the fix is **Update** on the same page. For a policy file that can't be read, an administrator has to fix or remove `Benchy Policy\policy.toml`. The cell appears only for machines paired with the native agent and only when the machine reports one of these three reasons, and the machine's own page has the same text in its **Administrator tests** row. [Troubleshooting in the user guide](../user-guide/troubleshooting.md#administrator-tests-held-the-unattended-agents-folder-isnt-protected) walks through the repair at the machine.

On Windows the fix for "not set up" is the one-time setup on the machine, `benchy-engine agent setup-elevated --logon-task --user ACCOUNT` as administrator (or the **Set up unattended…** button on the client's Settings, Server agent page), or simply starting the server agent from the Benchy tray, which then asks before each run. For a machine that is not Windows the server says that administrator tests run on Windows machines only in this release, and such a schedule stays held on other systems.

### Who can schedule them

Only a Group Administrator (level 1) of the account can add one of these tests to a schedule or change its version. On a schedule that holds one, only a Group Administrator can change the systems and groups it runs on, its triggers and times, switch it on or off, run it now or delete it. Putting a machine into a group that such a schedule runs on counts as changing the schedule. Taking an administrator test out of a schedule is open to level 2, because it only narrows what runs. An Administrator or Power User sees the buttons greyed out, with the words "An account administrator has to change this, because the schedule runs tests that need administrator rights." A forged form changes nothing. Each change is written to the account's audit.

## When a scheduled run fails

A run can end without leaving a result: the test failed, a trial timed out, or someone cancelled it at the machine. The server shows that in three places, so you do not have to open the machine to find out.

- **The schedule's page.** Under **Last run**, a line starting "Latest attempt" says when the newest attempt ended, on which system, and why. A small tag holds the state, for example "Ended: failed", and the reason the machine gave follows under it as plain text, up to 300 characters, which is the most the server keeps. It appears when the newest attempt is newer than the last result, or when the schedule has no result yet, and the **Last run** field then reads "no result yet".
- **The schedules list.** An active schedule whose newest job on a system ended as failed, with no result, gets a **Last run failed** tag beside its state. When it failed on some of the systems the schedule still targets and not all, the tag says how many: "Last run failed on 2 of 5". Only a failed job counts. A job that is waiting for an approval or for the machine to be set up, and one that someone cancelled, does not.
- **The system's page.** **Last job** shows the system's newest job when it ended without a result, with the same wording and how long ago it ended. It also shows a cancelled or waiting job, since there it is the newest thing that happened.

The tag and the line go away when a later run on that system ends with a result. For a benchmark started from **Run a benchmark**, the ticket's own page gives the same reasons per system; see [Run a benchmark](run-a-benchmark.md#the-ticket-page).

## Engine updates from the server

The server can hand a new engine to the machines paired with it, so an engine fix no longer has to wait for a new Windows installer. It works the way the catalog does. Benchy's own engine-release key signs each engine release, and that key is separate from the one that signs the catalog. You import the signed bundle, `benchy-engine-bundle-N.zip`, onto the server, and paired machines are offered the engine the next time they check in. They get it from your server and nowhere else.

Run the import on the server, as the user that owns its database, exactly as for a catalog bundle:

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy server-engine-import /path/to/benchy-engine-bundle-1.zip

The server checks the signature and every file before it stores anything, and prints either `Imported engine 0.11.0 (key generation 1, sequence 1) for ...` or `Refused (...)` with the reason and "Nothing was changed". Importing the same bundle again changes nothing, and puts back any file that has gone missing. You can also import in the browser: **Server**, **Test catalog**, and the **Engine updates** section, with the same file chooser and **Import** button as the catalog. That page also shows the engine on offer, who signed it, and the last ten engine events. The browser limit is the page's upload size, so use the command for a bigger file.

`benchy server-engine-keys` prints the key table the server trusts, one `generation N KEYID` line per key. A table that says `TEST KEYS` means the server was built with development keys and will not accept a real bundle.

On a machine, the **Updates** page in the client's Settings shows what the server offers and updates the engine when you press the button. `benchy-engine engine update --check` and `--apply` do the same from a command line. Nothing is installed while a test is running, and the previous engine is kept so that `benchy-engine engine rollback` can go back to it.

This update covers the engine you run yourself. The protected engine used by the unattended agent still updates through Settings, Server agent, Update.

## Component updates from the server

The server can also hand out the other parts a Windows machine runs on: the desktop client and Benchy's own program files (the PHP tree). They travel the same way as an engine: the engine-release key signs a component bundle, `benchy-components-bundle-N.zip`, you import it, and paired machines are offered what is new when they next check in. A machine needs engine 0.12.0 or newer to use it, and gets that engine from the engine updates above. No installer is involved.

A bundle holds an index (`components.signed`) and only the files this server does not hold yet, so a later bundle that adds one component is small. Import it as the user that owns the server's database, the same as the engine bundle:

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy server-component-import /path/to/benchy-components-bundle-1.zip

The server checks the signature and every file before it stores anything, and prints what it imported or `Refused (...)` with the reason and "Nothing was changed". Importing the same bundle again changes nothing. Bundles go up to 128 MiB. The result is written to the server audit log. In the browser the same import is on **Server**, **Test catalog**, in the **Runtime component updates** section below the engine one, which also shows what the server offers and the last events. A bundle is checked against the same key table as the engine bundle (`benchy server-engine-keys`).

On a machine, the **Updates** page in the client's Settings lists the components that are newer than the machine's, with the engine, and **Update all** installs them together. See [Settings](../user-guide/settings.md#updates). Nothing is installed while a test is running. A machine whose engine is older than 0.12.0 is not offered components; update its engine first.

### Linux components

The server can do the same for Linux desks. Each release carries a second bundle, `benchy-components-linux-x64-bundle-N.zip`, holding the Benchy app (the AppImage), the PHP engine as a `.deb` and the PHP engine as a file tree for machines set up with `install-sh`. A machine is offered the `.deb` if the `benchy` package owns its files and the tree otherwise, so one bundle serves both. It is signed with the same engine-release key as the others, and its sequence number counts on its own, apart from the Windows bundle.

There are two ways to get it onto the server:

- On **Server settings**, **Server updates**, **Check GitHub** lists a line **Components (Linux)** next to Engine, Components and Public catalog. It is fetched like the others.
- Import the file yourself, with the same **Import a component bundle** box or the same command as the Windows bundle. The server reads the bundle's platform and files it in the right place:

        sudo -u phoromatic env HOME=/var/lib/phoromatic benchy server-component-import /path/to/benchy-components-linux-x64-bundle-1.zip

Once the server holds a Linux bundle, the **Runtime component updates** section shows a **Linux components** list under the Windows one, and the recent events say "imported Linux components". The first bundle is complete and about 70 MB; later ones hold only what changed.

Linux desks then update from **Settings**, **Updates**, **Update all**, with one administrator password prompt for the PHP engine; see [Updates on Linux](../user-guide/settings.md#updates-on-linux). A desk needs engine 0.16.0 or newer (it updates the engine first) and client 0.18.0 or newer (the current client is 0.23.0). A headless Linux machine is not offered anything here and updates the PHP engine by hand with `apt`.

On Windows this delivers the client and Benchy's own files. The unattended agent's protected engine, the Visual C++ runtime and the Cygwin tools are not delivered this way yet.

## The audit

The server audit (the **Server audit** page) gets two new entries: `catalog_imported` for every successful import, repeat imports and repairs included, and `catalog_import_refused` for every refusal. Each says whether it came from the command line, the web page or the package, and the release numbers. Accounts do not see these.

An account's own audit records the schedule side. `native_test_add` now carries the version when a test is pinned. `native_test_version_set` records a pin being set, changed or removed, with the old and the new version. `admin_schedule_changed` records every change to a schedule that holds an administrator test: which field changed, from what and to what.

## Limits

- Only machines with an engine of 0.6.0 or later use the catalog or pins, and 0.8.0 or later for administrator tests.
- Scheduled administrator tests run on Windows only.
- A suite is one engine and one platform. Native suites do not run as benchmark tickets.
- A suite edit made while a job from the suite is being issued is not coordinated: the job takes one revision or the next. Rare, and the result says which tests ran.
- A server cannot add its own tests to the signed catalog. The public catalog is made and signed by Benchy's maintainer, so there is no way for you to publish a test into it. A private test repository is separate and unchanged.
- The signed catalog itself can hold suites, but the first release has none. Suites you build on the server are your own and are not part of the catalog.
