# esp32 (ESP-IDF)

The esp32 SDK builds php-baremetal on ESP-IDF for the ESP32-S3 and the ESP32-P4. A result depends on the chip,
the memory and how the firmware was built, and the suite treats each of those as a knob: you change one at a
time and hold everything else still. This page lists the knobs, how to turn each one, and what each one
isolates. [Platforms](../platforms.md) explains what is shared between platforms.

## Boards

The SDK's generic boards are enough. Use the one that matches the module, and report the exact module with
the results.

| Board id (`--board=`) | Chip | PSRAM | CPU (SDK default) |
| --- | --- | --- | --- |
| `generic-esp32s3-octal` | ESP32-S3 | octal, 80 MHz | 240 MHz |
| `generic-esp32s3-quad` | ESP32-S3 | quad, 80 MHz | 240 MHz |
| `generic-esp32p4` | ESP32-P4 | hex, 200 MHz | 360 MHz (silicon before v3), 400 MHz (v3.1 and later, with `"revision": "v3"`) |

A board file from a board package (for example `espressif-esp32-s3-devkitc-1-n16r8`) is also fine: it selects
the same chip and PSRAM fragments.

## Platform layer

`packages/esp32/esp32-bench-hal`: the clock is `esp_timer` (1 µs steps). The facts come from the sdkconfig:
`xram_type` (psram), `xram_mode` (quad, octal, hex), `xram_mhz`, `flash_mode`, `flash_freq`,
`cpu_mhz_config`, `optimization`, the cache sizes, `tick_hz`, and `php_core`, the core the PHP task runs on.
The C GPIO loop calls `gpio_set_level()`. Internal and external RAM come from `heap_caps_malloc()`, and the
default GPIO is 2.

## Variants

A variant changes one knob. It adds packages, SDK options, or both, and is described in
`platforms/esp32/platform.json`. The memory and CPU clocks are tiny local packages
(`packages/esp32/esp32-tune-*`) that add an sdkconfig fragment, which phpbm applies **after** the chip's, so
the variant wins. Choose variants when you generate the project:

```bash
php tools/platform.php esp32 --board=generic-esp32s3-octal --variant=psram-40m
cd suite && composer update && phpbm flash
```

Variants can be combined, except two that change the same knob (two PSRAM clocks): `tools/platform.php`
refuses those.

### Memory and clock

| `--variant=` | Adds | Changes | Boards | Isolates |
| --- | --- | --- | --- | --- |
| `psram-40m` | `esp32-tune-psram-40m` | PSRAM 80 → 40 MHz | ESP32-S3 (quad, octal) | PSRAM bandwidth alone: the flash clock does not move |
| `psram-120m` | `esp32-tune-psram-120m` | PSRAM **and flash** 80 → 120 MHz | ESP32-S3 | PSRAM plus code fetch (see below) |
| `psram-p4-80m` | `esp32-tune-psram-p4-80m` | PSRAM 200 → 80 MHz | ESP32-P4 | PSRAM bandwidth alone |
| `cpu-160m` | `esp32-tune-cpu-160m` | CPU 240 → 160 MHz | ESP32-S3 | the interpreter's share of the time |

### Interpreter speed

PHP's JIT does not exist for these chips: it generates code for x86 and ARM64 only, and needs memory that is
both writable and executable. These variants measure what can make the interpreter itself faster.

| `--variant=` | Adds | Changes | Boards | Measures |
| --- | --- | --- | --- | --- |
| `opt-performance` | option `optimization: performance` | the whole firmware, PHP included, at `-O2` instead of `-Os` | all | the compiler's share. On the ESP32-S3 larger code can miss the 16–32 KB instruction cache more, so the gain is not a given. Compare the firmware size too |
| `opcache` | `php-baremetal/php-opcache`, option `opcache-memory: 1024` | the suite's code goes through OPcache's optimizer (no JIT) and is kept compiled in PSRAM | 4 MB of PSRAM or more (S3 octal, P4) | what the optimizer's passes save at run time. `memory_limit` is 1 MB smaller, so the largest GC sizes may be skipped |

`env.vm_kind` (`call` or `hybrid`) and `env.opcache` (`on` or `off`) say what a run actually had; the report
shows both in the column header when they differ from the default.

### The hybrid VM (not yet a variant)

PHP picks how it dispatches opcodes when it is built:

- with the **call** VM, each opcode is a C function call;
- with the **hybrid** VM, the hot handlers are labels in one function (`execute_ex`), reached by a computed
  `goto`, and `execute_data` and the opline stay in two fixed registers. It is PHP's default on x86 and ARM64.

Hybrid needs `HAVE_GCC_GLOBAL_REGS`, which the SDKs leave off, so both chips run the call VM today. An
experiment with a copy of the esp32 SDK 2.0.0 (December 2026) gave:

| Chip | Result |
| --- | --- |
| ESP32-S3 (Xtensa) | **Does not compile.** PHP has no fixed registers for Xtensa, and its generated VM does not build without them (`zend_vm_get_opcode_handler_func`, `vm_stack_data`). The windowed register ABI of the Xtensa makes reserving two registers impractical: no hybrid VM on the S3. |
| ESP32-P4 (RISC-V 32) | **Compiles** once PHP's fixed registers for RISC-V (`x18`, `x19`, today limited to `__riscv_xlen == 64`) are allowed on 32-bit too. `execute_ex` grows from 108 bytes to 37 KB. **Not yet run:** whether it works, and how much faster it is, needs a P4 board. |

The changes for the P4 are one line in the SDK's `php_config.h` (`#define HAVE_GCC_GLOBAL_REGS 1`, for RISC-V
only) and one line in PHP's `Zend/zend_execute.c` (drop `&& __riscv_xlen == 64`). The interrupt handlers and
ESP-IDF's own code save `x18` and `x19` like any callee-saved register, as on x86-64, where PHP does the same.
To become a `vm-hybrid` variant it needs an SDK option, because a package cannot change PHP's build
configuration. Then a run on a P4 compares it with the call VM in the `cpu` and `handler` groups.

### PSRAM at 120 MHz on the ESP32-S3

The ESP32-S3 drives flash and PSRAM from one memory controller. ESP-IDF 6.1 has timing tables for 120 MHz
PSRAM only when the flash is at 120 MHz too, so `psram-120m` moves both:

- `CONFIG_SPIRAM_SPEED_120M`, and `CONFIG_IDF_EXPERIMENTAL_FEATURES`. Octal PSRAM at 120 MHz is experimental
  in ESP-IDF: it can fail after the chip's temperature changes by about 20 °C. Quad PSRAM at 120 MHz is
  stable.
- `CONFIG_ESPTOOLPY_FLASHFREQ_120M` with the flash High Performance Mode (`CONFIG_SPI_FLASH_HPM_ENA`), which
  the flash chips of Espressif's modules support, and `CONFIG_BOOTLOADER_FLASH_DC_AWARE` for the chips that
  need their dummy cycles changed above 80 MHz.

Because code fetch speeds up too, a 120 MHz run does not show the PSRAM alone. Read it as "the fastest memory
setting this chip allows". To see the PSRAM alone, compare 40 MHz with 80 MHz.

If a board does not boot with this variant, its flash chip does not support 120 MHz: report that, and do not
publish a 120 MHz result for it.

## The matrix to publish

The smallest set that answers "how much does the memory matter":

| Run | `tools/platform.php esp32 …` |
| --- | --- |
| S3-O80 | `--board=generic-esp32s3-octal` (an N16R8 or N8R8 module) |
| S3-O40 | `--board=generic-esp32s3-octal --variant=psram-40m` |
| S3-Q80 | `--board=generic-esp32s3-quad` (an N8R2 module) |
| S3-Q40 | `--board=generic-esp32s3-quad --variant=psram-40m` |
| S3-O80-160 | `--board=generic-esp32s3-octal --variant=cpu-160m` |
| P4-H200 | `--board=generic-esp32p4` |
| P4-H80 | `--board=generic-esp32p4 --variant=psram-p4-80m` |

Optional runs: S3-Q120 and S3-O120 (`--variant=psram-120m`).

For the interpreter, on the same S3 octal board:

| Run | `tools/platform.php esp32 …` |
| --- | --- |
| S3-O80-O2 | `--variant=opt-performance` |
| S3-O80-OPC | `--variant=opcache` |
| S3-O80-O2-OPC | `--variant=opt-performance --variant=opcache` |

Compare each with S3-O80 in the `cpu` and `handler` groups. The `memory` group shows what each one costs.

How to read the matrix:

- **O80 vs O40, Q80 vs Q40, H200 vs H80:** what the PSRAM clock does to each benchmark. If a figure barely
  moves, that work is interpreter-bound or cache-resident. If it moves, it waits on PSRAM.
- **O80 vs Q80:** octal against quad lines at the same clock.
- **O80 vs O80-160:** what the CPU clock does. Interpreter-bound work scales close to 240/160 = 1.5×.
- **S3 vs P4:** a different CPU, cache hierarchy (the P4 has an L2 cache) and PSRAM at once. Compare the
  pattern, not one number.

## Checked builds

All the variants above have been built with phpbm 1.0.1 and the esp32 SDK 2.0.0 (ESP-IDF 6.1.1):

- the base ESP32-S3 octal suite;
- S3 octal with `psram-40m`;
- S3 octal with `psram-120m` and `cpu-160m` together;
- the ESP32-P4 with `psram-p4-80m`;
- S3 octal with `opt-performance` and `opcache` together (`-O2` in the sdkconfig, OPcache linked in).

The resulting sdkconfig values were checked. Whether a given board then runs reliably at 120 MHz depends on
its flash chip and its temperature, and only that board can tell you.
