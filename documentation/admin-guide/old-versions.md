# Old versions: upgrades and going back

This page is for the administrator of a server that is older than 0.19.0, or who needs to go back from a newer version to an older one. If your server is on 0.19.0 and you only want to update it to the next release, you do not need anything here: the steps are in [Upgrade](new-server.md#upgrade). The sections below are the notes that were written for each release from 0.9.10 to 0.13.0, kept as they were so that someone who is several versions behind can read the changes in order and see what each one did to the database, the settings and the passwords. They are history, with one exception: [Going back to 0.25.x](#going-back-to-025x-end-native-tickets-first) is current, and you should read it before you roll a newer server back. Where a section says "Benchy 0.9.15" or "0.10.0", it means that release.

Two things apply to every jump. Back up first (see [Back up](operations.md#back-up)), and read the release notes of every version you skip. Going back to an older release is code only in most cases, but a release that changed the database or the password hashes can make an older one refuse to sign anyone in. The sections on going back say which.

## Before 0.9.10

When you upgrade, read the release notes first: they say whether the database changes, because after a release that changes the database, going back means restoring a backup. Release 0.9.8 has no database change. Releases 0.9.11 and 0.9.12 change the database, as the next two sections explain. Release 0.9.13 has none (see [Upgrading to 0.9.13](#upgrading-to-0913-the-settings-pages)). Release 0.9.14 changes the database once more (see [Upgrading to 0.9.14](#upgrading-to-0914-accounts-memberships-and-the-server-console)), and so does 0.9.15, by one step (see [Upgrading to 0.9.15](#upgrading-to-0915-the-signed-test-catalog-and-the-no-phone-home-fixes)). Release 0.10.0 takes three steps and changes how passwords are stored, which makes going back harder than before: read [Upgrading to 0.10.0](#upgrading-to-0100-what-changes) and [Going back from 0.10.0](#going-back-from-0100) before you start. Release 0.9.10 had none, but it changes two things you will notice: registration is closed on every server (see [Accounts and registration](new-server.md#accounts-and-registration)), and the server-wide settings listed under [Who can change server-wide settings](new-server.md#who-can-change-server-wide-settings) move to the root login or the only account's level 1 user. If your day-to-day administrator is a level 2 user, or the server has more than one account, log in as root for those. Going back to 0.9.9 has one consequence to know about: on a server that never had registration set, 0.9.9 treats it as open again, so anyone who can reach the server can create an account. Run `server-registration closed` yourself before you go back, or right after, so that it stays closed.

Before 0.9.10, a logged-in user of level 1, 2 or 3, in any account, could change or add files in the server's shared copies of the standard test profiles, even with the test profile creator turned off. For a profile version with no cached archive, the server's built-in test mirror could then hand a changed copy to clients. After upgrading, check the `test-profiles` folder under the server's Benchy data, in `pts/`, `system/`, `windows/` and `git/`, for profiles that do not match OpenBenchmarking.org: changed `install.sh` files, versions you do not recognize, folders you did not expect. On a package server that is `/var/lib/phoromatic/.benchy/test-profiles/`. On a server run from a source tree or by hand, it is the `test-profiles` folder inside the `.benchy` folder of the user that runs the server; `benchy server-info` prints the settings file's location on its `Configuration file` line, and the `test-profiles` folder is in the same `.benchy` folder. Remove anything that should not be there. If you are unsure about a profile, compare it with the one on OpenBenchmarking.org.

## Upgrading to 0.9.11: the database changes

0.9.11 moves the database to schema version 59. The change runs once, the first time the new server starts and uses the database, and a lock keeps two processes from running it at the same time. It adds the server administrator roles, the server audit and the room for suspended and deleted accounts. An account with an empty group name is given one: the oldest such account becomes "Default" and any other becomes "Account " followed by its ID. Accounts made later are not renamed.

Before it changes anything it makes a copy of the database in `storage/backups/`, named `phoromatic-pre-59-<timestamp>.db`. The file is readable only by the service user, in a folder with the same limit, and the copy is checked before it is used. At most the newest earlier copy is kept beside a fresh one. Because it is inside `storage/`, the usual backup of that folder (see [Back up](operations.md#back-up)) includes it. You do not have to do anything with it unless the upgrade goes wrong.

If the copy cannot be made (a full or read-only disk, say), the upgrade waits and nothing is changed. The server keeps serving at the old schema. Registration and the server-administrator commands say that a database upgrade is pending. The server tries again every five minutes, and the file `<storage>/migrate.retry` is the marker for that wait. The reason is in `phoromatic.log`. Fix it, and the next try does the upgrade; you do not need to restart anything.

## Upgrading to 0.9.12: the settings that only close

0.9.12 moves the database to schema version 60. It runs the same way as the step before it: once, at the first start, behind a lock, after a copy of the database in `storage/backups/`, named after the first step it takes. A server already at schema 59 (any 0.9.11 server) gets `phoromatic-pre-60-<timestamp>.db`. A server coming straight from 0.9.10, at schema 58, takes both steps in one go and makes one copy for the whole upgrade, `phoromatic-pre-59-<timestamp>.db`, which holds the database as it was before either step. A new server made by 0.9.12 has nothing to upgrade and makes no copy. If the copy cannot be made, or a step stops on an internal error, the upgrade waits and retries every five minutes, exactly as described above.

What the step does is close things. It never opens anything. It switches off:

- results shared with other accounts, forced result sharing and public results, in every account;
- **Auto-approve new systems** in every account;
- adding new users to an existing account on sign-up, and the test profile creator, in the server's settings;
- open registration: a server whose registration text was empty or had never been set now shows the closed message;
- the server-wide auto-approve policy, which always ends as "forbidden";
- and it makes the secret that feed links are keyed with.

The policy ends "forbidden" on every upgrade, even if you had set it to "allowed" before; allow it again afterwards if you want it. The accounts' own boxes are switched off either way, and stay off when you allow the policy again, so turn them on in the accounts that want them.

Anything that is open in the server's settings file when the step runs is closed, even after a failed attempt and a rollback, and a value that has been closed stays closed. The before-values in the audit entry come from the first attempt's record; the record of a failed attempt is kept with no age limit, and when the step is tried again, anything still open is closed. Everything it changed is written down before it is changed (if the server stops in the middle, the values from before are kept in `<storage>/migrate-60.before` until the step has finished, so the audit entry still shows the real old values; the file is removed once the database is at 60), in one entry of the server audit (the `migration` entry for schema 60, in `phoromatic-server-audit.log` and the `phoromatic_server_audit` table). It names the backup file, lists for each of the three account settings the accounts that had it on, and shows the server settings as they were. If someone asks why their sharing stopped, that entry is the answer.

Some things change for people, not only for the server. Feed links stop working and need to be made again. Test profiles can no longer be created on the web. Systems wait for approval even in accounts that used to approve automatically. Tell your users before you upgrade.

## Upgrading to 0.9.13: the settings pages

0.9.13 does not change the database: it stays at schema version 60, there is no new upgrade step, and the first start makes no backup copy. You can check with `PRAGMA user_version` before and after; it prints 60 both times. What changes is what people see and what is recorded:

- The account **Settings** page covers one account only, in groups, with a plain line under each option. The server-wide options moved to **Server settings** (see [Who can change server-wide settings](new-server.md#who-can-change-server-wide-settings)), and root's **Admin Config** page lost its forms for ports, proxy and storage (see [Change the setup](new-server.md#change-the-setup)). Tell your server administrators where the options went.
- The **Users** page describes each level as it works, and the account audit gains rows for level changes, new users, the auto-approve box, test options and the client update script.
- A Power User can run commands on the account's test machines, as the table under [User names and levels](new-server.md#user-names-and-levels) says. Nothing changed in that; the page now says it.
- Fixes: a reflected cross-site scripting hole on **Settings**, the schedule page and the benchmark page; values with `&` in them no longer being cut short when saved (clients still receive an `&` written as `&amp;`, so avoid `&` in test option values for now); multiple-choice test options being cleared on save; editing a schedule deleting its uploaded scripts (there is now a checkbox, **Remove the script now set**, to remove one on purpose); a test option containing `;` (now refused with a message); and clients now apply only the test options the server's pages offer, logging and skipping any other name.

A save of the moved server options from a page left open still went through in 0.9.13 and said where the options are now. 0.9.14 removed that.

## Upgrading to 0.9.14: accounts, memberships and the server console

0.9.14 moves the database to schema version 62, in two steps. It runs the way the earlier steps did: once, at the first start, behind a lock, after a checked copy of the database in `storage/backups/`. A server coming from 0.9.13 or 0.9.12 is at schema 60 and takes both steps in one go with one copy, named after the first step, `phoromatic-pre-61-<timestamp>.db`. A server already at schema 61 (a 0.9.14 pre-release) gets `phoromatic-pre-62-<timestamp>.db`. If the copy cannot be made, the upgrade waits and retries every five minutes, exactly as described under 0.9.11.

Step 61 adds memberships. Every user becomes a member of the account they had, at the level they had, and two columns on the user record (whether the server has turned them off, and the account they used last). Step 62 adds two more columns for the password hash described below; it changes no password. Nothing changes for anyone's sign-in. A server administrator role that belongs to nobody who still has an account is removed.

Other things happen at the first start of 0.9.14 that are not database steps:

- The shared copy of the first account's private test repository is removed, once. Before 0.9.14 that copy sat in the server's shared cache where every account could read it. Each account now has its own private repository folder, `accounts/ID/private-repo/view/` in the storage folder, built from its own uploaded tests the first time anyone in that account needs it. Nothing the account uploaded is lost: the uploads are kept as they were, and the view is made from them.
- A marker is written to the server audit (`notice_marker`). It decides who sees the one-time notice described in [What changed in this upgrade](#the-one-time-notice-of-0914).
- The server starts the hourly sweep that finishes interrupted purges.

What people see: a **Server** link for server administrators, with the console described in [Look after the accounts](accounts.md); an account switcher for anyone who belongs to more than one account; a **Last used** line for each member on the **Users** page; and the one-time notice for Group Administrators and server administrators. Root's **Admin** page lost the **Create New Account Group**, **Override User Password** and **Disable User** forms, which are on the console now. Mail the server sends for an account (new systems, warnings, hung systems, result uploads) goes to the members of the account who asked for it, wherever their own account is.

A security fix is part of this release. A request with a padded file path on two of the pages that add a test, and the same trick in an uploaded result file, could read another account's private test definitions. Both are closed. Nothing needs doing on the server after the upgrade.

Results that include a test the signed catalog refused no longer cause the whole result upload to be rejected; the tests that ran are kept and the refused one carries an error. See [the JSON events page](../json-events.md) for the new error codes, `catalog_refused` and `catalog_state_corrupt`.

Passwords: at a user's next sign-in the server stores their password again in PHP's modern hash (bcrypt), made from the password they just typed. Root gets the same, kept in the settings file. The old hash is kept next to it and is not changed, so going back to 0.9.13 still works. Everything that sets a password writes both: a user's own password page, a new user, the console's **Set password**, and `phoromatic.set-root-admin-password`. Nobody is asked to change a password. 0.10.0 drops the old hash; see [Upgrading to 0.10.0](#upgrading-to-0100-passwords).

## Upgrading to 0.9.15: the signed test catalog and the no-phone-home fixes

0.9.15 moves the database to schema version 63, one step, in the same way as the earlier ones: once, at the first start, behind a lock, after a checked copy of the database in `storage/backups/`, named `phoromatic-pre-63-<timestamp>.db`. A server coming from 0.9.13 or earlier takes steps 61 and 62 as well in the same go, and its one copy is named after the first of them. If the copy cannot be made, the upgrade waits and retries every five minutes, as described under 0.9.11. A server made new by 0.9.15 has nothing to upgrade and makes no copy.

Step 63 adds the tables for the signed test catalog (see [The signed test catalog](catalog.md)). The first import adds a `catalog/` folder to the storage folder for the stored bundles. Step 63 changes nothing that already exists. On a server installed from the packages, the first start after the step imports the free catalog bundle that the `benchy-server` package carries, once, and records it in the server audit as `catalog_imported`. A server run from a source tree has no such bundle and imports it by hand; the upgrade notes for that are in the release's runbook, and the command is `benchy server-catalog-import`. After the upgrade, `benchy server-catalog-status` should show the free catalog as `served` and, on a package server, `The bundle that came with this version: imported`.

What people see: a **Test catalog** page in the server console, pins and labels on native tests in schedules, and schedules with a test that needs administrator rights held with a reason instead of failing. All of it is in [The signed test catalog](catalog.md). Machines whose engine is older than 0.6.0 are untouched: they ignore the catalog.

`server-catalog-import` with no file now prints its usage and exits with an error (status 2), so a script notices.

Two smaller changes for servers run from a source tree. Creating an account no longer needs PHP's `mbstring` extension; before, a server without it answered the account page with an error (a 500). `install-sh` now also warns, while it installs, when a PHP extension Benchy needs is not loaded (`dom`, `zip`, `curl`, `mbstring`, `sqlite3` or `ctype`), and names the package to install, for example `apt install php-mbstring`. Install it and restart the Phoromatic server. Package installs bring these in by themselves.

The rest of 0.9.15 closes two small leaks, and one of them concerns every server that was set up before 29 September 2026.

A Phoromatic server can tell openbenchmarking.org its local address and port, so that a machine with the same public address can find it. The setting for that is `AdvertiseServiceOpenBenchmarkRelay`. The shipped default has been `FALSE` since 29 September 2026, but a settings file written before that, or one that never had the line, was still read as `TRUE`, and the server published its address at start and once a day after. From 0.9.15 a missing line means `FALSE`. The server also never publishes while `NoPhoneHome` is on, even if the line says `TRUE`. `NoPhoneHome` is on by default, so in practice the only servers that still publish are ones where someone turned both on on purpose. If you want the old behavior back, set both in the server's settings file, which on a package server is `/var/lib/phoromatic/.benchy/user-config.xml` (the service does not read `/etc/benchy.xml`):

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy user-config-set AdvertiseServiceOpenBenchmarkRelay=TRUE NoPhoneHome=FALSE
    sudo systemctl restart phoromatic-server

The server needs the restart to pick either change up. Turning `NoPhoneHome` off also lets Benchy send the anonymous reports it otherwise holds back; [Things worth knowing](../user-guide/good-to-know.md) lists them.

An address already published earlier is out of Benchy's hands; there is no way for the server to withdraw it.

The other change is for the older PHP client, the one that finds servers with `avahi-browse`. When openbenchmarking.org could not be reached, it used to fetch the list of tests, test descriptions and suites from any server it had found on the network, including one nobody had set up. It now takes those only from a server it was told about: one named on the `PhoromaticServers` line in its own settings, or the one it enrolled with. A client that found its server by itself counts that server as its own from its second run on, after it has saved which server it connected to. A server that has only announced itself on the network is still used for the download cache, but a file from it is accepted only when the test profile gives a checksum and the file matches it; a file without a checksum, or a check turned off with `NO_FILE_HASH_CHECKS`, is accepted only from a server the client was told about. If one address is announced on more than one port, the client keeps the one it was told about. The client's own question to openbenchmarking.org about servers that share its public address is no longer sent while `NoPhoneHome` is on.

The announcement the server makes on the local network under the names `_http._tcp` and `_https._tcp`, which is how the older client finds it, is switched by one setting, `AdvertiseServiceZeroConf` (on by default). Set it to `FALSE` if you do not want the server to announce itself.

## Upgrading to 0.10.0: what changes

0.10.0 moves the database from schema 63 to 67, four steps, in the same way as the earlier ones: once, at the first start, behind a lock, after one checked copy of the database in `storage/backups/`. The copy is named after the first step that runs, so a server coming from 0.9.15 gets `phoromatic-pre-64-<timestamp>.db`; a server coming from an older release takes its earlier steps in the same go and the copy is named after the first of them. If the copy cannot be made, the upgrade waits and retries every five minutes, as described under 0.9.11. A server made new by 0.10.0 has nothing to upgrade and makes no copy. On a source-tree server the first web request after the restart does the work, and the first request can take a little longer than usual.

| Step | What it does |
|---|---|
| 64 | Adds a kind to enrollment codes, so that a code can be a join code. Nothing existing changes. |
| 65 | Adds the tables for suites of catalog tests. Nothing existing changes. |
| 66 | Adds what results that people run themselves need: a table that keeps each uploaded run once, who ran it and what the machine reported about its tests, and the account setting that turns such results on or off (on by default). Nothing existing changes. |
| 67 | Drops the old password hash (next section). This one cannot be undone by older releases. |

What you will see after the upgrade:

- **One certificate for every name.** With the built-in CA (HTTPS mode `internal`, the usual case) the server now makes a single certificate that lists every name and address in `--names`, instead of letting Caddy make one per name. A machine that reaches the server through NAT or a port forward, by an address that is not the server's own, used to fail with "certificate is valid for A, not B"; it works now. The CA and its fingerprint are the ones the server had, so paired machines need nothing. The first start makes the certificate; Caddy restarts for a few seconds when it is made and again when it is renewed (it lasts 30 days and is renewed with 10 left, by a check the service runs every few hours). `server-https-status` says what a client that sends no server name gets and what each name on the list gets. Give the setup every name and address a machine might use (see [Run the setup again](new-server.md#run-the-setup-again)). If the server cannot make the one certificate, it falls back to one per name and says so in `server-https-status`.
- **The server announces itself on the local network**, by default. See [Let machines find the server](new-server.md#let-machines-find-the-server); run `server-announce off` if you do not want that.
- **Join codes** on the Systems page and `enroll-code-create --join`, and the "who are you" answer at `/api/v2/server`.
- **Suites of catalog tests** on the **Build a suite** page and on schedules (see [The signed test catalog](catalog.md#suites-of-catalog-tests)).
- **Administrator tests can run.** A schedule that was held with "Update the engine on this system to 0.7.0 or later" is now released on every machine whose engine is 0.8.0 (the Windows installer of 0.11.0 carries it), subject to the machine being set up or someone at it approving.
- The **Server settings** page shows a red line about old database copies, see below.

0.9.15 already stopped the server from publishing its address to openbenchmarking.org; nothing changes in 0.10.0. The PHP client's upload (`benchy phoromatic.upload-result`) is stricter: it only counts a result as uploaded when the server stored it (the old "Result Uploaded" for a machine that was still waiting for approval was wrong), it sends system logs only when asked, and it talks only to the server it was told about.

## Upgrading to 0.10.0: passwords

Until now the server kept two hashes of every password: the modern one, and the old fast one beside it, so that going back a version still worked. 0.10.0 removes the old one. At its first start, as the last step of the database upgrade (after the checked copy of the database, like every step), every account loses its old hash and keeps only the modern one. Root's password, which lives in the settings file, is converted the same way.

Nobody has to do anything. People who have signed in since 0.9.14 already have a modern hash, and the server keeps it. People who have not (an account nobody has used for a while, or root) have only the old hash. For them the server wraps it: it makes a modern hash from the old one and throws the old one away. The next time the person signs in with their usual password the server checks it through the wrap and replaces it with a plain modern hash. Nobody is locked out and nobody gets a new password.

Check it from the database, read-only (run as the service user; on a package server `sudo -u phoromatic php -r ...` works the same):

    sudo -u phoromatic php -r '$d=new SQLite3("/var/lib/phoromatic/storage/phoromatic.db",SQLITE3_OPEN_READONLY); echo $d->querySingle("PRAGMA user_version"),"\n",$d->querySingle("SELECT COUNT(*) FROM phoromatic_users WHERE Password != \"!\""),"\n";'

It prints `67` and then `0`. `Password` holds `!` and nothing else, and `PasswordLegacyFp` is empty. The column stays only because older releases name it when someone signs in. Then sign in as yourself and as `rootadmin` in a browser.

**The database copies still hold the old hashes.** The copies the server made before earlier upgrades, `phoromatic-pre-59-*.db` up to `phoromatic-pre-64-*.db` from this upgrade in `storage/backups/`, were taken before the old hash was dropped, so they still contain it. The server does not delete them, because they are your way back if an upgrade goes wrong. While any are there, the **Server settings** page shows a red line, for example:

> 3 older database copies in `storage/backups/` still hold the old password hashes. Delete them once you are sure you will not go back to 0.9.15 or older.

(With one copy it says "1 older database copy ... still holds ... Delete it".) The count is every copy made at or before schema step 67. Look at them with `sudo ls -la /var/lib/phoromatic/storage/backups/`, and when you have run on 0.10.0 long enough to be sure, delete the ones you no longer need, for example `sudo rm /var/lib/phoromatic/storage/backups/phoromatic-pre-59-*.db`, one by one or all at once; the line goes away when none are left. Your own backups of the server (copies of the storage folder, a Proxmox backup of the machine) hold the hashes too, and deleting those is up to you.

If a rolled-back server writes old hashes again (see the next section), the server clears them at the first start after you upgrade, with no step to run and no backup.

## Upgrading to 0.12.1: only the engine

0.12.1 changes one thing: the Windows installer carries engine 0.10.1 instead of 0.10.0, which the new Office test in catalog release 3 needs. The server code, the database and the settings are the same as in 0.12.0, so a server on 0.12.0 gains nothing by upgrading. You can skip it, or upgrade for consistency, in which case the steps above apply and nothing else changes. To get the new engine onto a Windows machine, run the 0.12.1 installer on it.

## Upgrading to 0.13.0: engine updates from the server

0.13.0 adds the pieces that let the server hand engine updates to the machines paired with it. The upgrade steps above apply as usual, and the database is unchanged. Nothing changes for your machines until you import a signed engine bundle with `benchy server-engine-import`, as described in [The signed test catalog](catalog.md#engine-updates-from-the-server); until then the server offers no engine and everything runs as before. 0.13.0 is the last release whose Windows installer you have to run by hand on every machine: after it, engines come from the server.

## Going back to 0.25.x: end native tickets first

**End any native tickets before rolling back to 0.25.x.** A native ticket is a benchmark started from **Run a benchmark** (see [Run a benchmark](run-a-benchmark.md)). Do it while the newer server is still running: open **Testing**, **Run a benchmark**, **View All Past Tickets** (the address is `?benchmark/all`), open each ticket marked **Native**, and press **End Ticket**. A job that is already running finishes. An ended ticket is shown with the **Ended** tag, and the page says "Not run (the ticket was ended)" for a system that had not started it.

0.25.x does not know what a native ticket is. It treats one as a Phoronix ticket, and it lists the hidden schedule behind it among the ordinary schedules. Ending the ticket on the older server is not enough, because it leaves that schedule active, and a ticket that was still active when you went back keeps handing its work to your machines.

The rest of the rollback is code only. The database keeps the newer tables, 0.25.x ignores them, and nothing is lost. When you upgrade again the tickets are still there, and **Repeat Ticket** makes an ended one active again.

## Going back from 0.10.0

Going back from 0.10.0 to 0.9.15 or older is code only, as the other steps are, with one exception: **no password works afterwards.** 0.9.15 and older can only check the old hash, and 0.10.0 removed it. After the rollback:

- Every sign-in fails with the usual "The user-name or password did not match our records", for every person and for `rootadmin`. A few tries from one address bring up "Too Many Failed Log-Ins" for some minutes; that is the usual lock-out, not a second problem. Wait it out.
- Machines are not affected. Agents and clients sign in with tokens, so schedules keep running and results keep uploading.
- Nothing is lost and nothing crashes.

To get back in, on the server, as the user the service runs as:

1. Run `sudo -u phoromatic env HOME=/var/lib/phoromatic benchy phoromatic.set-root-admin-password` and set root's password. 0.9.15 writes both hashes.
2. Sign in as `rootadmin`, open the server console's **Users** page and use **Set password** for each person. Tell them their new password.
3. When you upgrade to 0.10.0 again, the passwords you set are the ones that work for those people, and the server removes the old hashes the older release wrote at its first start. People you did not set a password for cannot sign in while you are back, but they have the password they had before once you upgrade again.

When the benchy-server package is replaced by an older version, the 0.10.0 package prints a warning with these steps before it goes. That only works for the package; on a server run from a source tree, this section is the warning.

Restoring the copy this upgrade made (named after the first step it took: `phoromatic-pre-64-*.db` when you came from 0.9.15) instead has every old hash in it, but loses everything written since the upgrade (results, schedules, the audit). It is for a rollback within hours that is going back for another reason. Root's password is in the server's settings file (`phoromatic-settings.pt2so`, in the storage folder), which the copy does not include, so step 1 is needed either way, unless you also put back a copy of that file taken before the upgrade.

The rest of 0.10.0 goes back without trouble:

- **Suites of catalog tests.** A 0.9.15 server does not know native suites. The suite rows stay in the database untouched (step 65 only added tables), but 0.9.15 reads a suite on a schedule as an ordinary test and sends it to the machine as `native:N`, which the machine does not have, so the job fails with `not_found`. Nothing crashes and nothing is lost: the schedule page loads, and the suites and their schedule rows come back when you upgrade again. If scheduled runs matter while you are back, take the suites off the schedules first (**Remove suite** on the schedule page).
- **The certificate.** Caddy goes back to a certificate for each name. The CA and fingerprint are the same. A NAT address fails again with "certificate is valid for A, not B".
- **Announcing, join codes and `/api/v2/server`.** 0.9.15 knows none of them. It does not announce `_benchy._tcp`, and the machines' "Find servers" finds nothing from it. A join code made on 0.10.0 does not work on it; use a pairing string.
- **Enrollment codes** made on 0.10.0 stay in the database and are ignored by older releases except that a join code is not a valid ordinary code.

## Going back from 0.9.15

Going back from 0.9.15 to 0.9.14 or 0.9.13 is code only. They run on the schema 63 database and ignore what they do not know: the catalog tables and the `catalog/` folder stay as they are, and when you upgrade again they are found as you left them, and importing the bundle again changes nothing. After the rollback:

- Machines are not offered the catalog. What they already installed keeps running, but a test they have not installed yet cannot be fetched from the server, and that job fails.
- Version pins on schedules are ignored. The older server sends no version, so each machine runs its own newest version, and the result records the version that ran. A pinned schedule can therefore measure something different until you upgrade again.
- A schedule with a test that needs administrator rights is no longer held. The older server sends the job and the agent refuses it with a message.
- The **Test catalog** page and the labels are gone with the code. Audit rows 0.9.15 wrote stay and are ignored.

The `pre-63` copy is for the case where something breaks. You do not need it for a rollback.

## Going back from 0.9.14

Going back from 0.9.14 to 0.9.13 is code only. 0.9.13 runs on the schema 62 database and ignores what it does not know. After the rollback:

- Accounts made, suspended or deleted in the console are served by 0.9.13 as plain accounts: an active one works, a suspended one is refused at sign-in, and a deleted one is an unknown account. Root's **Admin** page lists the accounts again.
- A person who belongs to several accounts sees only their own account. Their other memberships are kept in the database. Levels set while 0.9.14 was running are what 0.9.13 uses, and a user turned off on the server stays refused. The administrators of their other accounts do not see them on their **Users** page.
- The private repository goes back to the shared copy. 0.9.13 builds it again, for the oldest account only, so other accounts see no private tests until you upgrade again. Nothing is deleted. When you upgrade again each account's own view is rebuilt, but the shared copy that 0.9.13 made is left on disk: its test profiles are ignored, though the names of the oldest account's private suites can show in other accounts' suite lists. Delete the `private` folders under the server's test-profiles, test-suites and scratch folders by hand after the second upgrade.
- The server console, the account switcher and the one-time notice are gone with the code. The notice does not come back for people who dismissed it.
- Audit rows that 0.9.14 wrote stay in the database and are ignored.
- Passwords: because the old hash was kept, everyone can still sign in on 0.9.13, root included. A password changed on 0.9.13 after the rollback is the one that works when you upgrade again; the server notices the old hash moved and ignores the modern one made earlier.

The `pre-61` copy (or `pre-62`, on a server that was already at 61) is for the case where something breaks. You do not need it for a rollback.

## Going back from 0.9.13 or 0.9.12

Going back from 0.9.13 to 0.9.12 is code only: both run on the same database. Rolling back to 0.9.11 or 0.9.10 works on a database at schema 60, as the earlier steps did. The settings stay closed: the older releases honor the same values, so nothing sharing or auto-approving is turned back on by the rollback. Feed links made by 0.9.12 do not work in the older releases, and the older releases' feed links do not work in 0.9.12, so people need new ones after either move. Going back to 0.9.9 still reopens registration on a server that never set it; run `server-registration closed` first.

## Going back from 0.9.11 to 0.9.10

Rolling back to 0.9.10 works on a database that has been upgraded to 59. Install the older packages and start the server; 0.9.10 does not need the new data and ignores it. What changes in the meantime: a suspended account works again on the web and for version 1 clients (paired native agents of a suspended account stay refused), and server roles are ignored, so only root and the old single-account rule apply. Accounts created while you are rolled back have no server role once you upgrade again; grant it then if they need it. The `pre-59` copy is for the case where something breaks; you do not need to restore it for a rollback. Going back to 0.9.10 keeps registration as it was set; going back to 0.9.9 reopens it on a server that never set it (see above).


## A server set up by hand with 0.9.7

You can install `benchy-server` over a server made by hand from the 0.9.7 version of this page, which used the same layout. Run the setup once afterwards; with no flags it only checks and fills in what is missing. A server that was enabled with the stock unit that 0.9.7 shipped runs as root, and is left running as it is when `benchy-server` is installed, because restarting it under the new settings would bring up an empty server. The install prints this warning:

    benchy-server: phoromatic-server is running as root (or is restarting by itself), not as phoromatic, so it was NOT restarted. It will come up as phoromatic with an EMPTY database the next time it restarts or the machine reboots. Stop and disable it now (sudo systemctl disable --now phoromatic-server), then run: sudo benchy-server-setup

Do what it says. If that server kept its data somewhere other than `/var/lib/phoromatic/storage/`, copy it there first (see [Restore, or move to another machine](operations.md#restore-or-move-to-another-machine)). The hand-setup instructions themselves are no longer in this guide; the 0.9.7 version of this page is in the project's history if you need them.

## The catalog and 0.9.14 and earlier

Going back to 0.9.15 from 0.10.0 keeps the catalog as it is. The one thing to look at is a schedule that holds a suite of catalog tests: 0.9.15 does not know suites and sends the suite as if it were a test, which the machine does not have, so that job fails with `not_found`. Nothing is lost and the suite comes back when you upgrade again; take suites off the schedules first (**Remove suite**) if scheduled runs matter while you are back. The rest of this section is about 0.9.14 and 0.9.13.

The upgrade to 0.9.15 added tables, moved the database to schema 63, and the first import adds a `catalog/` folder inside the storage folder (see [the upgrade notes](#upgrading-to-0915-the-signed-test-catalog-and-the-no-phone-home-fixes)). Going back is code only. Older releases do not know the tables and leave them alone, and when you upgrade again they are as you left them.

While you are on the older release the catalog is not offered. Machines keep what they already have and run what they already installed, but a test they have not installed yet cannot be fetched from the server and that job fails.

Version pins are ignored. The older server sends no version, so each machine runs its newest. The result records the version that ran, but a schedule you pinned will not behave as pinned until you upgrade again. If results must stay comparable, do not roll back without taking pins off first.

A held test that needs administrator rights is no longer held either: 0.9.14 and 0.9.13 do not know about holds, so such a job is sent and the agent refuses it with a message.

## The one-time notice of 0.9.14

A server that was already running 0.9.11, 0.9.12 or 0.9.13 shows a box on the main page, **What changed in this upgrade**, to people who had a login before the server first started on 0.9.14. It says, in plain words: that accounts are now kept apart, that the public results page is gone and one account cannot see another's results, that feed links changed, that sign-up is closed, that new systems wait for approval, that the HTTPS, OpenBenchmarking.org contact and native agent settings moved to the server settings, and that each account now has its own private test repository that nobody outside the account can see. Server administrators get an extra line pointing to the **Server** pages.

Only Group Administrators and server administrators see it, because they are the people who have to act on it. Each of them presses **Dismiss** once and it does not come back for that person in that account. A server first made on 0.9.14 shows it to nobody, because every login on it is newer than the server's first start. The box is not shown to root, which is not a user.
