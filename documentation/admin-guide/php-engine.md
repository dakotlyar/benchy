# The PHP engine is hidden for new work

Benchy has two engines, the part that installs and runs tests. The native engine is the one Benchy now develops, and it takes its tests from the signed catalog. The older PHP engine, which Benchy inherited from the Phoronix Test Suite, still works but is frozen, and from this release the server and the desktop client no longer offer it for *new* work. This page is for the server administrator, and it also covers the one setting on the desktop client. It says what is hidden and where, what keeps working, how to bring the PHP engine back, and two traps that catch people who still have PHP machines.

Nothing is removed and nothing that already runs is changed. A schedule, a suite or a benchmark ticket that uses the PHP engine keeps running, and so does every machine that uses it. The engine is only no longer the default thing the pages offer you.

## On the server

The rule is simple: the PHP engine is not offered for new work unless a server administrator turns it on, and whatever already uses it keeps working. These are the places it shows:

| Where | What the PHP engine does there now |
|---|---|
| **Tests** | The PHP profiles are not in the main list. They are on a page of their own, **Classic (PHP) tests**, linked from the foot of **Tests**. The page is always there. See [The Tests page](tests-page.md#the-tests-of-the-php-engine-classic-php-tests). |
| **Run a benchmark** | The form makes native tickets. The old PHP form, at `?benchmark/classic`, only works when the server offers the PHP engine. Without it that address says "New benchmark tickets use the PHP (Phoronix) engine, which is hidden on this server." See [Run a benchmark](run-a-benchmark.md#where-the-php-form-went). |
| **Build a suite** | A new Phoronix suite cannot be made: the **Phoronix engine** choice is not shown, and saving one is refused with "New Phoronix suites are no longer offered; nothing was saved. A server administrator can change that under Server settings." A Phoronix suite that already exists can still be opened and saved, including as a new version. |
| A schedule's page | **Add A Test**, which adds a PHP test profile, appears only on a schedule that already holds at least one PHP test. On any other schedule it is not there, and a request to add one is refused with "Phoronix tests are no longer offered for a schedule that has none; nothing was added. A server administrator can change that under Server settings." The native **Add A Native Test** box is always there. |
| A system's page | **Switch back to the PTS engine** is shown for a native system only if the PHP client has ever run on that machine. |

What keeps working is everything that already exists. Schedules, suites and tickets that hold PHP tests run as before and can be changed. PHP machines check in, take their work and upload their results. Results made by PHP tests open as they always did, and links to a PHP profile's page, such as `?tests/pts/c-ray`, still open the profile. Past tickets made with the PHP form stay listed, tagged **Classic (PHP)**, and **Repeat Ticket**, **End Ticket** and **Remove Ticket** still work on them.

## Bring it back

A server administrator can offer the PHP engine for new work again, and switch it off again, at any time.

1. Open **Server settings** in the Server bar under the main menu.
2. Find the card **Phoronix (PHP) engine**.
3. Choose **Offer it for new work too** and press **Save**. The card says "Saved.", and the change applies at once.

![The Phoronix (PHP) engine card on the Server settings page](images/server/server-settings-php.png)

The other choice, **Only where it is already in use (default)**, puts things back. Switching it on or off does not touch any schedule, suite or ticket. Each change is written to the account **Audit log** as "Phoronix engine setting changed (server)", with the value before and after.

While the PHP engine is offered, **Run a benchmark** shows the line "Engine: Native (default) · Classic (PHP)" and the old form opens from it, **Build a suite** offers **Phoronix engine** again, every schedule has **Add A Test**, and **Switch back to the PTS engine** is on every native system's page.

## Two traps

### An existing PHP machine does not make PHP work "in use"

A machine that is on the PHP engine does not count as "already in use" when you make something new for it. The rule looks at what that schedule or suite already holds, not at machines or past tickets. So if you have a PHP machine and create a new PHP schedule for it, the schedule starts with no PHP tests, and it has no **Add A Test** box to add one with. You will see only **Add A Native Test**.

The way to do it is to switch the setting on first: turn on **Offer it for new work too**, create the schedule and add its PHP tests, and, if you want the engine hidden again, switch it back. The schedule keeps working afterward, because it now holds PHP tests. The same goes for a new Phoronix suite, and for a new PHP ticket (`?benchmark/classic`). If you would rather not keep any PHP work growing, the better answer is to move the machine to the native engine; the system's page has **Switch to the native engine…**, and it lists what would stop running.

### Add the replacement before you remove the last PHP test

On a schedule, the **Add A Test** box stays only while the schedule holds a PHP test. If you want to replace one PHP test with another and the schedule holds just that one, remove it first, and the box is gone. You cannot add the new test, and you have to switch the setting on again to get it back.

So add the replacement first, then remove the old one. The schedule always holds a PHP test, and the box stays. If you do remove the last one by mistake, nothing is lost: turn on **Offer it for new work too**, add the test, and switch it off again if you like.

## On the desktop client

The desktop client treats the PHP engine the same way. A computer that has never used it lists, checks and offers the native engine only. In **Settings**, **Updates** there is one engine, **Benchy native**, with a **Check again** button and the line "The engine is the part of Benchy that installs and runs tests." There is no choice of engine to make, and on Linux no banner offering to install the PHP files. A computer that already used the PHP engine keeps both and is never switched. Benchy decides it once, the first time the client starts, by looking for signs of use: the PHP engine is the one in use, a path is saved for it, or the `.benchy` folder in your home folder holds installed tests or results. It remembers the answer. (A computer with no native engine file at all shows the PHP engine whatever the key says, since there would be nothing else to use.)

The answer is stored in the client's settings file. To change it, find the file, quit Benchy, and set the key `showPhp` in the `[engine]` section:

    [engine]
    showPhp=true

`true` brings the PHP engine back on that computer, and `false` hides it. The key is not read while the PHP engine is the engine in use, because that one is always shown. Choosing the PHP engine in **Settings** saves `showPhp=true` as well, so it stays available after you go back to native.

The file is called `benchy-client.ini`. On Linux it is `~/.config/Benchy/BenchyClient/benchy-client.ini`. On Windows it is `%LOCALAPPDATA%\Benchy\BenchyClient\benchy-client.ini`. Quit Benchy before you edit it: the app writes the file itself and would overwrite a change made while it runs. The client's setting is separate from the server's. Hiding the engine in the client says nothing about whether the server offers it, and the reverse.
