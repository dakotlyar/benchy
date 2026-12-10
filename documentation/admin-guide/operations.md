# Day-two jobs on a Phoromatic server

This page is for the person who looks after a Phoromatic server once it is running: how to tell that it is well, where the disk goes, how to back it up and put it back, what the certificate does over time, what to do when somebody forgets a password, and what to hand over when a new person or machine joins. It assumes you set the server up with [Set up a Phoromatic server on a new Ubuntu 26.04 machine](new-server.md), and it is written so that someone who was not there at the setup can follow it. It covers **Benchy 0.23.1**.

## Is the server well?

Log in as a server administrator. The **Server** row at the top of every page ends with one line of health: the Benchy version, the engine the server hands out (or "no engine served"), whether HTTPS is on, and a colored dot. Green means nothing is wrong. If the line says **storage problem**, the folder that holds the data cannot be written (usually a full or read-only disk); see below. If it says **engine store damaged**, open **Test catalog** and import the engine bundle again, as described in [The signed test catalog](catalog.md#engine-updates-from-the-server).

For more detail, open **Server audit** in the same row (every change to accounts, users and settings, newest first) and, on the server, read the log:

    sudo journalctl -u phoromatic-server -n 50 --no-pager

The server's own log is `/var/lib/phoromatic/.benchy/phoromatic.log` and the web server's is `/var/lib/phoromatic/storage/tls/caddy.log`. The table under [If something goes wrong](new-server.md#if-something-goes-wrong) explains the messages you are most likely to find there. A quick check from a shell, as the service user:

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy server-info

## Disk space and old results

Almost everything the server keeps is in `/var/lib/phoromatic/storage`. To see where the space is:

    sudo du -sh /var/lib/phoromatic/storage/* | sort -h

The folders that grow are each account's results and uploaded files (under `accounts/`), and any copies of the database in `backups/`. The rest, the CA and the catalog, stays small.

Benchy does not delete results on its own. You free space in these ways:

- **Delete results** in an account. Anyone in the account who is not a Viewer can tick results on the **Results** page and press **Delete**. This removes the results and their files from the server. A paired machine keeps its own copy.
- **Delete old database copies.** Each database upgrade made a checked copy in `storage/backups/`. Once you have run on the new version for a while and made a backup of your own, `sudo ls -la /var/lib/phoromatic/storage/backups/` shows them, and you can remove the ones you do not need. While copies from the old password change are still there, the **Server settings** page shows a red line about them.
- **Remove an account you no longer need.** Suspend it, delete it, and then purge it; purging is the step that frees the space, and it cannot be undone. See [Look after the accounts](accounts.md#purge). Back up first.

If the disk fills, the health line says **storage problem**, new results are refused, and the service may fail to start. Free some space first, then start the service again with `sudo systemctl restart phoromatic-server`.

## Back up

Everything the server needs is in `/var/lib/phoromatic/storage`: the database (`phoromatic.db`), every account's results and uploaded files, and the `tls` folder with the built-in CA and its private key. Losing the `tls` folder means a new CA with a new fingerprint, and every paired machine has to be paired again. The settings file is rebuilt by the setup, and the rest of `/var/lib/phoromatic/.benchy` is a cache and the logs, so neither needs to be in the backup.

Copy the storage folder with the service stopped, so that the database is not written to while you copy it:

    sudo systemctl stop phoromatic-server
    sudo mkdir -p /root/backups
    sudo tar -C / -czf /root/backups/phoromatic-$(date +%Y%m%d-%H%M).tgz var/lib/phoromatic/storage
    sudo systemctl start phoromatic-server
    sudo ls -l /root/backups

The archive holds the CA's private key and password hashes, so keep it where only you can read it, and copy it off the machine. `/root` is already private. It is about 18 MB on a new server, most of it Caddy.

Machines that are running a test while the server is stopped keep their results and upload them when it is back, so a short stop at night does no harm.

### A nightly backup

To do the same every night and keep the last two weeks, save this as `/usr/local/sbin/benchy-server-backup` and make it executable with `sudo chmod +x /usr/local/sbin/benchy-server-backup`:

    #!/bin/sh
    # Back up the Phoromatic server's data. Run as root.
    set -eu
    dest=/root/backups
    keep=14
    mkdir -p "$dest"
    chmod 700 "$dest"
    systemctl stop phoromatic-server
    trap 'systemctl start phoromatic-server' EXIT
    tar -C / -czf "$dest/phoromatic-$(date +%Y%m%d-%H%M).tgz" var/lib/phoromatic/storage
    trap - EXIT
    systemctl start phoromatic-server
    ls -1t "$dest"/phoromatic-*.tgz | tail -n +$((keep + 1)) | xargs -r rm --

Then ask cron to run it at 03:30 every night. Put this one line in `/etc/cron.d/benchy-server-backup`:

    30 3 * * * root /usr/local/sbin/benchy-server-backup

A backup that stays on the same machine does not help if the machine is lost. Copy the files in `/root/backups` somewhere else, and keep them private, because they hold the CA's private key and the password hashes. Once, try a restore (below) on a spare machine, so that you know the backup works before you need it.

## Restore, or move to another machine

To put a backup, or the storage folder of another server, onto a machine, install the two packages there, but do not run the setup yet. Then:

1. Unpack the data into `/var/lib/phoromatic/storage/` and give it to the service user. The numbers behind the `phoromatic` user differ from machine to machine, so always set the owner:

       sudo tar -C / -xzf /root/backups/phoromatic-20261107-0425.tgz var/lib/phoromatic/storage
       sudo chown -R phoromatic: /var/lib/phoromatic/storage

   Unpack only the `storage` folder, as above. If you unpack a path that includes `/var/lib/phoromatic/.benchy`, `tar` makes that folder owned by root and the server cannot write its log or its lock file there. In that case the service will not start, and its log says so in plain words: `The Phoromatic Server could not start: ` followed by the path, who owns it, and the `chown` command that fixes it. Running `sudo benchy-server-setup` repairs the owner of the service's home folder (`/var/lib/phoromatic`, if a restore left that one owned by root too) and of everything inside `.benchy` and the storage folder, and it tells you which files it changed. It only looks at folders inside the service's home. If you gave `--storage-path` a folder somewhere else, the setup says that its owner is not looked at or changed, and you set it yourself with `chown`. `sudo benchy-server-setup --check` reports a wrong owner as `DIFFERENT` without changing anything.
2. Run the setup with the names, and nothing else:

       sudo benchy-server-setup --names server.example.com,203.0.113.10

The setup finds the accounts in the database and the CA in the `tls` folder. It says how many accounts it found, asks for no new account, and starts the server with the same CA fingerprint. Machines that were paired to the old server reconnect once the new one answers at the same name. If the new machine has a different name or address, put it in `--names`, and point the name at the new machine.

A new, empty `--storage-path` is a new server, not a restore: it needs `--admin-user`, `--admin-email` and a password, like a first run. If a database already exists in Benchy's fallback folder, `/var/lib/phoromatic/.benchy/phoromatic/`, the setup refuses to start a second server beside it unless you name that folder with `--storage-path` or move the old one away.

## The certificate, in plain words

There are two certificates, and they behave differently.

The **certificate authority (CA)** is made once, by the setup. It lives in the `tls` folder of the storage folder, and its fingerprint (a 64-digit SHA-256 value) is what every paired machine trusts. You do not renew it, and it does not change when you upgrade. If the `tls` folder is lost, the server makes a new CA with a new fingerprint, and every machine has to be paired again, which is why the folder is in the backup. To read the date the CA expires:

    sudo openssl x509 -in /var/lib/phoromatic/storage/tls/caddy-data/pki/authorities/local/root.crt -noout -subject -enddate

The **server certificate** is the one a browser or a machine actually sees. The CA signs it for the names and addresses you gave the setup, it lasts 30 days, and the service renews it by itself with 10 days left, checking every few hours. The web server restarts for a few seconds when that happens. You do nothing as long as the service is running. If you start the server by hand instead of through systemd, it only checks at start, so restart it before the 30 days are up. To see what a machine would get for each name:

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy server-https-status

If a name or address changes, run the setup again with the new list (see [Run the setup again](new-server.md#run-the-setup-again)). Machines paired by an address you leave out have to be paired again. If you use your own certificate file, you renew it yourself, and the **Server settings** page warns server administrators when it is about to expire; [Built-in HTTPS for the Phoromatic server](../https.md) has the details.

## Forgotten passwords

A person who forgets their password asks a server administrator. Open **Server users** in the **Server** row, find the person, type a new password twice and your own password in the third box under **Set password**, and press the button. The old password stops working at once. Tell the person the new one in a way you would trust with a password, and ask them to change it on their own **Password** page (under **Account** in the main menu).

If it is a server administrator who is locked out, another server administrator can do the same. If nobody can sign in, use root. On the server, set root's password:

    sudo -u phoromatic env HOME=/var/lib/phoromatic benchy phoromatic.set-root-admin-password

It asks for the new password, at least six characters. Then sign in on the welcome page with the user name `rootadmin` and that password. Root has no account and no main menu, only the **Server** row, and it can set any user's password on **Server users**. If you also need to give someone the server administrator role again, use `server-admin-grant` (see [Who can change server-wide settings](new-server.md#who-can-change-server-wide-settings)).

Machines do not use passwords. They sign in with tokens, so a password reset never interrupts a schedule.

## Handing over a server, or a machine

When you hand the server to someone else, give them this page, the [setup page](new-server.md) and the following, written down somewhere they can reach:

- The address people use, and every name and address you gave `--names`.
- The login of at least two server administrators (so that one can reset the other's password), and where the root password is kept.
- The CA fingerprint, so that people can check it against what a machine shows when it pairs. It is on the **Systems** page, in the box that makes pairing strings.
- Where backups go, when they run, and who last tried a restore.
- Where updates come from: **Server settings**, **Server updates**, and the release page on GitHub.

When someone is getting a new test machine, they need four things from you:

1. The Benchy installer for the machine's system. On Windows that is `Benchy-Setup-0.23.1.exe` from the 0.23.0 release on [GitHub](https://github.com/dakotlyar/benchy/releases), which is the only place it is published; the server does not hold it. A machine that cannot reach GitHub, for example one behind a company firewall, needs you to download the file, check it, and give it to them. Check it with the `.sha256` file that sits next to it on the release page: on Windows, `certutil -hashfile Benchy-Setup-0.23.1.exe SHA256` prints the checksum to compare. A machine already paired with the server later updates itself from the server (see [Engine updates from the server](catalog.md#engine-updates-from-the-server)).
2. A **join code** or a **pairing string**. Open **Systems** and find **Enroll A Native System**. Type a label for the machine and press **Make a join code**, or **Enroll a new native system** for a pairing string. A join code is short enough to read over the phone, works once and lasts an hour; a pairing string lasts 24 hours.
3. The server's address, if the machine does not find the server by itself.
4. The page that shows them what to do with it: [Pair this machine](../user-guide/pair-this-machine.md). For a machine at a company desk, [On a work PC](../user-guide/install.md#on-a-work-pc) says what the person will be asked to approve.

After they pair, the machine appears on **Systems**. If your account does not approve new systems automatically, an administrator of the account approves it there (see [Approving new systems](new-server.md#approving-new-systems)).
