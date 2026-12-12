# The benchmarks

Every group of the suite: the question it answers, what it runs, and the lines it prints. Each `BENCH` line is
one JSON object with an `id` and a `unit`. The fields below are the ones the report uses; the JSON keeps all of
them. [Methodology](methodology.md) explains how the times and statistics are taken.

## env

Who is being measured. It runs first.

`BENCH {"id":"env", ...}`: `php`, `int_size`, `memory_limit`, `extensions`; from ext-sys `chip`, `cpu_mhz`,
`sdk_os`, `xram_size`, `internal_heap_size`; from the platform layer `platform`, `default_gpio` and the
build's facts: `os`, `os_version`, `cpu_mhz_config`, `xram_type`, `xram_mode`, `xram_mhz`, `flash_mode`,
`flash_freq`, `optimization`, cache sizes, `tick_hz`, `php_core` and any platform-specific ones (the
[platform pages](platforms.md) list them); `board_led` when the board names one; and `resolution_ns`,
`read_ns` of the clock. A fact the platform does not have is absent.

## memory

How much RAM the engine takes before your code runs, what code costs, and how much data fits.

| id | What | Main fields |
| --- | --- | --- |
| `memory.footprint` | Read before anything else is allocated | `xram_used`, `xram_free`, `xram_largest_free`, `internal_free`, `zend_usage`, `zend_reserved` |
| `memory.compile_small` / `_medium` / `_large` | Compiling the fixtures (20 / 74 / 172 lines) | `kept` (bytes that stay), `peak` (transient), `compile_us` |
| `memory.working_set` | Records of 5 fields (`id`, `ts`, `sensor`, `value`, `tags`) | `bytes_per_row`, `rows_that_fit`, `target_bytes` and `build_ms` / `scan_ms` for 5 000 rows when they fit |

## cpu

What one PHP operation costs, in ns, with the loop subtracted. The cases are int add, float multiply, string
append, array append and read, hash write and read (string keys), user function, method, static method and
closure calls, an internal function call (`strlen`), property write, `new` of a small object, `sprintf`,
`json_encode` of a 4-key array, and `preg_match` of a small pattern. Also `cpu.loop_iteration`, the empty
loop itself.

Use these to see where a listener's time goes. They are not a ranking of PHP against other languages.

## gpio

How fast a PHP loop can drive a pin, against the same loop in C.

| id | What | Main fields |
| --- | --- | --- |
| `gpio.php_write` | `gpio_write($pin, 1); gpio_write($pin, 0);` in a PHP loop | `median` ns per write, `toggle_khz` |
| `gpio.c_write` | `gpio_set_level()` in a C loop, called once from PHP | `median` ns per write, `toggle_khz`, `php_over_c` |

The toggle frequency is 1 / (2 × time per write), because a period takes two writes. The pin (`gpio_pin` in `config.php`, GPIO 2 by default) is driven as fast as it
goes, so connect nothing to it but a probe.

A loop is the wrong tool to *make* a signal, because its timing moves with everything else the chip does. Use
LEDC, RMT or a C extension for that. The figure measures the cost of one PHP call into the hardware.

## ram

How fast the memory is, and how much of that shows through PHP. "External" is the RAM PHP's heap lives in:
PSRAM on ESP32, SDRAM on STM32.

| id | What |
| --- | --- |
| `ram.c_internal_8k`, `ram.c_internal_64k` | C memset / 32-bit read loop / memcpy on internal RAM, MB/s (10⁶ bytes/s) |
| `ram.c_external_8k` | the same on 8 KB of external RAM, which stays in the data cache |
| `ram.c_external_1024k` | the same on 1 MB of external RAM, which no cache holds: the bus itself |
| `ram.php_scan_cached` | a PHP `foreach` sum over 512 ints (8 KB of zvals), ns per element |
| `ram.php_scan_external` | the same over 65 536 ints (1 MB); `slowdown` = this / the cached one |
| `ram.php_string_256k` | `str_repeat()` and `strrev()` of 256 KB, MB/s |

Run this group under the memory-clock variants of the platform ([esp32](platforms/esp32.md#variants)). C
figures that move with the memory clock show the hardware. PHP figures that move with it show how much of a
program's time waits on memory.

## handler

The body of a realistic listener, timed in a plain loop outside the reactor: unpack 12 raw IMU bytes, scale
six axes, compute the tilt, keep a ring of 64 samples and, every tenth sample, summarise them as JSON. This
is what one event of the IMU examples costs.

`handler.imu_sample`: µs per call (median, p99, max). It moves with the interpreter, the allocator and the
PSRAM at once, so compare it across configurations.

## gc

The worst pause the cycle collector causes, for 0.25 to 8 MB of live data (`gc_live_mb`). Sizes that do not
fit in `memory_limit` with a 30 % margin are skipped.

| id | What | Main fields |
| --- | --- | --- |
| `gc.empty_pass` | `gc_collect_cycles()` with nothing to collect: the reactor's periodic call on an idle program | µs, median and max; `threshold`, the automatic threshold the firmware has |
| `gc.pause_<size>mb` | one full pass with the buffer at the automatic threshold (4 001 roots on php-baremetal), all inside a connected graph of that size: the longest pass of a normal program | µs, median and max; `live_bytes`, `nodes`, `roots`, `threshold` |
| (same line) | the same with the threshold raised once (+10 000 roots), as PHP does when passes free little | `raised`: µs, median and max, `roots` |
| (same line) | automatic collection during ordinary code | `auto_worst_us` (three slowest iterations), `auto_runs`, `auto_collected`, `auto_collector_s`, `auto_threshold` |

How to read it: the worst pause at a given amount of live data is the `max` of `gc.pause_<size>mb`, or of its
`raised` part for a program whose passes free little. A tree with fewer nodes than the roots asked for gets
one root per node, so `roots` can be lower than the threshold on small sizes. A pause
can be that long only when that much data is reachable from the roots. A program whose large data is plain
arrays of scalars (no objects pointing to each other) gives the collector much less to walk.

## events

The event-driven runtime under load. It runs after the top-level script has returned. The four phases are in
[Methodology](methodology.md#event-driven-runtime).

| id | What | Main fields |
| --- | --- | --- |
| `events.latency_idle` | a 20 Hz timer alone | latency median / p99 / max (µs), `period_error_us`, `counters` |
| `events.latency_gc` | the same timer while garbage is made next to `event_live_mb` MB of live data | the same, plus `gc_runs`, `gc_collector_s`, `churn_worst_us`, `live_mb`, `http_requests` |
| `events.throughput` | a 0.1 ms timer that never coalesces, empty listener | `delivered_per_s`, `counters` (delivered, dropped) |
| `events.drops` | a 5 ms timer with a 20 ms listener, without and with coalescing | `no_coalesce` and `coalesce` counters, `pools` |
| `events.stats` | `Events::stats()` at the end | every pool and class counter |

Expected behaviour, checked by the report:

- **Without coalescing**, the 64 small slots fill and stay full. Further ticks are **dropped and counted**
  (`no_coalesce.dropped`), and the firmware prints one warning for the class:
  `events: dropped a Bench\Events\Slow event (no free small slot); further drops of Bench\Events\Slow are counted in Events::stats()`.
  The report lists every such warning it finds in the log.
- **With coalescing**, nothing is dropped. A tick that arrives while one of its class waits is merged into it
  (`coalesce.coalesced`), and the listener can read how many periods went by in `$e->ticks`.

## http (optional)

`tools/http-latency.php` prints `BENCH {"id":"http.<phase>", ...}` lines: the round trip of `GET /ping` from
the computer, in ms, per phase (median, p90, p99, max). Append its output to the board's log before running
the report.
