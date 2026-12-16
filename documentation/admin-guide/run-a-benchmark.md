# Run a benchmark

**Run a benchmark** is the quick way to get a result out of some of your machines without setting up a schedule. You pick a suite or a few tests, pick the systems, press a button, and each system takes the work the next time it checks in. This page is for people who run an account on a Phoromatic server, and for the administrator who has to answer "why hasn't it started?". By the end of it you will have started a benchmark, read the page that follows it, and know what **End Ticket**, **Repeat Ticket** and **Remove Ticket** do.

Run a benchmark now uses the native engine. It runs tests from the signed catalog (see [The Tests page](tests-page.md)) and suites you built on the **Build a suite** page, on systems that use the native engine. The old form for the PHP engine is no longer what you get; see [Where the PHP form went](#where-the-php-form-went) at the end of this page.

## Start a benchmark

1. Open **Testing** in the main menu and choose **Run a benchmark**. (The **Run a benchmark** button on the Tests page goes to the same place.) A Viewer can't start benchmarks, so this page is left out of their menu. A Viewer who opens the address sees "Your account can view results but can't start benchmarks."
2. Under **Name**, type a **Title**. It becomes the name of the result, and it must have at least three characters. The **Description** is optional.
3. Under **What To Run**, either choose a **Suite** from the list, or tick tests. Do one or the other, not both and not neither. The suites are the ones built on the server's **Build a suite** page, each with the number of tests in it. The tests are grouped by category, with the platforms each one runs on, and a **Needs administrator** tag on the ones that install for all users or run as administrator.
4. Under **System Targets**, tick the **Systems** and the **Groups** that should run it. A group means every system in it. Next to each system the page says when it was last seen, and tags one that is still on the PHP engine with "On the PHP engine, won't run this".
5. Press **Run Benchmark**. The server says "Benchmark started." and opens the ticket's page.

![The Run a benchmark form, with the catalog's tests grouped by category](images/server/run-form.png)

The tests you tick run at their newest version with their default settings. The form says so: "Ticked tests run their newest version with default options; for other options or a pinned version, build a suite." If you need a particular compression level, a resolution, or one version only, build a suite with those choices and pick the suite here. The page has no stress-test settings and no advanced options for environment variables. They belonged to the PHP engine, and the native engine has no equivalent.

A request that cannot be made is refused as a whole, with "Nothing was created." after the reason, and the form keeps what you typed. The reasons you can meet are a title shorter than three characters, no system or group picked, neither a suite nor a test (or both), and a system, group, suite or test that is not your account's.

### Tests that need an administrator

A test that installs for all users or runs as administrator (PassMark and Novabench, for example) can only be started by an **account administrator**, which means a Group Administrator, level 1. For everyone else its box is grayed out and reads "An account administrator has to add this, because it needs administrator rights." A request that sneaks one in anyway gets "An account administrator has to change this, because the schedule runs tests that need administrator rights or restarts the PC. Nothing was created." When an account administrator starts one, it is written to the account's **Audit log** as "Schedule changed (administrator tests)". The machine then still has to be set up for such tests and someone has to accept the test there once; the section on holds below shows what that looks like. [Tests that need administrator rights](catalog.md#tests-that-need-administrator-rights) has the whole story.

## The ticket page

A started benchmark is called a *ticket*. Its page is the one place to see how it is going.

![A ticket page, with one system done, one issued, one waiting and one held](images/server/ticket-page.png)

At the top are the title, a **Native** tag, and **Active** while the ticket still hands out work, then the three buttons. Then come the facts (who made it and when it was last issued), the **Ticket Payload** (the tests, each with "newest version"), and the **Systems** table. Each row is a system and the latest thing that happened for it:

| It says | It means |
|---|---|
| Waiting for the system to check in | The system has not asked for work since you started the ticket. Nothing is wrong yet. Machines check in every so often. |
| Issued | The system has taken the work and is starting. |
| Running | The system is running it now. |
| Done, with a **Result** link | It finished and the result is on the server. The same result is listed under **Test Results** at the bottom of the page. |
| Ended: *status*, with the *reason* under it | The job ended without a result. The tag holds the state and the reason follows as plain text, for example "Ended: cancelled" with "local_cancel" under it when someone at the machine cancelled it. |
| Not run (the ticket was ended) | You pressed **End Ticket** before this system took it. |
| Not started: the system did not check in in time. Repeat issues it again. | More than a day has gone by since the ticket and the system never asked. Switch the machine on, then use **Repeat Ticket**. |

A result is named after the ticket's title, followed by who started it and when, for example "Memory bandwidth check - dana - Benchmark ticket - 23:19:39 15 Dec 2026". Results are opened and compared like any other result on the server.

### When a system is held

Sometimes a row does not say anything about progress. It gives a reason that the system will not run this ticket, in a sentence, and that is a *hold*. The server works these out from what it knows about the machine, and nothing is sent to it until the hold is gone. The ones you are likely to meet:

| The row says | What to do |
|---|---|
| *test* runs on Linux only, and this system runs Windows (or the other way round) | Nothing, if it was not meant to run there. Leave that system out next time. |
| *test* needs engine *x* or later, and this system runs *y* | Update the engine on the system. The message names the version. |
| On the PHP engine, won't run this | The system has not been switched to the native engine; see the system's page. |
| Schedule "*title*" is waiting: this system can't run tests that need administrator rights yet. | The machine has to be set up for them. The sentence goes on to say how. |
| Schedule "*title*" is waiting: someone at this machine has to accept *test* once. | A person at the machine accepts the test the first time; see [Running a test that needs administrator rights](../user-guide/finding-and-running-tests.md#running-a-test-that-needs-administrator-rights). |
| Schedule "*title*" has *test*, which is in the *name* catalog, which this tenant doesn't have. | The account has lost, or never had, the catalog the test is in. See [Who gets which catalog](catalog.md#who-gets-which-catalog). |

(The word "Schedule" appears because a ticket is run through a schedule of its own, which you never see. It is not on the Schedules page, and you cannot edit it there.)

![A system held because it cannot run tests that need administrator rights yet](images/server/ticket-hold.png)

## End, Repeat and Remove

The three buttons at the top of the ticket page change what happens next. A ticket cannot be edited. To run something different, remove it and start a new one. A Viewer sees a ticket's page and **Past Benchmark Tickets** in full, with the results and the reasons a system is held, but without these three buttons.

- **End Ticket** stops the ticket handing out new work. The tag changes to **Ended**, and systems that had not started show "Not run (the ticket was ended)". A job that a system is already running finishes, and its result comes back as usual. The button is only there while the ticket is active.
- **Repeat Ticket** runs the same tests again on the same systems, including a system that has already done it. The ticket becomes **Active** again if it was ended. For a ticket with administrator tests, Repeat needs an account administrator, as making it did.
- **Remove Ticket** deletes the ticket and says "Benchmark removed." Its results stay on the server and stay in the results list.

**Benchmark Tickets**, in the box at the side of the page, lists recent tickets, and **View All Past Tickets** opens the full list, **Past Benchmark Tickets**. Each is tagged **Native**, or **Classic (PHP)** if it was made by the old form.

## Where the PHP form went

Until this release, **Run a benchmark** was a form for the PHP engine: you chose a suite of Phoronix tests, a test run identifier, and optionally stress-test settings. A server now offers the native form by default, and the PHP form is hidden with the rest of the PHP engine's new work. Tickets that were made with it are unchanged, they stay in **Past Benchmark Tickets** tagged **Classic (PHP)**, and **Repeat Ticket**, **End Ticket** and **Remove Ticket** still work on them.

What you see depends on a server setting:

- **Hidden** (the default). Opening the old form's address, `?benchmark/classic`, shows "New benchmark tickets use the PHP (Phoronix) engine, which is hidden on this server. A server administrator can turn it on under Server settings, **Phoronix (PHP) engine**: "Offer it for new work too"."
- **Offered.** A line under the page heading reads "Engine: Native (default) · Classic (PHP)", and **Classic (PHP)** opens the old form.

How to change the setting, and what else it does, is in [The PHP engine is hidden for new work](php-engine.md).

## If you go back to an older server

A 0.25.x server does not know what a ticket made on this page is, and still hands the work of an active one to your machines. End your native tickets before you go back; [Going back to 0.25.x](old-versions.md#going-back-to-025x-end-native-tickets-first) has the steps.
