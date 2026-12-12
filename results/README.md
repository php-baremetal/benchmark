# Results

| Path | What |
| --- | --- |
| `raw/<run>.log` | The board's console output, saved by `tools/capture.php`, up to `BENCH-END` (with the HTTP lines appended, if any). The evidence: always keep it. |
| `runs/<run>.json` | What `tools/report.php --json-dir` parsed out of one log: every BENCH line, the skipped benchmarks, the event-drop warnings, phpbm's start-up lines. |
| `report.md` | The runs side by side (`tools/report.php --out`). |
| `emulator/` | Runs on emulators (the php-baremetal simulator, QEMU). They check that the suite runs; their times are **not** results ([why](emulator/README.md)). |

Name runs after the board and the configuration, for example `devkitc-n16r8-o80`, `devkitc-n16r8-o40`,
`devkitc-n8r2-q80`, `p4-evb-h200`.

A published run includes, next to its log: the exact board or module, the power source, and anything
connected to the pins ([methodology](../docs/methodology.md#rules-for-publishing-results)).

## Runs

| Run | Board | Notes |
| --- | --- | --- |
| `esp32s3-supermini` | ESP32-S3 SuperMini (generic, 2 MB quad PSRAM at 80 MHz), USB power from the computer, nothing on the pins | SDK 2.0.0 defaults (`optimization: size`, no OPcache). Two passes ([why](../docs/running.md#boards-with-2-mb-of-external-ram-two-passes)), joined in one log; the second pass's `# dbg` lines are a memory trace added while finding the limits of the board. `memory_limit` is 768 KB: GC with 0.05 MB of live data only, no C memory bandwidth (no free block of 8 KB of PSRAM or 64 KB of internal RAM), no events GC phase comparable with larger boards (see below). |

| `esp32s3-n16r8` | ESP32-S3 dev board with an ESP32-S3R8 (8 MB embedded octal PSRAM, AP 3.3 V, at 80 MHz; 16 MB quad flash), USB power from the computer, nothing on the pins | SDK 2.0.0 defaults. One pass. `memory_limit` 5 MB: GC up to 1 MB of live data (2 MB does not fit with the suite's margins). In the events GC phase every collection was automatic (`own_collections: 0`). |

| `esp32s3-eth` | The same board as `esp32s3-n16r8`: a Waveshare ESP32-S3-ETH, with its W5500 Ethernet on a cable to the computer (DHCP from the computer's shared connection) | Board `waveshare-esp32-s3-eth` (`php-baremetal/boards-waveshare`), `network: on`, `php-baremetal/ext-web`; the computer ran `tools/http-latency.php` at 5 requests per second during the event phases, its lines appended to the log. The label in the log was changed from `esp32s3-n16r8` to `esp32s3-eth` after the run, to tell the two apart. |

| `esp32p4` | Waveshare ESP32-P4-ETH: ESP32-P4 rev v1.3 at 360 MHz, 32 MB hex PSRAM at 200 MHz, 32 MB flash; console on the CH343 USB-UART; USB power from the computer, nothing on the pins | Board `generic-esp32p4`, SDK 2.0.0 defaults, network off. One pass; `memory_limit` 29 MB, every GC size up to 8 MB. |
| `esp32p4-eth` | The same board, with its Ethernet (EMAC) on a cable to the computer | Board `waveshare-esp32-p4-eth`, `network: on`, `php-baremetal/ext-web`; `tools/http-latency.php` at 5 requests per second, its lines appended to the log. |

What the P4 answers:

- **GC pause, up to 8 MB**: one full pass with the buffer at the threshold (4 003 roots) takes 8 ms at 0.25 MB,
  44 ms at 1 MB, 71 ms at 2 MB, 151 ms at 4 MB and **307 ms at 8 MB**. With the threshold raised (14 003 roots)
  it is 326 ms at 8 MB. In the automatic loop with 2 MB live, the slowest iteration took 99 ms. The pause follows
  the size of the graph the roots reach, not the number of roots.
- **Against the S3**: the interpreter is 1.45× faster (360 MHz against 240), the GC 1.6× (44 against 69 ms at
  1 MB), the IMU listener 2.6× (69 against 177 µs). The P4 delivers all 10 000 events per second of the
  throughput timer, with nothing dropped, where the S3 drops some.
- **With the network** (`esp32p4-eth` against `esp32p4`): HTTP round trip 3.9 ms at rest, median 42 ms and
  maximum 177 ms with the GC running, 4.9 ms during the event flood **with no 503** (the S3 refused 100 out of
  124 there), up to 1.27 s while the listeners are overloaded. The idle timer's p99 goes from 34 to 120 µs.
  Everything else is the same to within a few percent.

What the network adds (`esp32s3-eth` against `esp32s3-n16r8`, same board):

- **HTTP round trip** from the computer, a new connection per request: 12 ms at rest, median 52 ms and maximum
  262 ms with the GC running, 24 ms during the event flood, up to 1.3 s while the listeners are overloaded.
- **503 under flood**: during the throughput phase 100 requests out of 124 got a 503 in about 17 ms. The request
  is an event like any other, and with the queue full it is refused at once rather than left waiting.
- **The idle timer** gets slower at the tail when the network is on and requests come in: p99 3 ms instead of
  0.13 ms. The median does not move (113 µs).
- **The rest** (interpreter, GPIO, GC pauses, memory) is the same to within 1%.
- The HTTP server answers HTTP/1.1 with Content-Length and keeps the connection open even when the request is
  HTTP/1.0, which never ends a client that waits for the server to close (PHP's http:// wrapper):
  `tools/http-latency.php` reads up to Content-Length on a socket instead.

What the 8 MB board answers:

- **GC pause**: one full pass grows about linearly with the live data: 17 ms at 0.25 MB, 36 ms at 0.5 MB, 69 ms
  at 1 MB (4 003 roots), 73 ms with the threshold raised once. In the automatic loop of the gc group the slowest
  iteration took 149 ms, and the first automatic run of the events phase, at the raised threshold of
  14 001 roots, 182 ms.
- **Under GC load**, with 0.95 MB live, a 20 Hz timer has a median latency of 32 ms, p99 102 ms and a maximum of
  160 ms, with no tick dropped: the queue holds them while the collector runs.
- **The interpreter** runs at the same speed as on the 2 MB quad board, to the nanosecond: its hot code and data
  are in the cache. Where the two differ is where the memory is: the 8 MB board scans a 1 MB PHP array in
  external RAM 1.2× slower than a cached one.

What the 2 MB board can and cannot answer:

- **GC pause**: one full pass over 0.05 MB of live data (266 objects, 269 roots) takes 3.8 ms. That is about
  14 µs per object in the graph, a rough guide for larger graphs; measuring multi-megabyte pauses needs a board with
  8 MB of PSRAM.
- **Events GC phase**: the churn listener here collects every ~130 roots, at almost every call, so the timer
  latency in that phase (median 9 ms) measures a saturated loop, not the pauses of the automatic collector.
- **Drops**: the counters work the same as on any board: 1 443 events dropped out of 2 002 under overload without
  coalescing, 0 with it, and the warning printed once per class.
- **Quad vs octal PSRAM**: the two boards run the interpreter at the same speed; the 2 MB board cannot run the
  tests that read external RAM out of the cache, so the memory itself is not compared.
