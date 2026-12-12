<?php
// memory: where the RAM goes. The engine's own footprint before any user code, what compiling a script costs
// (kept and at its peak), and how much application data fits, measured the same way on every board.

namespace Bench\Memory;

use function Bench\emit;
use function Bench\kb;
use function Bench\now;
use function Bench\say;
use function Bench\skip;
use function Bench\stats;

/** One row of the working set: the shape of a typical log or sensor record. */
function row(int $i): array
{
    return [
        'id' => $i,
        'ts' => 1765400000 + $i,
        'sensor' => 'sensor-' . ($i % 16),
        'value' => $i * 0.5,
        'tags' => ['raw', 'ok'],
    ];
}

function footprint(): void
{
    $fields = [
        'zend_usage' => memory_get_usage(),          // what the script's own request heap holds right now
        'zend_peak' => memory_get_peak_usage(),
        'zend_reserved' => memory_get_usage(true),   // Zend MM chunks taken from the pool
    ];
    if (function_exists('sys_available')) {
        $fields += [
            // ext-sys's psram_* functions report the external RAM on every platform (PSRAM on ESP32, the C
            // heap's share of the SDRAM on STM32).
            'xram_size' => sys_psram_size(),
            'xram_free' => sys_psram_free(),
            'xram_largest_free' => sys_psram_largest_free(),
            'internal_free' => sys_heap_free(),
            'internal_size' => sys_heap_size(),
        ];
        // External RAM no longer free once PHP has started: the engine (persistent tables, the Zend MM pool
        // that backs memory_limit, the event slots) and the firmware below it.
        $fields['xram_used'] = $fields['xram_size'] - $fields['xram_free'];
    }
    emit('memory.footprint', 'bytes', $fields);
}

function compile_cost(array $config): void
{
    // Every repetition keeps its compiled copy until the end of the run: with less than 1 MB to spare, two are
    // enough, and leave room for the groups that come after.
    $reps = $config['mode'] === 'quick' || \Bench\headroom() < 1048576 ? 2 : 5;
    foreach (['small', 'medium', 'large'] as $k => $name) {
        $path = __DIR__ . "/../fixtures/$name.php";
        $source = @file_get_contents($path);
        if ($source === false) {
            skip("memory.compile_$name", "cannot read $path");
            continue;
        }
        $lines = substr_count($source, "\n");
        $code = substr($source, strlen("<?php\n"));
        $kept = $peak = $time = [];
        for ($r = 0; $r < $reps; $r++) {
            // Compiled code is never freed: every repetition keeps its copy. Compiling takes up to about 35 times
            // the source while it runs; a small board stops when that no longer fits.
            if (!\Bench\fits(strlen($code) * 35.0)) {
                break;
            }
            // A fresh namespace each time, so the same code can be compiled again; eval() runs the same
            // compiler as include.
            $unique = str_replace('namespace Fixture;', "namespace Fixture\\R{$k}x{$r};", $code);
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $t0 = now();
            eval($unique);
            $time[] = (now() - $t0) / 1000.0;
            $kept[] = (float) (memory_get_usage() - $before);
            $peak[] = (float) (memory_get_peak_usage() - $before);
        }
        if ($kept === []) {
            skip("memory.compile_$name", 'compiling it does not fit in memory_limit');
            continue;
        }
        emit("memory.compile_$name", 'bytes', [
            'lines' => $lines,
            'source_bytes' => strlen($source),
            'kept' => stats($kept)['median'],
            'peak' => stats($peak)['max'],
            'compile_us' => stats($time),
            'reps' => count($kept),
        ]);
    }
}

function working_set(array $config): void
{
    gc_collect_cycles();
    // The probe that measures a row: 1 000 rows (about 400 KB on 32-bit builds), fewer when they do not fit.
    $probeRows = (int) min(1000, floor(\Bench\headroom() * 0.5 / 600));
    if ($probeRows < 50) {
        skip('memory.working_set', 'not even 50 rows fit in memory_limit');
        return;
    }
    $before = memory_get_usage();
    $probe = [];
    for ($i = 0; $i < $probeRows; $i++) {
        $probe[] = row($i);
    }
    $perRow = (memory_get_usage() - $before) / $probeRows;
    unset($probe);
    \Bench\settle();

    $free = \Bench\headroom();
    $fits = (int) floor($free * 0.9 / $perRow);
    $target = 5000;
    $fields = ['bytes_per_row' => $perRow, 'probe_rows' => $probeRows, 'rows_that_fit' => $fits, 'target_rows' => $target];
    if ($fits >= $target) {
        $before = memory_get_usage();
        $t0 = now();
        $rows = [];
        for ($i = 0; $i < $target; $i++) {
            $rows[] = row($i);
        }
        $fields['build_ms'] = (now() - $t0) / 1e6;
        $fields['target_bytes'] = memory_get_usage() - $before;
        $t0 = now();
        $sum = 0.0;
        foreach ($rows as $r) {
            $sum += $r['value'];
        }
        $fields['scan_ms'] = (now() - $t0) / 1e6;
        unset($rows);
    }
    emit('memory.working_set', 'bytes', $fields, 'rows of 5 fields: id, ts, sensor, value, tags (2 strings)');
    say(sprintf('working set: %.0f B/row, %d rows fit in %s', $perRow, $fits, kb($free)));
}

function run(array $config): void
{
    footprint();
    compile_cost($config);
    working_set($config);
}
