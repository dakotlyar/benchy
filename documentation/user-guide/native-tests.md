# The native tests: what is in the catalog

Benchy's own engine runs a set of tests that it gets from a signed catalog, and this page lists every one of them. It is for anyone who wants to know what Benchy can measure before they pick something to run: what each test is for, which systems it runs on, about how long it takes, what it needs from the computer, and which catalog it comes in. You do not need to read it from top to bottom. Find the test you are curious about in the table, then read the short section below the table about the things a few of them need first.

The list covers 62 tests in three catalogs, named here by their release numbers (the number is explained in [The signed test catalog](../admin-guide/catalog.md#what-is-in-the-catalog)): 52 in Free 1-10, 9 in Non-free 1-8 and 2 in Games 1-2. Xonotic is in both Free and Games, so the three counts add up to 63. Free 1-10 and Non-free 1-8 are the catalogs that the next Benchy release is made with, and they are not signed or published yet. Until your server has imported them it holds the older catalogs, which have fewer tests, and the **Tests** page on your server is the list of what it offers today. Seven tests are new in Free 1-10 (llama.cpp, vkpeak, ONNX Runtime, OpenVINO, HPCG, QuantLib and LAMMPS) and two are new in Non-free 1-8 (the two Unigine Valley tests). For Games 1-2 the table shows the versions it holds today.

The tests here are the ones the native engine runs. The older PHP engine has hundreds of tests of its own, and they are not listed. See [Finding and running tests](finding-and-running-tests.md) for those, and [The PHP engine is hidden for new work](../admin-guide/php-engine.md) for why they are out of the way.

## How to read the table

The tables are grouped by what the test measures: CPU, Memory, Storage, Graphics, Network, Whole system and Applications. These are the same groups the **Tests** page on the server and the **Run tests** page in the desktop client use.

| Column | What it tells you |
|---|---|
| Test | The name you see in Benchy, then the test's id, which is how the server and the engine write it, and its newest version. A catalog can also hold older versions of a test, so that a schedule can stay on the one it started with. |
| What it measures | The first sentence of the test's own description. Open the test on the server's **Tests** page for the rest and for its options. |
| Platforms | Where the test runs. A test that lists only Windows is not offered to a Linux machine, and the other way round. |
| About how long | A rough time for the trials, on an ordinary desktop, with the same grouping the **Tests** page uses: short is up to 5 minutes, medium up to 20, long more than that. The first run takes longer, because it downloads the test and, for most Linux tests, builds it. |
| License | The license of the program being measured, as the test declares it. "Vendor's license" means a commercial or restricted license that comes with the product; the test never accepts one for you except where the next column says so. |
| Catalog | **Free** holds tests anyone may run. **Non-free** holds tests for products that come with license terms of their own. **Games** holds retail games. Your server administrator decides which catalogs your account can see; see [Who gets which catalog](../admin-guide/catalog.md#who-gets-which-catalog). |
| It needs | What has to be true of the computer or of you before the test will run. The next section explains the phrases. |

## What a few of the tests need first

**Build tools (Linux).** Most Linux tests download the program's source and compile it, so the machine needs a compiler and `make`. On Debian and Ubuntu the package is `build-essential`, on Arch `base-devel`, on Fedora `make gcc`. Some tests want a little more (`cmake`, `nasm`, `perl` and so on). You do not have to guess: if something is missing, the test does not start, it is marked skipped, and the message names exactly what to install. For example, on a machine without a compiler:

    benchy/c-ray@1.0.2 needs the command make (Install the package build-essential with your package manager); the command gcc (Install the package build-essential with your package manager)

Windows tests ship the program ready built, so none of this applies there. A test whose "It needs" cell says "(Linux)" only needs the tools on a Linux machine.

**A real graphics card and a desktop session.** The graphics tests draw on the screen. They need a physical graphics card with a working driver, not a virtual machine's software renderer, and somebody signed in at the desktop. vkpeak talks to the card through Vulkan and refuses a software renderer. Leave the computer alone while they run.

**A large download.** Where the table says "large download", the first run fetches half a gigabyte or more: Cinebench is about 2.7 GB, Blender about 940 MB, the video encoders about 680 MB each (the same test clip), llama.cpp about 700 MB. Benchy checks every file against a fixed size and checksum. On a work PC the sites the files come from may be blocked; see [When something goes wrong](troubleshooting.md).

**An administrator.** Novabench, PassMark and the Unigine tests on Windows install for all users of the computer, and Windows asks for administrator approval once. PassMark also runs its trials as administrator. The desktop client asks you before it does either, and on a computer that takes work from a server, someone at the computer has to accept each of these tests once; [Running a test that needs administrator rights](finding-and-running-tests.md#running-a-test-that-needs-administrator-rights) and [Scheduled tests that need administrator rights](pair-this-machine.md#scheduled-tests-that-need-administrator-rights) explain how. On the server, only an account administrator can put one of these tests on a schedule or in a benchmark.

**A license or a product of your own.** Benchy does not supply or activate licenses, and it does not install your own software for you:

- Novabench and PassMark need a license that you hold, and you activate it yourself. Novabench's command line needs a Team or Validate license.
- The Office benchmark needs Microsoft 365 or Office and Edge already installed, and a desktop nobody touches while it runs.
- Cyberpunk 2077 is a retail game you must own through Steam. Benchy runs the game's own benchmark scene and does not ship any game files.
- Cinebench's license terms are accepted for you by a flag, so use it only on computers where that is acceptable.
- The Unigine Heaven and Valley licenses allow educational and evaluation use only.

**One program from the system.** `sysbench-cpu` uses the `sysbench` package the machine already has and only accepts version 1.0.20. Xonotic records its frames with MangoHud, so it needs the `mangohud` package. The Linux Valley test needs `glxinfo`, which is in the `mesa-utils` package on Debian, Ubuntu and Arch (`glx-utils` on Fedora).

## The tests

<!-- BEGIN generated test list (documentation/tools/make-native-test-list.py) -->

### CPU

| Test | What it measures | Platforms | About how long | License | Catalog | It needs |
|---|---|---|---|---|---|---|
| **7-Zip Compression**<br>`benchy/compress-7zip` 1.1.0 | 7-Zip's built-in benchmark: LZMA compression and decompression speed in MIPS, over all threads | Linux, Windows | 4 min (short) | LGPL-2.1-or-later (unRAR restriction) | Free | nothing special |
| **Aircrack-ng**<br>`benchy/aircrack-ng` 1.0.0 | WPA/WPA2 passphrase cracking speed of Aircrack-ng 1.7 in its own speed test (-S, 30 seconds, every CPU thread), in thousands of passphrases per second | Linux | 2 min (short) | GPL-2.0-or-later | Free | build tools |
| **ASTC Texture Compression**<br>`benchy/astcenc` 1.0.0 | Texture compression speed of Arm's astcenc 5.7.1 (ASTC 8x6 blocks) on a 24-megapixel photograph, on every CPU thread | Linux, Windows | 1 min (short) | Apache-2.0 | Free | nothing special |
| **AV1 Video Encoding (libaom)**<br>`benchy/aom-av1` 1.0.0 | Frames per second aomenc 3.13.1 (the AV1 reference encoder) encodes the first 120 frames of the Bosphorus 1080p clip at speed 6, constant quality, on every CPU thread | Linux | 6 min (medium) | BSD-2-Clause | Free | build tools; large download (about 680 MB) |
| **Blender**<br>`benchy/blender` 1.1.0 | Render time of one frame of a Blender Cycles benchmark scene with Blender 5.0.0, on the CPU only (Blender's own render time, not counting saving) | Linux, Windows | 38 min (long) | GPL-3.0-or-later | Free | large download (about 940 MB) |
| **C-Ray**<br>`benchy/c-ray` 1.0.2 | A multi-threaded raytracer that stresses floating-point CPU performance | Linux | 6 min (medium) | GPL-3.0-or-later | Free | build tools |
| **ClickHouse**<br>`benchy/clickhouse` 1.0.0 | Seconds ClickHouse 26.8.66.20 takes for twelve analytic queries (counts, distinct counts, group-bys, string matching and sorts), each run twice and added up | Linux | 3 min (short) | Apache-2.0 | Free | nothing special |
| **Cpuminer-Opt**<br>`benchy/cpuminer-opt` 1.1.0 | Hash rate of cpuminer-opt 24.3, a CPU cryptocurrency miner with optimized algorithms, in its own benchmark mode (30 seconds, every CPU thread) for the chosen algorithm | Linux, Windows | 3 min (short) | GPL-2.0-or-later | Free | build tools (Linux) |
| **DaCapo Java Benchmarks**<br>`benchy/dacapobench` 1.0.0 | Mean time of one run of a DaCapo 9.12 (Bach) Java benchmark (Sunflow ray tracer, H2 database, PMD, Xalan or Jython), over the last 5 of 9 runs in one JVM (after the JIT has settled) | Linux, Windows | 2 min (short) | Apache-2.0 | Free | nothing special |
| **dav1d AV1 Decoding**<br>`benchy/dav1d` 1.0.0 | Frames per second decoding an AV1 video (1080p or 4K nature footage) with dav1d 1.4.2 on every CPU thread, film grain off, frames discarded | Linux, Windows | 3 min (short) | BSD-2-Clause | Free | build tools (Linux); large download (about 620 MB) |
| **DuckDB**<br>`benchy/duckdb` 1.0.0 | Seconds DuckDB 2.0.1 takes for eight analytic queries (aggregates, joins, a window function, string matching and sorts) over a data set that the test generates itself | Linux | 3 min (short) | MIT | Free | nothing special |
| **Embree Path Tracing**<br>`benchy/embree` 1.0.0 | Frames per second and millions of rays per second rendering a fixed scene with Intel Embree 4.5.0's path tracer on every CPU thread, in its plain C++ or its ISPC form | Linux, Windows | 3 min (short) | Apache-2.0 | Free | nothing special |
| **FLAC Audio Encoding**<br>`benchy/encode-flac` 1.0.0 | Time to encode a 229 MiB WAV recording of speech to FLAC at the best compression level (flac --best) with FLAC 1.5.0 on every CPU thread, 12 times over for a steady figure | Linux, Windows | 2 min (short) | BSD-3-Clause AND GPL-2.0-or-later | Free | build tools (Linux) |
| **John The Ripper**<br>`benchy/john-the-ripper` 1.0.1 | John the Ripper (jumbo, build 2025-05-24) in its own benchmark mode (--test=30) for the chosen hash format, using every CPU thread | Linux | 5 min (short) | GPL-2.0-or-later | Free | build tools |
| **Kvazaar HEVC Encoding**<br>`benchy/kvazaar` 1.0.0 | Frames per second encoding the Bosphorus 1080p clip (600 frames, 8-bit 4:2:0) to HEVC/H.265 with Kvazaar 2.2.0 on every CPU thread, at the chosen preset | Linux, Windows | 4 min (short) | BSD-3-Clause | Free | build tools (Linux); large download (about 680 MB) |
| **LAMMPS**<br>`benchy/lammps` 1.0.0 | How many million atom-steps per second LAMMPS (the 30 September 2026 stable release, update 2) computes on one of its own benchmark inputs | Linux | 9 min (medium) | GPL-2.0-only | Free | build tools |
| **llama.cpp**<br>`benchy/llama-cpp` 1.0.0 | Tokens per second llama.cpp b13335 reaches on the CPU with a small language model, Qwen2.5 0.5B Instruct (8-bit GGUF, 676 MB download) | Linux, Windows | 2 min (short) | MIT | Free | large download (about 700 MB) |
| **LZ4 Compression**<br>`benchy/compress-lz4` 1.1.0 | Compression and decompression speed of LZ4 1.10.0 on the Silesia corpus (silesia.tar, 212 MB), at the chosen compression level | Linux, Windows | 3 min (short) | BSD-2-Clause AND GPL-2.0-or-later | Free | build tools (Linux) |
| **lzbench**<br>`benchy/lzbench` 1.1.0 | lzbench 2.0.1, an in-memory benchmark of compressors, on a Linux 6.14 kernel source tarball (about 1.5 GB), for the chosen compressor and level | Linux, Windows | 3 min (short) | GPL-2.0-only | Free | build tools (Linux) |
| **Maxon Cinebench 2026**<br>`benchy/cinebench` 1.0.1 | CPU rendering score from Maxon Cinebench 2026, multi-core (all threads) or single-core | Windows | 53 min (long) | Vendor's license | Non-free | large download (about 2.7 GB); accepts Maxon's license terms for you |
| **ONNX Runtime**<br>`benchy/onnx` 1.0.0 | How many image classifications per second ONNX Runtime 1.32.0 runs on the CPU, and the mean time one takes, for a model from the ONNX Model Zoo: MobileNetV2 or ResNet-50 v1 | Linux | 3 min (short) | MIT | Free | build tools |
| **Open Image Denoise**<br>`benchy/oidn` 1.0.0 | Milliseconds per image denoising a fixed path-traced picture with Intel Open Image Denoise 2.5.1 on every CPU thread | Linux, Windows | 2 min (short) | Apache-2.0 | Free | nothing special |
| **OpenSSL**<br>`benchy/openssl` 1.0.1 | OpenSSL 3.6.0's own `openssl speed` on every CPU thread, 30 seconds per measurement, for the chosen algorithm | Linux | 19 min (medium) | Apache-2.0 | Free | build tools |
| **OpenVINO**<br>`benchy/openvino` 1.0.0 | How many image classifications per second OpenVINO 2026.5.1 runs on the CPU, and the mean time one takes, for a model from the ONNX Model Zoo: MobileNetV2 or ResNet-50 v1 | Linux | 4 min (short) | Apache-2.0 | Free | build tools |
| **Opus Audio Encoding**<br>`benchy/encode-opus` 1.0.0 | Seconds opusenc 0.2 (Opus 1.5.2) takes to encode 30 minutes of 48 kHz stereo music-like audio to Ogg Opus at 128 kbit/s and the highest complexity | Linux | 3 min (short) | BSD-3-Clause | Free | build tools |
| **OSPRay Studio Path Tracing**<br>`benchy/ospray-studio` 1.0.0 | Milliseconds per frame rendering a furnished-room scene with Intel OSPRay Studio 1.1.0's path tracer (one sample per pixel, then denoised) on every CPU thread | Linux, Windows | 4 min (short) | Apache-2.0 | Free | nothing special |
| **Parallel BZIP2 Compression**<br>`benchy/compress-pbzip2` 1.0.1 | Wall-clock time for pbzip2 1.1.13 to compress the FreeBSD 13.0 memstick image (1.09 GB) at level 5 using every CPU thread | Linux | 4 min (short) | bzip2-1.0.6 | Free | build tools; large download (about 1.1 GB) |
| **Primesieve**<br>`benchy/primesieve` 1.0.0 | Time to count every prime up to 1e12 (or 1e11) with primesieve 12.6, a cache-friendly segmented sieve of Eratosthenes, on every CPU thread | Linux, Windows | 6 min (medium) | BSD-2-Clause | Free | build tools (Linux) |
| **Python (pyperformance)**<br>`benchy/pyperformance` 1.0.0 | Geometric mean of the time of ten pyperformance 1.14.0 benchmarks, run one after another with a pinned CPython 3.12.16 | Linux | 6 min (medium) | MIT | Free | nothing special |
| **QuantLib**<br>`benchy/quantlib` 1.0.0 | Tasks per second QuantLib 1.44's own benchmark program (quantlib-benchmark) completes | Linux | 30 min (long) | BSD-3-Clause | Free | build tools |
| **Redis**<br>`benchy/redis` 1.0.1 | Requests per second that redis-benchmark gets from a local Redis 7.0.4 server (50 million requests, pipelined 1024 deep | Linux | 4 min (short) | BSD-3-Clause | Free | build tools |
| **Renaissance JVM Benchmarks**<br>`benchy/renaissance` 1.0.0 | Mean time of one iteration of a Renaissance 0.16.2 Java benchmark (Scala, actor, Spark or fork/join workloads), on a Temurin 21 Java runtime that the test downloads | Linux, Windows | 2 min (short) | MIT | Free | nothing special |
| **Stockfish**<br>`benchy/stockfish` 1.1.0 | Stockfish 17.1, the open-source chess engine, running its own speedtest on every CPU thread | Linux, Windows | 9 min (medium) | GPL-3.0-or-later | Free | build tools (Linux) |
| **SVT-AV1 Encoding**<br>`benchy/svt-av1` 1.0.0 | Frames per second encoding the Bosphorus 1080p clip (600 frames, 8-bit 4:2:0) to AV1 with SVT-AV1 3.0.0 on every CPU thread, at the chosen encoder preset | Linux, Windows | 4 min (short) | BSD-3-Clause-Clear | Free | build tools (Linux); large download (about 690 MB) |
| **Sysbench CPU**<br>`benchy/sysbench-cpu` 1.0.2 | Sysbench's CPU test: prime-number events per second across all threads for 90 seconds | Linux | 5 min (short) | GPL-2.0-or-later | Free | `sysbench` |
| **Timed Linux Kernel Compilation**<br>`benchy/build-linux-kernel` 1.0.0 | Seconds to compile the Linux 6.18.67 kernel (make on every CPU thread, in a fresh build directory), a CPU-bound compile workload | Linux | 4 min (short) | GPL-2.0-only | Free | build tools |
| **Timed LLVM Compilation**<br>`benchy/build-llvm` 1.0.0 | Seconds to compile part of LLVM 21.1.8 (make on every CPU thread, Release, x86 backend only, in a fresh build directory), a C++-heavy compile workload | Linux | 10 min (medium) | Apache-2.0 | Free | build tools |
| **Timed PHP Compilation**<br>`benchy/build-php` 1.0.1 | Seconds to compile PHP 8.4.9 (make -j on every CPU thread, after a normal configure), a CPU-bound compile workload | Linux | 15 min (medium) | PHP-3.01 | Free | build tools |
| **x265**<br>`benchy/x265` 1.0.1 | H.265 video encoding speed of x265 4.1 on the Bosphorus 1080p 120 fps clip (600 frames, 8-bit 4:2:0), default settings, every CPU thread | Linux | 5 min (short) | GPL-2.0-or-later | Free | build tools; large download (about 680 MB) |
| **Zstd Compression**<br>`benchy/compress-zstd` 1.1.0 | Compression and decompression speed of Zstandard 1.5.4 on the Silesia corpus (silesia.tar, 212 MB), at the chosen compression level, using every CPU thread | Linux, Windows | 5 min (medium) | BSD-3-Clause OR GPL-2.0-only | Free | build tools (Linux) |

### Memory

| Test | What it measures | Platforms | About how long | License | Catalog | It needs |
|---|---|---|---|---|---|---|
| **CacheBench**<br>`benchy/cachebench` 1.0.0 | Memory and cache bandwidth from LLCbench's CacheBench | Linux | 5 min (short) | GPL-3.0-or-later | Free | build tools |
| **HPCG**<br>`benchy/hpcg` 1.0.0 | The GFLOP/s rating of HPCG 3.1, the High Performance Conjugate Gradient benchmark, on one process with OpenMP threads on every CPU thread | Linux | 7 min (medium) | BSD-3-Clause | Free | build tools |
| **Intel Memory Latency Checker**<br>`benchy/intel-mlc` 1.0.1 | Idle memory latency and peak memory bandwidth (all reads, and 1:1 reads and writes) from Intel Memory Latency Checker | Windows | 2 min (short) | Vendor's license | Non-free | nothing special |
| **STREAM**<br>`benchy/stream` 1.0.2 | Sustained memory bandwidth: the four STREAM kernels (Copy, Scale, Add, Triad) on arrays much larger than the CPU caches | Linux | 2 min (short) | STREAM license | Free | build tools |

### Storage

| Test | What it measures | Platforms | About how long | License | Catalog | It needs |
|---|---|---|---|---|---|---|
| **DiskSpd Storage**<br>`benchy/diskspd` 1.0.0 | Throughput, I/O operations per second and average latency of the disk that holds the Benchy folder, from Microsoft's DiskSpd 2.3 with the operating system's cache switched off | Windows | 2 min (short) | Vendor's license | Non-free | nothing special |
| **fio Disk I/O**<br>`benchy/fio` 1.0.0 | Bandwidth and IOPS that fio 3.43 gets from the disk that holds the Benchy test folder | Linux | 5 min (short) | GPL-2.0-only | Free | build tools |
| **SQLite Disk**<br>`benchy/sqlite` 1.0.0 | How fast SQLite 3.55.0 commits to the disk | Linux, Windows | 2 min (short) | Public domain | Free | nothing special |

### Graphics

| Test | What it measures | Platforms | About how long | License | Catalog | It needs |
|---|---|---|---|---|---|---|
| **Cyberpunk 2077**<br>`benchy/cyberpunk-2077` 1.0.1 | The game's built-in benchmark scene under Steam (Proton on Linux), at a fixed resolution and quality preset, with upscaling, frame generation and V-Sync off | Linux | 13 min (medium) | Retail (you own the game) | Games | Steam; the game, which you own; a real graphics card and a desktop session |
| **Unigine Heaven 4.0**<br>`benchy/unigine-heaven` 1.1.0 | Average frames per second in the Unigine Heaven 4.0 benchmark scene (Basic Edition), a DirectX 11 / OpenGL graphics load | Windows | 15 min (medium) | Vendor's license (educational and evaluation use only) | Non-free | a real graphics card and a desktop session; administrator approval to install |
| **Unigine Valley 1.0**<br>`benchy/unigine-valley` 1.0.0 | Average frames per second in the Unigine Valley 1.0 benchmark scene (Basic Edition, one pass, DirectX 11, DirectX 9 or OpenGL 3) on Windows | Windows | 14 min (medium) | Vendor's license (educational and evaluation use only) | Non-free | a real graphics card and a desktop session; administrator approval to install |
| **Unigine Valley 1.0 (Linux)**<br>`benchy/unigine-valley-linux` 1.0.0 | Average frames per second in the Unigine Valley 1.0 benchmark scene (Basic Edition, one pass, OpenGL 3) on Linux | Linux | 13 min (medium) | Vendor's license (educational and evaluation use only) | Non-free | `glxinfo`; a real graphics card and a desktop session |
| **vkpeak Vulkan Compute**<br>`benchy/vkpeak` 1.0.0 | Peak Vulkan compute throughput of the first graphics card, from vkpeak 20260527: 32-bit float (scalar and vec4), 32-bit integer and device-to-device memory copy | Linux, Windows | 2 min (short) | MIT | Free | a real graphics card and a desktop session |
| **Xonotic**<br>`benchy/xonotic` 1.0.0 | Plays Xonotic 0.8.6's the-big-keybench demo in its timedemo mode (as fast as the machine can draw it) at a fixed resolution and effects quality, records every frame with MangoHud | Linux | 6 min (medium) | GPL-3.0-or-later | Free, Games | `mangohud`; a real graphics card and a desktop session; large download (about 1.2 GB) |

### Network

| Test | What it measures | Platforms | About how long | License | Catalog | It needs |
|---|---|---|---|---|---|---|
| **Apache HTTP Server**<br>`benchy/apache` 1.0.0 | Requests per second that wrk 4.2.0 gets from a local Apache httpd 2.4.72 (event MPM) server for 30 seconds | Linux | 7 min (medium) | Apache-2.0 | Free | build tools |
| **nginx**<br>`benchy/nginx` 1.0.0 | Requests per second that wrk 4.2.0 gets from a local nginx 1.30.9 server for 30 seconds: a 1 KiB static page over keep-alive connections, at the chosen number of parallel connections | Linux | 7 min (medium) | BSD-2-Clause | Free | build tools |

### Whole system

| Test | What it measures | Platforms | About how long | License | Catalog | It needs |
|---|---|---|---|---|---|---|
| **Novabench**<br>`benchy/novabench` 1.0.1 | Novabench 6 hardware benchmark: overall score, or the CPU, GPU, memory, storage or NPU score alone | Windows | 15 min (medium) | Vendor's license | Non-free | administrator approval to install; a license you hold yourself |
| **PassMark PerformanceTest**<br>`benchy/passmark` 1.2.0 | PassMark PerformanceTest, the whole suite (CPU, 2D graphics, 3D graphics, memory and disk) and the overall PassMark Rating | Windows | 40 min (long) | Vendor's license | Non-free | administrator approval to install; a license you hold yourself; runs as administrator |
| **Quiet window**<br>`benchy/quiet-window` 1.0.0 | Measures this PC while nothing else is running: how busy the processor is, how much memory is in use and how much the disk is written to over a few minutes of doing nothing | Windows | 11 min (medium) | GPL-3.0-or-later | Free | nothing special |
| **stress-ng**<br>`benchy/stress-ng` 1.0.0 | Operations per second of one stress-ng stressor (stress-ng 0.22.03) run on every CPU thread for a fixed 30 seconds | Linux | 5 min (short) | GPL-2.0-or-later | Free | build tools |

### Applications

| Test | What it measures | Platforms | About how long | License | Catalog | It needs |
|---|---|---|---|---|---|---|
| **GIMP Batch Image Processing**<br>`benchy/gimp` 1.0.0 | Seconds for GIMP 2.10.28 to run one Script-Fu batch operation (unsharp mask, resize, rotate or auto levels) over a folder of JPEG photos, with no window | Windows | 7 min (medium) | GPL-3.0-or-later | Free | nothing special |
| **MS Office + Edge Benchmark**<br>`benchy/ms-office-benchmark` 2.0.1 | Timed, scripted workloads in visible Microsoft Word, Excel, PowerPoint and Microsoft Edge windows, scored the PCMark 10 way (each task against a baseline time, harmonic means) | Windows | 28 min (long) | Vendor's license | Non-free | Microsoft 365 or Office and Edge, installed by you |
| **PhotoCraft Photo Editing**<br>`benchy/photocraft-bench` 2.0.0 | Nine typical photo-editing jobs on a large layered PSD in PhotoCraft 0.23.1, a free editor | Windows | 6 min (medium) | Apache-2.0 OR MIT | Free | a desktop session |

<!-- END generated test list -->

## When the next catalog comes out

This table is made from the tests' own description files by a small script, so that it can follow the catalog instead of being typed again by hand. It is [`documentation/tools/make-native-test-list.py`](../tools/make-native-test-list.py); the comment at the top of the script says how to run it. A new catalog means running it again against that catalog's tests and reading the numbers in the first paragraph of this page.
