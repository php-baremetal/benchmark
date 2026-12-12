# Running the suite

## What you need

- phpbm 1.0 or later, with the platform's SDK and toolchain (for example `phpbm sdk:install esp32`,
  `phpbm toolchain:install`).
- Composer and PHP 8.3 or later on the computer (for phpbm and for the tools).
- A board of a supported platform ([platforms](platforms.md)), on a USB cable. Nothing needs wiring. The
  GPIO benchmark drives `gpio_pin`: the board's built-in LED, else the platform's default (GPIO 2 on ESP32),
  so leave that pin free.

## 1. Choose the platform and the board

```bash
php tools/platform.php --list
php tools/platform.php esp32 --board=generic-esp32s3-octal
cd suite
composer update
```

The platform pages list the boards: [esp32](platforms/esp32.md#boards), [stm32](platforms/stm32.md#boards).

## 2. Set up the run

Edit `suite/project-src/config.php`:

- `label`: a name for this run, such as `devkitc-n16r8`.
- `mode`: `full` for results, `quick` to check that everything works first.
- `gpio_pin`, if the default pin is used on your board (`null` picks it).

For a variant, generate the project with it (for example `php tools/platform.php esp32 --variant=psram-40m`)
and run `composer update` again.

## 3. Build, flash, capture

```bash
phpbm flash -p /dev/ttyACM0
php ../tools/capture.php /dev/ttyACM0 ../results/raw/devkitc-n16r8-o80.log
# press RESET on the board
```

The suite waits 5 seconds after boot (`start_delay_s`), then prints `BENCH-BEGIN` and one `BENCH` line per
measurement, with `# …` progress lines in between. It ends with `BENCH-END`, and `capture.php` stops there. A
`full` run takes a few minutes for the synchronous groups plus four event phases of 20 s each. On Windows, run
`phpbm monitor` and save its output to a file instead.

The board keeps running afterwards: the reactor stays up with every source stopped.

## 4. Report

```bash
cd ..
php tools/report.php --json-dir=results/runs --out=results/report.md results/raw/*.log
```

One JSON per log in `results/runs/`, and `results/report.md` with the runs side by side. The report marks a run
that did not reach `BENCH-END`, lists every benchmark that was skipped and why, and quotes the event-drop
warnings the firmware printed.

## Boards with 2 MB of external RAM: two passes

With 2 MB of PSRAM, an ESP32-S3 gives PHP a `memory_limit` of 768 KB, of which about 400 KB are in use before the
script starts. The suite compiles the code of the configured groups before it runs anything (compiling needs
large free blocks, which are gone once tests have run), and on such a board all eight groups do not fit at once.
Run them in two passes, each with its own build, flash and capture:

1. `'groups' => ['env', 'memory', 'cpu', 'gpio', 'ram', 'handler', 'gc']`
2. `'groups' => ['env', 'events']`

Then join the two logs into one, with a single `BENCH-END` at the end, and give that to `tools/report.php`. Where
a group finds less memory than it needs, it measures less, and says so in its BENCH line or skips the
measurement: the largest GC size that fits instead of the list in `gc_live_mb`, no automatic-collection loop in
the gc group, and an events GC phase whose listener collects by itself at the number of garbage roots that fits
(`collect_at_roots` in the result) instead of waiting for the automatic threshold.
[results/README.md](../results/README.md) lists the runs made this way.

## Optional: HTTP latency during the event phases

1. `composer require php-baremetal/ext-web` in `suite/`, and then:
   - on Wi-Fi: `composer require php-baremetal/ext-wifi`, and set `wifi_ssid` and `wifi_password` in
     `config.php`;
   - on a board with Ethernet (for example `waveshare-esp32-s3-eth`, from `php-baremetal/boards-waveshare`):
     `"options": {"network": "on"}` in `extra.baremetal` and no SSID. The address is in phpbm's start-up line
     `phpbm: network w5500 <ip>`.
2. Leave `--seconds` long enough to cover the event phases: the tool stops when the board says `done`.
3. Flash and capture as above. When the board prints `BENCH-HTTP <ip>`, run on the computer:

   ```bash
   php tools/http-latency.php http://<ip>/ping --rate=5 --seconds=150 --out=results/raw/devkitc-n16r8-o80-http.log
   ```

4. Append its output to the board log (`cat …-http.log >> …-o80.log`) and run the report.

Wi-Fi changes the load on the chip. Publish HTTP runs as their own configuration, never mixed with runs
without Wi-Fi.

## Checking the suite in the simulator

Emulators are useful to check a change to a benchmark. QEMU does not model timing, so their numbers are
**not** results:

- the php-baremetal simulator (sim.php-baremetal.com) runs the suite's PHP on an emulated ESP32-S3. It cannot
  build the native extension (it builds only registry packages);
- the stm32 SDK runs the whole firmware, native extension included, on QEMU's MPS2 board
  ([stm32](platforms/stm32.md#running-on-the-emulator)).

## When something goes wrong

| Symptom | Cause |
| --- | --- |
| `skipped … does not fit in memory_limit` | The board has less external RAM than that size needs. This is expected on 2 MB boards. |
| `skipped … native extension is not in the firmware` | `php-baremetal-bench/bench-native` was removed from `composer.json`. |
| `skipped gpio.php_write … no pin to toggle` | The platform has no default pin and the board names no LED: set `gpio_pin`. |
| Composer cannot find `php-baremetal-bench/bench-hal` | `suite/composer.json` was written by hand without the platform's HAL: regenerate it with `tools/platform.php`. |
| No `BENCH-END`, the board restarted | A fatal error, which the log shows. Report it as an issue with the log. |
| `Allowed memory size of 786432 bytes exhausted` | A 2 MB board running every group at once: run [two passes](#boards-with-2-mb-of-external-ram-two-passes). |
| An ESP32-S3 does not boot with `psram-120m` | The flash chip does not run at 120 MHz. See [esp32](platforms/esp32.md#psram-at-120-mhz-on-the-esp32-s3). |
