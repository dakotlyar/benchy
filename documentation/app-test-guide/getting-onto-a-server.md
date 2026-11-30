# Getting the test onto a server

A finished test on your own machine is only half the job. This page is for the person who wrote an application test, or looks after the Benchy server the test is meant for, and wants other machines to run it. It covers the three things that stand between a validated test folder and a scheduled run: declaring any picture, document or other data file the test ships with, giving tasks different weights in the score, and the steps that carry the test from your folder to a server, using only the server's web pages.

It describes engine 0.15.0, the first engine with asset declarations and task weights, and the Benchy server release that carries that engine.

## Data files the test ships with

Most tests download everything they need, and `files.toml` pins each download by size and checksum. Some tests ship a small file of their own that is not code: the photo an image editor opens, a sample document, a short video. These are data files, and a test that carries one has to say where it came from and under what license, because the catalog it lands in is a public one.

You declare each one in `PROVENANCE.toml`, the file that records where the test came from. Add one `[[asset]]` table per file:

```toml
[[asset]]
path = "photo.jpg"
sha256 = "<64 lowercase hex characters>"
license = "LicenseRef-Public-Domain"
license_class = "free"
source_url = "https://example.com/where-the-photo-came-from"
```

Those five keys are required. `title`, `author`, `notes` and `modified` are optional, and are the place for anything else you want a reader to know about the file. `path` is the file's place inside the test folder. `sha256` is the file's checksum; on Windows, `Get-FileHash photo.jpg -Algorithm SHA256` prints it (use lowercase). `license` is an SPDX license identifier where one exists. For a picture you took yourself and gave away, or one that is in the public domain, use `LicenseRef-Public-Domain`; `CC0-1.0` counts as free too.

### What may be bundled

An asset is a picture, a document, a sound, a video or a font, never something that runs. These extensions are accepted:

| Kind | Extensions |
|---|---|
| Pictures | `.jpg .jpeg .png .gif .bmp .tif .tiff .webp .heic .heif .avif .jxl .svg .ico .psd .exr` |
| Camera raw | `.cr2 .cr3 .nef .arw .dng .orf .rw2 .raf` |
| Audio | `.wav .mp3 .flac .ogg .opus .m4a .aac` |
| Video | `.mp4 .mkv .avi .mov .webm .m4v` |
| Documents | `.pdf .docx .xlsx .pptx .odt .ods .odp .rtf .txt .csv` |
| Fonts | `.ttf .otf .woff .woff2` |

Everything else is refused as an asset: scripts, programs, installers, archives such as `.zip`, and any document that can hold macros (`.docm`, `.xlsm`, and the old binary Office formats `.doc`, `.xls` and `.ppt`). A file that a test needs and that is an archive or a program is not an asset. It is a download, and belongs in `files.toml` with its URL and checksum.

### Free and non-free assets

An asset follows the rule for the test it sits in. A test goes into the Free catalog only if everything in it is free. So an asset with `license_class = "free"` and a license from the same list of accepted free licenses the test itself is checked against keeps the test in the Free catalog. An asset of any other class, or whose license is not an SPDX identifier on that list, moves the whole test to the Non-free catalog. Validation tells you when this is about to happen, as a hint rather than a failure, so that you notice before you publish.

### Checking assets

Run `benchy-engine test validate` on the folder, and `benchy-engine test validate --profile catalog` before you hand the test on. The catalog profile is the strict one. These are the messages about assets:

| Code | What it means | What to do |
|---|---|---|
| `provenance_incomplete` | An `[[asset]]` is missing one of `path`, `sha256`, `license`, `license_class` or `source_url`. | Fill in the key it names. |
| `provenance_invalid` | The file is not in the folder, the `sha256` is not 64 lowercase hex characters, the checksum does not match the file ("hashes to ..., not the sha256 listed"), the extension is not a data type, or `license_class` is not one of `free`, `non-free`, `retail`, `restricted`, `unstated`. | If you replaced the file on purpose, list the new checksum. If you did not, you have the wrong file. |
| `asset_makes_private` | The asset is not free, or its license is not an SPDX identifier, so the test will go in the Non-free catalog. | Fine if that is what you want. Otherwise correct the license, or use a different file. |
| `asset_undeclared` | The folder holds a picture, document, audio, video or font file that no `[[asset]]` or `[[files]]` entry lists. | Add the `[[asset]]`, or take the file out of the folder. |

`asset_undeclared` is a warning while you work and an error under `--profile catalog`, and so are `provenance_invalid` and `provenance_incomplete`. `asset_makes_private` is a hint in every profile.

The checksum is there for a reason that matters to scores. If someone swaps the photo for a different one and nobody updates the checksum, every machine would measure a different job and still print numbers that look comparable. A changed asset is therefore caught, and a changed asset that is wanted is a new version of the test.

## Weights

A score is normally a plain harmonic mean in which every task counts the same; [Scoring notes](scoring.md) explains the arithmetic. From engine 0.15.0 a task can count more or less than its neighbors by carrying a `weight` in `baselines.toml`:

```toml
[[task]]
group = "Editing"
key = "Launch"
baseline_s = 0.31
weight = 0.5
```

A weight is above 0 and at most 100, and a task with no weight counts as 1. Inside a group, the score is the weighted harmonic mean of its tasks: the sum of the weights divided by the sum of each weight divided by its task's score. A weight of 0.5 makes a task count half as much as a task with weight 1. Groups cannot be weighted; Overall is still the plain harmonic mean of the group scores. A task that should not count at all is not given a weight of 0. It is printed as information instead, as the scoring notes describe.

Two rules come with weights.

1. **Set `min_engine = "0.15.0"` in `benchy-test.toml`.** An engine older than 0.15.0 does not know the key and refuses the file, so the test would fail on any machine that has not updated. `test validate` checks this and gives an error, `weights_min_engine`, in every profile. The message names the file and the setting.
2. **A weight is part of the baselines.** Changing one changes what every score means, so it is a new major version of the test, the same as changing a baseline or adding a task.

Every result from a weighted or unweighted test now carries one more information line, `baselines`, a short code made from the baselines and weights the score was worked out with. If two results show different codes, they were scored against different baselines and should not be compared. A task with a weight other than 1 shows it on its own line, for example `benchy/photocraft-bench: task.Editing.Launch = 0.58 s / 465.0 (weight 0.5)`.

## From your folder to a scheduled run

A test in a folder on your machine is private to it. For a test to run on a server's machines, three things have to happen, and the second is done by the person who publishes the signed catalog, not by you. Nothing here needs a terminal on the server.

1. **Validate against the catalog rules.** A catalog test has an id that starts with `benchy/`, so in `benchy-test.toml` change the id from `private/<name>` to `benchy/<name>`, with lowercase letters, digits and `.`, `_` or `-` after the slash. Then run `benchy-engine test validate <folder> --profile catalog`. It must come back with no errors; the catalog profile also wants `min_engine` and the platforms to be set. Fix `PROVENANCE.toml` first: what the test measures, who makes it and under what license. A test whose license cannot be read as free goes to the Non-free catalog. Do not use `test publish --to` for this step: that command checks the test as a server's own test, and refuses an id that starts with `benchy/`.
2. **Hand the folder to the catalog maintainer.** Only the signed catalog can carry a test to every server, and only the person who holds the signing key can sign it. Give them the validated folder. They add it to the catalog source, build a release and sign it. Once it is published, both bundles are attached to the Benchy release on GitHub for the version your server runs: the engine bundle and the public catalog bundle. The server fetches them itself (see step 3), so the administrator downloads nothing. If it cannot, you download the two `.zip` files from the release page and import them by hand. <!-- unverified: how the maintainer's build step is described to authors; it is deliberately a manual hand-off and there is no publish command for it -->
3. **Get the bundles onto the server in the web UI.** The easy way, for a server that can reach the Internet: the administrator signs in, opens **Server**, then **Server settings**, finds **Server updates** and presses **Check GitHub**. The server fetches the engine, components and public catalog bundles from the release itself, and lists a line for each. If that does not bring the test in, import the downloaded files by hand. The administrator signs in, opens **Server** in the menu, then **Test catalog** in the strip of links under the page title. The two imports are on the same page, but not in the order you need them: **Import a catalog bundle** is near the top, and the **Engine updates** section is further down, below the tables. Do them in this order:
    1. Scroll to the **Engine updates** section, choose the engine bundle (`benchy-engine-bundle-N.zip`) beside **Import an engine bundle** and press **Import**. The engine's row then reads **Offered**. A test that uses weights needs engine 0.15.0, so the engine goes first.
    2. Scroll back up to **Import a catalog bundle**, choose the catalog `.zip` and press **Import**.
    3. Look at the table on the same page. The test appears with its version, under Free or Non-free.

   Importing a catalog bundle replaces the server's built-in list of tests with the catalog's own list, so the list of tests you can pick for a schedule changes when you import. Expect that; it is not a loss.

   [The signed test catalog](../admin-guide/catalog.md) describes both routes and the messages a refused bundle gives.
4. **Schedule it.** Add the test to a schedule as you would any catalog test and aim it at the machines. Until a machine has checked in with the new engine, the test's page may say "no system has reported the test yet". That is normal. It only means no machine has run the test so far, and it goes away once the first machine checks in. A test that drives a window needs a signed-in desktop on the machine, so the machine's server agent must run **At the desk** (Settings, Server agent; see [Settings](../user-guide/settings.md)), with someone logged in and the screen unlocked. Leave the machine alone during a run: touching the mouse or keyboard stops it with "Input from the keyboard or mouse during ...: the timing is not trusted".

   A machine should use one mode only. If it was set up Unattended earlier and then paired again for a user at the desk, Benchy refuses to start the At the desk agent and says "This computer is paired twice". Pick the mode you want for that machine and drop the other: in Settings, Server agent, choose which pairing to keep, as [Fix a computer that is paired twice](../user-guide/settings.md#fix-a-computer-that-is-paired-twice) describes. From a command prompt the same choice is `benchy-engine agent reset --keep user` or `benchy-engine agent reset --keep unattended`. [Corporate machines](corporate-machines.md) covers what a managed computer does to the run.
5. **Let the machines update.** A paired machine is offered the new engine when it next checks in, and updates from the server's own copy. On the machine, open Settings, then **Updates**. It shows the newer engine the server offers, and pressing **Update to ...** (or **Update all**) installs it. Nothing is installed while a test is running. A machine still on an older engine is not given a test that needs 0.15.0. <!-- unverified: the wording the schedule page and the machine's page use for a test held back by min_engine; the page for pinned versions says "needs engine X or later" -->
6. **Read the result.** On the server, open the result from the **Results** page. It shows Overall, each group and the seconds for each task. The test's information lines are in the system **Notes** of the result page: each line starts with the test's id, for example `benchy/photocraft-bench: PhotoCraft render path = CPU (...)`, `benchy/photocraft-bench: baselines = de524a30a570` and, for any task that has a weight, `benchy/photocraft-bench: task.Editing.Launch = 0.58 s / 465.0 (weight 0.5)`. This is the place to check which render path and which baselines a result used. It needs Benchy server 0.17.0 or later; on an older server the lines are not shown.

## When it goes wrong

| What you see | Why | What to do |
|---|---|---|
| `weights_min_engine` from validate | `baselines.toml` has a `weight` but `min_engine` is below 0.15.0. | Set `min_engine = "0.15.0"` in `benchy-test.toml`. |
| `asset_undeclared` | A data file is in the folder and not listed. | Add an `[[asset]]` for it. |
| The checksum "hashes to ..., not the sha256 listed" | The file changed after you wrote its entry. | Put the new checksum in the entry, if the change was meant. |
| `asset_makes_private` hint | The asset is not free. | Check the license, or accept the Non-free catalog. |
| The server refuses the catalog bundle: `rollback`, `bad_signature` and the others | See the table in [The signed test catalog](../admin-guide/catalog.md#what-the-server-says-when-it-refuses-a-bundle). | Follow it. |
| validate warns that a script line has a shape antivirus may block (`script_av_shape`) | A line in a script opens a socket, uses HMAC, loads code with `Add-Type`, or runs code from memory or an encoded string. Security software on a work machine may stop a script that does. It is a warning only and never stops a test being packed. | Let the application's own tool do the talking, as [Corporate machines](corporate-machines.md) describes. If the line is meant, run the test on a work machine before you hand it on. |
| validate says the id is in the `benchy/` repo (`reserved_repo`) | You validated or published a `benchy/` id as a server's own test (`test publish --to`, or `--profile repo`). Only signed catalog tests may use `benchy/` and `pts/`. | A test you keep on your own server uses `private/<name>`. A test for the catalog is validated with `--profile catalog` and handed to the maintainer. |
