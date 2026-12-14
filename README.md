# Benchy 0.25.0
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="pts-core/static/images/brand/benchy-phoromatic-dark.svg">
  <img alt="Benchy" src="pts-core/static/images/brand/benchy-phoromatic-light.svg" height="40">
</picture>

## Start here

Benchy is a benchmarking tool for your own computers, with a server that sends them scheduled work and collects the results. This is Benchy 0.25.0, with engine 0.21.0 and desktop client 0.22.0. The guides below are written for people, not as a command reference, and each one starts from nothing. Pick the one that matches what you are doing.

| If you are | Start with |
|---|---|
| Sitting at a Linux or Windows computer and want to run a benchmark, or pair it with your team's server | The [user guide](documentation/user-guide/index.md). It begins with installing Benchy, including the Debian package and the Windows installer, then runs a first benchmark and shows how to pair the machine. On a company Windows PC, read [On a work PC](documentation/user-guide/install.md#on-a-work-pc) first. |
| Setting up or looking after a Phoromatic server (Ubuntu 26.04) | The [administrator's guide](documentation/admin-guide/index.md): install the two packages, run the setup, update the server from its web page, back it up and hand it over. |
| Writing a Benchy test for a desktop program on Windows | The [application test guide](documentation/app-test-guide/index.md). |

The upstream Phoronix Test Suite documentation, kept below, still describes the command line and the test format, but it knows nothing about the Phoromatic server, pairing or the Windows client.

**Benchy** is a personal fork of the Phoronix Test Suite, developed by
Phoronix Media. It's one of the most comprehensive testing and benchmarking
platforms available for Linux, Solaris, macOS, Windows, and BSD operating
systems, allowing for carrying out tests in a fully automated manner from
test installation to execution and reporting. All tests are meant to be
easily reproducible, easy-to-use, and support fully automated execution.
Benchy, like upstream, is open-source under the GNU GPLv3 license.

[Benchy command reference, an older reference](documentation/benchy.md) (also available as
[HTML](documentation/benchy.html) and [PDF](documentation/benchy.pdf); see the
[upstream Phoronix Test Suite documentation](https://github.com/phoronix-test-suite/phoronix-test-suite/blob/master/documentation/phoronix-test-suite.md)
for the original).

Benchy itself is an open-source framework for conducting automated tests
along with reporting of test results, detection of installed system
software/hardware, and other features. This framework is designed to be
an extensible architecture so that new test profiles and suites can be easily
added to represent performance benchmarks, unit tests, and other quantitative
and qualitative (e.g. image quality comparison and pass/fail) measurements.
Available through OpenBenchmarking.org, a collaborative storage platform
developed in conjunction with the Phoronix Test Suite, are more than 600
individual test profiles and more than 200 test suites available by default
from Benchy. Independent users are also able to upload their test results,
profiles, and suites to OpenBenchmarking.org.

A test profile is a single test that can be executed by Benchy -- with a
series of options possible within every test -- and a test suite is a
seamless collection of test profiles and/or additional test suites. A test
profile consists of a set of Bash/shell scripts and XML files while a test
suite is a single XML file. Modules for Benchy also allow for integration
with git-bisect and other revision control systems for per-commit regression
testing, system sensor monitoring, and other extras.

[OpenBenchmarking.org](https://www.openbenchmarking.org/) also allows for
conducting side-by-side result comparisons, a central location for storing and
sharing test results, and collaborating over test data.
[Phoromatic](https://www.phoromatic.com/) is a complementary platform to
OpenBenchmarking.org and the Phoronix Test Suite for interfacing with Phoronix
Test Suite client(s) to automatically execute test runs on a timed, per-commit,
or other trigger-driven basis. Phoromatic is designed for enterprise and allows
for the easy management of multiple networked systems running Phoronix Test
Suite clients via a single web-based interface.

The command reference is the included HTML/PDF documentation within the benchy
package and the [documentation directory](documentation/). It is an older
reference, taken from upstream, and it isn't kept up to date. Use the three
guides there instead: the
[user guide](documentation/user-guide/index.md) for someone who runs Benchy on
their own machines, the
[administrator's guide](documentation/admin-guide/index.md) for the person who
runs a Phoromatic server, and the
[application test guide](documentation/app-test-guide/index.md) for someone who
wants to write a Benchy test for a desktop program on Windows.

## Installation & Setup

Benchy is supported on Linux, *BSD, Solaris, macOS, and Windows systems.
However, the most full-featured and well supported operating system for
conducting the tests is Linux with some non-basic functionality not being
available under all platforms. Benchy is compatible with all major CPU
architectures (e.g. i686, x86_64, ARM / AArch64, RISC-V, POWER 64-bit), but
not all of the test profiles/suites are compatible with all architectures.

Benchy can be installed for system-wide usage or run locally without
installation from the extracted tar.gz/zip package. The only hard dependency
of Benchy is having command-line support for PHP installed. A
complete PHP stack (e.g. with web server) is **not** needed, but merely the
PHP command-line support, which is widely available from operating system
package managers under the name `php`, `php7-cli`, `php5-cli`, `php7` or
`php8`.

## Usage

The process to download, install/setup, execute, and report the results of a
benchmark can be as simple as a command such as `benchy benchmark smallpt` to
run a simple CPU test profile. If wishing to simply install a test, it's a
matter of running `benchy install <test or suite name>` and to run it's
`benchy run <test or suite name>`. There's also a batch mode for
non-interactive benchmarking by first running `benchy batch-setup` and then
using the `batch-run` sub-command rather than `run`. For more guidance see
the [older reference](documentation/benchy.md).

Viewing installed system hardware and software is available via
`benchy system-info`.

Facilitating a result comparison from OpenBenchmarking.org can be done by
running, for example, `benchy benchmark 1204293-BY-PHORONIX357` if wishing to
compare the results of the
`https://openbenchmarking.org/result/1204293-BY-PHORONIX357` result file.

## Reporting a problem

Bugs and questions go to
[GitHub Issues](https://github.com/dakotlyar/benchy/issues). Report security
problems privately, as described in [SECURITY.md](SECURITY.md).
