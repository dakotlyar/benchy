# Benchy administrator's guide

This guide is for the person who installs and looks after a Benchy Phoromatic server: the machine that holds the schedules, hands out jobs to test machines and collects their results. It is written so that someone who was not there at the setup can run the server: where things are, how to update it, how to back it up, and what to do when something goes wrong. If you only run benchmarks at a desk, you want the [user guide](../user-guide/index.md) instead. It covers **Benchy 0.25.0**, with engine 0.21.0 and desktop client 0.22.0, on **Ubuntu 26.04**. That is the only system the setup was built and checked on.

## Chapters

1. [Set up a Phoromatic server on a new Ubuntu 26.04 machine](new-server.md): from a fresh headless server and the two Debian packages, `benchy` and `benchy-server`, to a server that is reached over HTTPS, with its first account and its first paired machine. It also covers how machines find the server and join it with a join code, names and NAT, updating the server from its web page or the command line, removing it, and the messages you are most likely to meet.
2. [Day-two jobs](operations.md): how to tell the server is well, where the disk goes and how to free it, nightly backups and restoring, what the certificate does over time, forgotten passwords, and what to hand over to a new administrator or a new test machine.
3. [Look after the accounts](accounts.md): the server console that server administrators use to make, rename, suspend, delete and purge accounts, how one login belongs to several accounts, turning users off and setting passwords, and the audit pages.
4. [Company sign-in (SSO)](company-sign-in.md): letting people sign in with the account they already have at work, through any OpenID Connect provider, with Keycloak as the worked example, how people are linked to Benchy users, and what to do when someone leaves or the provider is down.
5. [The signed test catalog](catalog.md): getting the signed catalog of tests onto the server, checking what it holds, pinning a schedule to a version, building suites from catalog tests, the free and non-free labels, and what happens to tests that need administrator rights.
6. [Old versions](old-versions.md): the upgrade and going-back notes for releases 0.9.10 to 0.13.0, for a server that is a long way behind.
7. [Baseline mode: suites, the Loops pages and Unattended PCs](baseline-mode.md): building a suite that runs in a loop, reading the loops on the server, and what a loop that restarts a PC does to the Unattended agent on it (engine 0.19.0).
8. [The Tests page](tests-page.md): the list of native tests your account can run, its filters and a test's own page, the tests that machines report, and where the PHP engine's test profiles went (Classic (PHP) tests).
9. [Run a benchmark](run-a-benchmark.md): starting some tests or a suite on the machines you pick, reading the ticket page, why a system is held, End Ticket, Repeat Ticket and Remove Ticket, and where the PHP form went.
10. [The PHP engine is hidden for new work](php-engine.md): what the server and the desktop client no longer offer, what keeps working, the server setting and the client's `showPhp` key that bring it back, and two traps for servers that still have PHP machines.

## Where to look next

| Page | What it is for |
|---|---|
| [`https.md`](../https.md) | How the built-in HTTPS works: certificate sources, the plain-HTTP modes, how clients trust the server, and sizing the PHP workers. |
| [`deploy/deployments.md`](../../deploy/deployments.md) | How the Debian packages are built, and what they install, including `benchy-server`. |
| [Pair this machine](../user-guide/pair-this-machine.md) | The test machine's half of pairing, for the people you hand pairing strings to. |
| [Installing Benchy](../user-guide/install.md#on-a-work-pc) | What a person at a company Windows desk will be asked to approve, so that you can tell their IT team. |
