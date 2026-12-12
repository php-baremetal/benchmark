# Methodology

How every number of the suite is taken, and why that way. If a result looks wrong, this page is where to look
first; if you change a benchmark, keep this page true.

## Principles

1. **One firmware, measured from the inside.** The suite is an ordinary php-baremetal project built by phpbm
   with the released SDK. It measures itself with the clocks and counters a user program has (`hrtime()`,
   `memory_get_usage()`, `gc_status()`, `Events::stats()`), plus a small C extension where only C can give the
   reference (`packages/bench-native`, over a per-platform layer). Nothing is patched in the SDK or the engine.
2. **The firmware describes itself.** The `env` line is read from the running chip and from the sdkconfig the
   firmware was built with (`bench_native_info()`): chip, CPU clock, PSRAM mode and clock, flash mode and clock,
   compiler optimisation, cache sizes, the core the PHP task runs on, the clock resolution. The label in
   `config.php` is only a name; a result is attributed to what `env` says.
3. **Report what was measured, never an estimate.** Percentiles are nearest-rank, so every value in a result is
   one that was observed. Benchmarks that cannot run (no memory, no extension) print a `skipped` line with the
   reason instead of a number.
4. **Medians for costs, tails for pauses.** A per-operation cost is a median over repetitions. A pause or a
   latency is reported with its p99 and its maximum, because the question there is the worst case.
5. **Every run is reproducible.** The project pins phpbm's SDK (`phpbm.lock`), the packages (`composer.lock`)
   and the PHP version (`config.platform.php`). A result names the suite version (`BENCH-BEGIN`).

## The clock

`Bench\now()` is `hrtime(true)`: the monotonic clock, in nanoseconds. On the ESP32 builds PHP integers are
32-bit, so `hrtime(true)` returns a float; a double holds nanoseconds exactly for about 104 days of uptime,
far beyond a run. ext-events stamps `$event->time` on the same base, which is what makes "listener start minus
`$e->time`" a valid latency.

The `env` line reports the clock's **resolution** (the smallest step it shows, measured by spinning until it
changes, 200 times) and the **cost of reading it** (20 000 reads). No measurement in the suite is shorter than
a few hundred times the resolution: short operations are timed in loops (below), long pauses directly.

The C extension times with `esp_timer_get_time()` (1 µs resolution); its loops run for milliseconds, so the
quantisation stays under 0.1 %.

## Per-operation costs (cpu, gpio, ram scans, handler)

```
t(body)  = time of a loop of n iterations doing the operation once per iteration
t(empty) = time of the same loop with an empty body
cost     = (t(body) - median t(empty)) / n
```

- `n` is 20 000 (`full`) or 2 000 (`quick`) for the interpreter cases; 50 000 writes for GPIO.
- Each case runs `reps + 1` times (15 + 1 in `full`); the first run is a warm-up and is discarded. It fills
  the instruction cache and the opcodes' runtime cache slots (the first call of a function resolves it, later
  calls do not).
- The empty loop is timed the same way and its **median** is subtracted, so the figure is the operation, not
  `for` and `$i++`. The empty loop on its own is reported too (`cpu.loop_iteration`).
- **Nothing for an optimizer to remove.** The default firmware has no OPcache, but the `opcache` variant runs
  the suite's code through OPcache's optimizer, which removes work whose result nobody uses and computes
  calls on constants at compile time. A first version of the suite lost cases that way. A loop of
  `$x = $i + 3` whose `$x` was never read became an empty loop, and `strlen('abcdef')` became a constant,
  so under OPcache `int_add` and `float_mul` measured 0 ns. Every case now keeps its result and returns it,
  and takes its operands from variables. This was checked on the optimized opcodes
  (`opcache.opt_debug_level=0x20000`): the operation is still in every loop. The work is the same with and
  without OPcache, and `env.opcache` says which a run had.
- The result is the median of the `reps` values; min, p90, p99, max, mean and standard deviation are kept in
  the JSON.

## Memory

- **Footprint** is read first, before the other groups allocate: `memory_get_usage()` (the script's request
  heap), `memory_get_usage(true)` (Zend MM chunks taken from the pool), and from ext-sys the PSRAM size, free
  and largest free block, and the internal RAM free. `xram_used` = size − free: the engine's persistent tables,
  the Zend MM pool that backs `memory_limit`, the event slots and the firmware's own PSRAM. phpbm also prints
  its own line at boot (`phpbm: PSRAM free after start …`), which the report keeps.
- **Compile cost**: each fixture (`fixtures/small.php`, `medium.php`, `large.php`, 20/74/172 lines) is compiled
  5 times through `eval()`, in a fresh namespace each time, after `gc_collect_cycles()` and
  `memory_reset_peak_usage()`. `kept` is the growth of `memory_get_usage()` (the op_arrays, literals and
  classes that stay), `peak` the growth of the peak (the compiler's AST and buffers, freed afterwards), and the
  time is around the `eval()`. `eval()` runs the same compiler as `include`.
- **Working set**: 1 000 rows of a 5-field record are built to measure bytes per row; then, if 5 000 rows fit
  in 90 % of the memory left, 5 000 are built and scanned and timed. The number of rows that would fit is
  reported either way.

## Garbage collector

PHP's cycle collector does not scan the heap. It keeps a buffer of *possible roots* (values whose refcount
went down without reaching zero) and, when the buffer reaches its threshold, walks the
objects reachable from them. The cost of a pass is the size of the graph those roots reach, not the size of
the heap. The worst case is a full buffer of roots inside one large connected structure, because then the
collector walks all of it.

The threshold is 4 001 roots at start on php-baremetal: both SDKs patch PHP's 10 001 down
(`zend-small-startup-buffers`), to start with a 16 KB root buffer instead of 64 KB. PHP raises it by 10 000
when a pass frees fewer than 100 values and lowers it again when passes free more. The suite does not assume
any of this: it reads the threshold with `gc_status()` and reports it. The `gc` group builds:

- a tree of objects of the requested size (0.25 to 8 MB), where every node points back to its parent, so the
  whole tree is one strongly connected graph;
- as many possible roots as the threshold minus one, spread over the tree (`$tmp = $node; unset($tmp);`),
  with automatic collection off (`gc_disable()`) while they are added. That is the fullest the buffer gets
  in a normal program, since the collector runs by itself at the threshold;
- one `gc_collect_cycles()` timed with `hrtime()`, 7 times. That is the call the event-driven reactor makes
  every 256 events;
- the same again with 10 000 roots more, the buffer after one adaptive raise (`raised`).

Then, with automatic collection on, a loop that makes one garbage cycle and touches one live node per
iteration runs 40 000 times, each iteration timed. The three slowest iterations are reported: they are the
ones the automatic collector ran in. PHP raises the automatic threshold when a run frees little, so the
threshold before and after is reported too.

The empty pass (nothing to collect) is measured separately: it is what the reactor's periodic call costs an
idle program.

## Event-driven runtime

The `events` group runs after the top-level script has returned, inside the reactor, in four phases of
`event_phase_s` seconds (20 in `full`). Each phase uses its own event classes, so the counters of
`Events::stats()` are per phase. A phase ends when one of its own listeners sees that its time is up: a phase
timer would need an event slot, and in the overload phases every slot is taken.

| Phase | Load | Measured |
| --- | --- | --- |
| `latency_idle` | a 20 Hz timer (`coalesce: false`) | per tick: latency = listener start − `$e->time`; period error = time since the previous listener start − 50 ms |
| `latency_gc` | the same timer, plus a 2 ms timer whose listener makes 100 garbage cycles and touches 100 nodes of `event_live_mb` MB of live data | the same, plus GC runs and collector time in the phase, and the slowest churn listener (where the automatic GC ran) |
| `throughput` | a 0.1 ms timer (`coalesce: false`), empty listener | events delivered per second; delivered, dropped |
| `drops` | a 5 ms timer whose listener busy-waits 20 ms; first half without coalescing, second half with | delivered, dropped, coalesced per class; peak use of the small slot pool; the warning line the firmware prints at the first drop of each class |

The latency includes the time the event waited in the queue behind other listeners and behind the reactor's
own GC. That is the quantity a user feels. It does not include the timer's own jitter in raising the event:
that is in the period error.

**HTTP (optional).** With ext-wifi and ext-web in the project and an SSID in `config.php`, the board also
answers `GET /ping` with the current phase, and `tools/http-latency.php` measures the round trip from a
computer, one request at a time, grouped by phase. The Wi-Fi part of the round trip is the same in every
phase, so compare phases with each other.

## What the suite does not control

- **Other tasks and interrupts** are not disabled: the numbers include what ESP-IDF does in the background, as a
  real program would. Wi-Fi is off unless the HTTP phase is enabled; then the results of every phase include
  the Wi-Fi stack's load, and they are not comparable with runs without it.
- **Temperature.** It changes the timing margins of fast PSRAM. Octal PSRAM at 120 MHz on the ESP32-S3 is
  experimental in ESP-IDF for that reason (see [esp32](platforms/esp32.md)).
- **Flash speed.** Code runs from flash through the instruction cache. Variants that change the flash clock
  change code-fetch speed too.
- **Run-to-run variation.** Run each configuration at least twice (two resets). If medians differ by more than
  3 %, find out why before publishing.

## Rules for publishing results

- Publish the raw log and the JSON together with the table: the table is a view, the log is the evidence.
- Name the exact board or module (for example "ESP32-S3-DevKitC-1 N16R8"), the power supply (USB port or
  supply), and whether anything was connected to the pins.
- Never compare a `quick` run with a `full` one, a simulator run with hardware, or runs of different suite
  versions without saying so.
- Results from the simulator (QEMU) check that the suite works. They are not benchmarks: QEMU does not model
  timing.
