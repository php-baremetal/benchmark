<?php
// gpio: how fast PHP can drive a pin, against the same loop in C. Toggling a pin from a loop is the worst way
// to make a signal (timing jitters with everything else the chip does) and the best way to see the cost of
// one PHP call into the hardware; the C figure is the ceiling the ESP-IDF GPIO driver allows.
//
// "write" is one gpio_write() call. A square wave needs two writes per period, so the toggle frequency is
// 1 / (2 x ns per write).

namespace Bench\Gpio;

use function Bench\emit;
use function Bench\now;
use function Bench\skip;
use function Bench\stats;

function run(array $config): void
{
    $pin = \Bench\Env\gpio_pin($config);
    [$n, $reps] = $config['mode'] === 'quick' ? [5000, 5] : [50000, 15];
    if (!function_exists('gpio_write')) {
        skip('gpio.php_write', 'ext-gpio is not in the firmware');
        return;
    }
    if ($pin === null) {
        skip('gpio.php_write', 'no pin to toggle: set gpio_pin in config.php (the board names no LED_BUILTIN)');
        return;
    }
    gpio_mode($pin, GPIO_OUTPUT);

    // Unrolled by two, the way a toggle loop is written: high, low.
    $php = [];
    for ($r = 0; $r <= $reps; $r++) {
        $t0 = now();
        for ($i = 0; $i < $n; $i += 2) {
            gpio_write($pin, 1);
            gpio_write($pin, 0);
        }
        $dt = (now() - $t0) / $n;
        if ($r > 0) {         // the first run is the warm-up
            $php[] = $dt;
        }
    }
    $s = stats($php);
    emit('gpio.php_write', 'ns/op', $s + [
        'pin' => $pin,
        'writes' => $n,
        'toggle_khz' => 1e6 / (2 * $s['median']),
    ]);

    if (!function_exists('bench_native_gpio_toggle')) {
        skip('gpio.c_write', 'the benchmark native extension is not in the firmware');
        return;
    }
    $c = [];
    for ($r = 0; $r <= $reps; $r++) {
        $ns = bench_native_gpio_toggle($pin, $n * 10);
        if ($ns === null) {
            skip('gpio.c_write', "GPIO $pin cannot be an output for the platform driver");
            return;
        }
        if ($r > 0) {
            $c[] = $ns / ($n * 10);
        }
    }
    $sc = stats($c);
    emit('gpio.c_write', 'ns/op', $sc + [
        'writes' => $n * 10,
        'toggle_khz' => 1e6 / (2 * $sc['median']),
        'php_over_c' => $s['median'] / $sc['median'],
    ], "the platform's GPIO driver call in a C loop, called once from PHP");
}
