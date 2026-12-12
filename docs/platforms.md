# Platforms

php-baremetal runs on more than one family of microcontrollers, each through its own SDK: today **esp32**
(ESP-IDF) and **stm32** (Zephyr, in development), and more will follow. The suite is written so that a result
from one platform means the same thing as a result from another, and so that adding a platform changes no
benchmark.

## What is shared and what is not

| Part | Shared by every platform | Per platform |
| --- | --- | --- |
| The benchmarks (`suite/project-src`) | yes: plain PHP over php-baremetal's portable extensions (ext-events, ext-gpio, ext-sys) | – |
| The C reference (`packages/bench-native`) | yes: the PHP functions, the memory loops, the output | – |
| The platform layer (`bench_hal.h`) | the interface | an implementation: `packages/<platform>/<platform>-bench-hal` |
| Build variants (memory clock, CPU clock, …) | – | `packages/<platform>/<platform>-tune-*` |
| SDK, PHP version, boards, package versions | – | `platforms/<platform>/platform.json` |
| Tools (`capture.php`, `report.php`, `http-latency.php`) | yes | – |

This is the same split php-baremetal uses for its own extensions. `ext-gpio` is one package, and each SDK has
its `<platform>-gpio-hal`.

## Choosing the platform

`suite/composer.json` is generated from the platform's file:

```bash
php tools/platform.php --list                       # platforms, boards, variants
php tools/platform.php esp32                        # default board
php tools/platform.php esp32 --board=generic-esp32p4 --variant=psram-p4-80m
cd suite && composer update && phpbm flash
```

Switching platform deletes `suite/composer.lock` and `suite/phpbm.lock`, because they belong to the previous
platform. Commit `platforms/<platform>/platform.json`, not the generated file.

## Names that do not depend on the chip

The results use neutral names, so that a table can put an ESP32 next to an STM32:

| In the results | ESP32 | STM32 |
| --- | --- | --- |
| external RAM, `xram_*`, `ram.c_external_*` | PSRAM | SDRAM (or the board's external SRAM) |
| internal RAM, `ram.c_internal_*` | the chip's SRAM | the chip's SRAM (Zephyr's system heap) |
| `os`, `os_version` | ESP-IDF | Zephyr |
| `gpio_pin` | GPIO number | port × 16 + line (PA0 = 0, PB3 = 19) |

A fact a platform does not have is simply absent, and the report shows `–` for it. A benchmark that cannot
run on a platform prints a `skipped` line with the reason.

## Platform status

| Platform | SDK | Status | Page |
| --- | --- | --- | --- |
| esp32 | esp32 2.0.0 | built and checked: base, every variant, ESP32-S3 and ESP32-P4 | [esp32](platforms/esp32.md) |
| stm32 | stm32 0.1 (development) | built and run end to end on the QEMU MPS2 board; no real board yet | [stm32](platforms/stm32.md) |

## Adding a platform

Say the new SDK is called `foo`.

1. **The platform layer.** Create `packages/foo/foo-bench-hal`, a `bm-hal` package with
   `"platform": "foo"` that `provide`s `php-baremetal-bench/bench-hal`. Implement every function of
   `packages/bench-native/include/bench_hal.h`:
   - `bench_hal_platform()`;
   - `bench_hal_now_ns()`: the finest monotonic clock the platform has;
   - `bench_hal_facts()`: whatever decides performance, read from the build configuration (CPU clock, memory
     type and clock, compiler optimisation, caches). Use the keys listed in the header when they apply;
   - `bench_hal_default_gpio()`: a pin that is free on every board of the platform, or -1;
   - `bench_hal_gpio_toggle()`: the platform's own GPIO driver call in a loop, the fair reference for PHP's
     `gpio_write()`;
   - `bench_hal_alloc()` / `bench_hal_free()`: blocks of internal and external RAM.

   The two existing HALs are about a hundred lines each.
2. **The platform file.** Create `platforms/foo/platform.json` with the SDK constraint, the PHP version the
   SDK builds, the default board and the other boards, the versions of ext-events, ext-gpio and ext-sys, the
   HAL package, and the variants (an empty object if none yet).
3. **Variants**, if the platform has knobs worth measuring (memory clock, CPU clock): one tiny package each in
   `packages/foo/`, with the build-configuration fragment the SDK accepts (`sdkconfig` on esp32,
   `zephyr-kconfig` on stm32).
4. **A page** `docs/platforms/foo.md`: boards, variants, what to watch for. Add the platform to the table above.
5. **Check it**: `php tools/platform.php foo`, a `quick` run, and `tools/report.php` on its log. Every group
   should either produce its lines or print a `skipped` line that says why.

Nothing in `suite/project-src`, `packages/bench-native` or `tools/` needs to change. If one of them does,
that is a portability bug in the suite: fix it there, for every platform.
