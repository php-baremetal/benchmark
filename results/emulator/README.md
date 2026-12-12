# Emulator runs: not results

These runs come from an **emulator**, not from a board. They prove that the whole suite runs on the platform,
from `BENCH-BEGIN` to `BENCH-END`, and that every line parses. **Their times are not php-baremetal's
performance.** Do not quote them, compare them with a board, or put them in a table next to a board.

| Run | Emulator | Firmware |
| --- | --- | --- |
| `sim-esp32s3-quad` | php-baremetal simulator (Velxio, QEMU ESP32-S3, quad PSRAM, 8 MB) | esp32 SDK 2.0.0, PHP 8.5.13 (call VM), ext-events 1.2.1, ext-gpio 1.2.0, ext-sys 1.1.1, event-driven runtime; suite 1.0.0 in `quick` mode, bundled into one file |
| `sim-esp32s3-quad-opcache` | the same | the same, plus `php-baremetal/php-opcache` 1.0.1 with `opcache-memory: 1024` (the `opcache` variant) |

## Why the times mean nothing

- **QEMU translates the Xtensa code and does not model time.** The guest clock follows the host, so a guest
  instruction costs whatever the host's translated code costs plus the emulator's overhead. That cost is
  several times a real chip's, and it varies with the host's load. An integer add takes about 0.7 µs here,
  which would be 160 cycles of a 240 MHz S3: implausible on the chip.
- **There is no cache and no PSRAM bus.** A scan of 1 MB can come out *faster* than the scan that fits in the
  cache, which is impossible on hardware. The memory-clock question cannot be answered here.
- **GPIO is a callback into the simulator**, about 150 µs per write, not a register write.
- **Timer latency and GC pauses** include the emulator's own scheduling (the host runs QEMU, the
  simulator's backend and a browser).
- So the OPcache run's speed figures say nothing about what OPcache gains. That needs a board.

## What they do show

These do not depend on timing:

- **Events are dropped under overload and a program can tell.** With 64 small slots, the firmware printed
  one `E_WARNING` per event class on its first drop (`events: dropped a Bench\Events\Flood event (no free
  small slot); …`). `Events::stats()` counted every drop: 319 dropped out of about 500 without coalescing,
  and **0 dropped** with coalescing (about 440 coalesced). The small pool peaked at 64 of 64.
- **The GC threshold is 4 001 roots**, read from the firmware (`gc_status()`), not PHP's 10 001. At 1 and
  2 MB of live data the buffer stops at the threshold. The pause grows with the live data, as expected:
  about 4, 8, 15 and 21–28 ms of emulated time for 0.25, 0.5, 1 and 2 MB. One adaptive raise (+10 000 roots)
  changes it little, because the roots already reach the whole structure.
- **Memory footprint**: what the engine and the firmware take, what compiled code keeps (a 172-line script
  keeps 26 KB, with a 77 KB peak while compiling), and how many rows of a 5-field record fit (357 bytes
  each). These are byte counts, which the emulator does not change. They do depend on the board's PSRAM
  and on `memory_limit` (5 MB here).
- **What OPcache costs and saves in memory**:
  - `memory_limit` drops from 5 MB to 4 MB (the cache comes out of it), so 2 MB of live data no longer fits
    with the GC group's margin, and 18 % fewer rows fit;
  - the request heap at the start of the script drops from 618 KB to 385 KB, because the compiled suite
    lives in the cache instead;
  - code compiled with `eval()` is not cached, and keeps a little more (31 KB against 26 KB for the large
    script).
- **The OPcache optimizer had to be kept from removing benchmarks.** In a first version of the suite, the
  `opcache` run showed 0 ns for `cpu.int_add` and `cpu.float_mul`: the optimizer had emptied those loops,
  whose results nobody read. The suite now keeps and returns every result
  ([methodology](../../docs/methodology.md#per-operation-costs-cpu-gpio-ram-scans-handler)). These runs are
  from the fixed suite.

## What is missing

The simulator builds only packages from the php-baremetal registry, so the suite's C extension
(`bench-native` and `esp32-bench-hal`) is not in the firmware. Because of that, `gpio.c_write` and
`ram.c_*` are skipped, and the platform layer's facts (`platform`, PSRAM mode and clock, optimisation) are
absent. `env.vm_kind` and `env.opcache` come from PHP itself and are present. The suite was bundled into one
`index.php` (fixtures inlined) because the simulator takes one source tree. `gpio_pin` was set to 2.

## Reproducing

The simulator is the php-baremetal fork of Velxio. The runs pasted the bundled suite into the
`button-events` example, with this composer `require`: conductor ^1.1, ext-events 1.2.1, ext-gpio 1.2.0,
ext-sys 1.1.1, and also php-opcache 1.0.1 for the second run. They then pressed Run and saved the serial
console up to `BENCH-END`.
`tools/report.php --json-dir=results/emulator/runs --out=results/emulator/report.md results/emulator/raw/*.log`
regenerates the JSON and the report.
