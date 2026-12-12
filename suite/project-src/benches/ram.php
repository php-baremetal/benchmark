<?php
// ram: how the memory itself performs, and how much of it shows through PHP. PHP's heap lives in the board's
// external RAM (PSRAM on ESP32, SDRAM on STM32) behind the chip's data cache: data that fits in the cache runs
// near internal-RAM speed, data that does not pays the external bus. Running this group on the same board with
// different memory clocks (docs/platforms/*.md) separates the part of a handler's time that is memory from
// the part that is the interpreter.

namespace Bench\Ram;

use function Bench\emit;
use function Bench\now;
use function Bench\skip;
use function Bench\stats;

/** Sums a packed array of $size ints $rounds times; ns per element read. */
function scan(int $size, int $rounds, int $reps): array
{
    $a = range(1, $size);
    $out = [];
    for ($r = 0; $r <= $reps; $r++) {
        $t0 = now();
        for ($k = 0; $k < $rounds; $k++) {
            $sum = 0;
            foreach ($a as $v) {
                $sum += $v;
            }
        }
        $dt = (now() - $t0) / ($size * $rounds);
        if ($r > 0) {
            $out[] = $dt;
        }
    }
    return $out;
}

function run(array $config): void
{
    $quick = $config['mode'] === 'quick';
    $reps = $quick ? 3 : 9;

    // C: raw bandwidth with memset / a 32-bit read loop / memcpy. 8 KB fits in any data cache; 1 MB of external
    // RAM fits in none of the chips' caches (the ESP32-P4's 256 KB L2 included), so it measures the bus.
    // Internal RAM is scarce: 64 KB is enough there.
    if (function_exists('bench_native_mem')) {
        foreach (['internal' => [8 * 1024, 64 * 1024], 'external' => [8 * 1024, 1024 * 1024]] as $where => $sizes) {
            foreach ($sizes as $bytes) {
                $res = [];
                for ($r = 0; $r < $reps; $r++) {
                    $one = bench_native_mem($where, $bytes, max(1, intdiv($quick ? 1 << 20 : 8 << 20, $bytes)));
                    if ($one === null) {
                        break;
                    }
                    $res[] = $one;
                }
                $id = sprintf('ram.c_%s_%dk', $where, $bytes / 1024);
                if ($res === []) {
                    skip($id, "cannot allocate $bytes bytes of $where RAM");
                    continue;
                }
                emit($id, 'MB/s', [
                    'write' => stats(array_column($res, 'write'))['median'],
                    'read' => stats(array_column($res, 'read'))['median'],
                    'copy' => stats(array_column($res, 'copy'))['median'],
                    'bytes' => $bytes,
                ]);
            }
        }
    } else {
        skip('ram.c_bandwidth', 'the benchmark native extension is not in the firmware');
    }

    // PHP: the same read pattern through the interpreter. 512 ints (8 KB of zvals) stay in the cache; 65536
    // (1 MB) do not. The difference between the two is what the external RAM costs a loop over data.
    $small = stats(scan(512, $quick ? 16 : 128, $reps));
    emit('ram.php_scan_cached', 'ns/element', $small + ['elements' => 512]);
    if (\Bench\fits(65536 * 16 * 1.2)) {
        $large = stats(scan(65536, 1, $reps));
        emit('ram.php_scan_external', 'ns/element', $large + [
            'elements' => 65536,
            'slowdown' => $large['median'] / $small['median'],
        ]);
    } else {
        skip('ram.php_scan_external', 'a 1 MB array does not fit in memory_limit');
    }

    // PHP strings: copying 256 KB (str_repeat writes it, strrev reads it and writes a copy).
    if (!\Bench\fits(3 * 262144)) {
        skip('ram.php_string_256k', 'three 256 KB strings do not fit in memory_limit');
        return;
    }
    $block = str_repeat('0123456789abcdef', 16384);   // 256 KB
    $w = $rv = [];
    for ($r = 0; $r <= $reps; $r++) {
        $t0 = now();
        $s = str_repeat('a', 262144);
        $t1 = now();
        $x = strrev($block);
        $t2 = now();
        if ($r > 0) {
            $w[] = 262144 / (($t1 - $t0) / 1e3);    // bytes per microsecond = MB/s (10^6 bytes)
            $rv[] = 262144 / (($t2 - $t1) / 1e3);
        }
        unset($s, $x);
    }
    emit('ram.php_string_256k', 'MB/s', ['str_repeat' => stats($w)['median'], 'strrev' => stats($rv)['median']]);
}
