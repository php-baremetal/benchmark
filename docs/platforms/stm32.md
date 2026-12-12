# stm32 (Zephyr)

The stm32 SDK builds php-baremetal on Zephyr for STM32 chips (the STM32H747 first) and for an emulated board.
It is **in development** (0.x, not yet in the release index), and PHP is 8.4 there. Results on it are
previews: say so when you publish them, and run them again when the SDK is released.

## Boards

| Board id | What | Use |
| --- | --- | --- |
| `qemu-mps2-an500` | QEMU MPS2 AN500 (Cortex-M7 emulator) | checking that the suite runs: QEMU does not model timing, so its numbers are not results |

STM32H747 boards will be added here as their board files are released.

## Platform layer

`packages/stm32/stm32-bench-hal`:

| Function | Implementation |
| --- | --- |
| clock | Zephyr's hardware cycle counter (`k_cycle_get_64()`, or the 32-bit counter extended in software), in ns |
| facts | `os` (Zephyr), `os_version`, `soc`, `zephyr_board`, `hw_cycle_hz`, `xram_type`, `optimization`, `icache` / `dcache`, `tick_hz` |
| GPIO | `gpio_pin_set_raw()` in a loop; pin numbers are port × 16 + line, as in ext-gpio |
| internal RAM | Zephyr's system heap (`k_malloc`); absent when the firmware has none, and then `ram.c_internal_*` is skipped |
| external RAM | `malloc()`, whose heap is in the board's external RAM like PHP's |

There is no default GPIO, because no pin is free on every STM32 board. The GPIO group uses the board's
`LED_BUILTIN` when its board file names one; otherwise set `gpio_pin` in `config.php`, or the group is skipped.

## Packages not yet on the registry

Until the stm32 SDK is released, its HALs (`php-baremetal/stm32-gpio-hal`, `stm32-sys-hal`,
`stm32-events-hal`) are not on repository.php-baremetal.com. Point Composer at a local checkout of the
php-baremetal packages:

```bash
php tools/platform.php stm32 --repo='/path/to/php-baremetal/packages/stm32-*'
```

A path repository takes a package's version from its `composer.json` (`version`) or its git tag. Packages
with neither need a version given in the repository's `versions` option, as the stm32 SDK's own
`tests/qemu/run-example.php` does.

## Running on the emulator

```bash
cd suite
phpbm build
phpbm flash --port qemu
phpbm monitor --port qemu > ../results/raw/stm32-qemu.log
```

Use `mode: quick`. The emulator runs the suite end to end, which proves that every group works on the
platform, but the times are QEMU's, not a chip's.

On the MPS2 board these lines are `skipped`, as expected:

- `gpio.php_write` and `gpio.c_write`: the board names no LED. Set `gpio_pin` to try them;
- `ram.c_internal_*`: the firmware's system heap is 16 KB and mostly taken, so 8 KB blocks cannot be had;
- `ram.c_external_1024k`: the board has 12 MB of RAM, and PHP's `memory_limit` takes 10 MB of it, so the C
  heap has no two free 1 MB blocks left. On a board with 32 MB of SDRAM it runs.

## Variants

None yet. The knobs worth adding are the SDRAM clock and the CPU clock of the STM32H747 (`zephyr-kconfig`
fragments, as `packages/esp32/*-tune-*` do with sdkconfig), and the instruction and data caches.
