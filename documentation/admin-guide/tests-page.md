# The Tests page

The **Tests** page on your Phoromatic server lists the tests that Benchy's own engine (the native engine) can run, with the facts you need to choose between them: what each one measures, where it runs, how long it takes, what license it has and which catalog it came in. It is for anyone who signs in to an account on the server, and especially for the person who decides what the account's machines should run. By the end of this page you will know how to find a test, how to read its page, where the tests of the older PHP engine went, and what the page says when something is missing.

If you want the same list without opening a server, the user guide has it in one table: [The native tests](../user-guide/native-tests.md). This page is about the server's view of it, which shows what *your* server holds and what *your account* may see.

## Open it

Choose **Tests** in the main menu. The page is called **Tests**, with the line "The tests Benchy's own engine runs, from the signed catalog and from your systems." Beside it are the tabs **Build a suite**, **Local suites** and **Private repository**, and two buttons at the top right, **Build a suite** and **Run a benchmark**. A Viewer does not see the two buttons.

![The Tests page: the list of catalog tests grouped by category](images/server/tests-page.png)

The list is the **Catalog tests** table. The number next to the heading is how many tests it holds, one row for each test however many versions it has. The rows are grouped by category in a fixed order: CPU, Memory, Storage, Graphics, Network, Whole system and Applications. Each row shows:

| Column | What it is |
|---|---|
| Test | The test's name, which opens its own page, and under it the id, such as `benchy/compress-zstd`. A **Needs administrator** tag under the id means the test installs for all users or runs as administrator. |
| Version | The newest version, and "+2 older" when the catalog holds earlier ones too. |
| Platforms | Linux, Windows or both. |
| Category | The category the row is grouped under. |
| License | The license of the program the test measures, as the catalog states it. A **Non-free** tag means the test is for a product with license terms of its own. |
| Catalog | **Free**, **Non-free**, or the name of a named catalog such as **Games**. |
| Run length | **Short** (up to 5 minutes), **Medium** (up to 20) or **Long** (more). |

What the list holds depends on the catalogs the server has imported and on which of them your account has been given (see [Who gets which catalog](catalog.md#who-gets-which-catalog)). Every account sees the Free catalog. An account that has not been given Non-free or Games sees no trace of them: not their tests, not their names, and no filter for them.

## Tests your systems report

If a machine paired with your account has a test that no signed catalog holds, such as a test written for that machine and kept on its disk, a second table appears under the first, **Reported by your systems**. It has the same columns with one more, **Reported by**, which names the systems. The Catalog column says "On the system". A test the machines report can be run from **Run a benchmark** on the machines that have it. The table is not there when no machine reports one.

## Find a test

Press **Filter and search** to open the filter card. It stays closed until you use a filter, and opens by itself when one is in effect.

![The filter card open, with Windows and tests that need administrator rights chosen](images/server/tests-filtered.png)

The search box looks in a test's name, its id and what it says it measures, so "compress" finds the compression tests. Under it are rows of buttons, and each row narrows the list:

| Row | Choices |
|---|---|
| Category | All, CPU, Memory, Storage, Graphics, Network, Whole system, Applications, Other |
| Platform | All, Linux, Windows, macOS |
| Catalog | All, and each catalog your account may see. This row is not shown when your account sees only one catalog. |
| Administrator | All, **Not needed**, **Needed** |
| Run length | All, Short, Medium, Long |

The filters work together: Windows and **Needed** shows the Windows tests that need administrator rights. **Clear filters** puts everything back. The filters are part of the address, for example `?tests&os=windows&admin=only`, so you can bookmark a view or send it to a colleague. A value in the address that is not one of the choices above is ignored on its own: that filter is dropped and the others still apply. When nothing matches you get "No tests match" and the same **Clear filters** link.

## A test's own page

Select a test's name to open its page.

![The page of one test, PassMark PerformanceTest](images/server/test-page.png)

At the top is what the test measures, then a list of facts: its catalog, category, tags, run length and license, and under **Rights** whether it needs administrator rights, with the name of the product it installs for all users. Below that is a card for each version the catalog holds. It says which platforms the version runs on, the oldest engine that can run it, and its license, and then lists the options it takes, with the default and the choices. These are the options you can set when you put the test in a suite (see [Suites of catalog tests](catalog.md#suites-of-catalog-tests)). At the bottom, **Recent results with this test** lists your own account's recent results for it, or says there are none yet. Another account's results never show here.

A test that your account is not allowed to see answers exactly as a test that does not exist: the page is "not found". That is on purpose, so that nobody can find out what is in a catalog they do not have.

## The tests of the PHP engine: Classic (PHP) tests

Until this release the Tests page (then called **Test profiles**) listed the tests of the Phoronix (PHP) engine, the several hundred profiles inherited from the Phoronix Test Suite. They are still there, one step out of the way. At the bottom of the Tests page is a link, **Classic (PHP) tests**. It opens a page of the same name, which says "Test profiles of the PHP engine, which is frozen. For Benchy's own tests see Tests." and lists the profiles by group (Disk, Graphics and so on) with their usual run times.

![The Classic (PHP) tests page](images/server/tests-classic.png)

The link is always there, and the page answers at `?tests_classic` whether or not the server offers the PHP engine for new work. Links from older results and suites to a PHP profile, such as `?tests/pts/c-ray`, still open the profile's page. Looking at the list changes nothing; what a server lets you *do* with PHP tests is the subject of [The PHP engine is hidden for new work](php-engine.md).

## When the page is empty

On a server with no catalog imported yet, the page says "No test catalog is imported on this server yet." A server administrator gets a link to **Server settings, Test catalog**, where the catalog is imported (see [The signed test catalog](catalog.md#getting-the-catalog-onto-the-server)). Everyone else is told to ask their server administrator. If a catalog is imported but holds no tests, the page says "The catalog on this server offers no tests."

## Where to go from here

- To put tests to work now, see [Run a benchmark](run-a-benchmark.md).
- To combine tests with settings you choose, build a suite: [Suites of catalog tests](catalog.md#suites-of-catalog-tests).
- To keep tests on a timetable, use a schedule; [The signed test catalog](catalog.md) explains pinning a schedule to a version.
