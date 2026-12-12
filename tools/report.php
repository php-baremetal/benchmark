<?php
// Turns console logs of the suite into results: one JSON file per run and a Markdown table that puts the runs
// side by side.
//
//   php tools/report.php [--json-dir=results/runs] [--out=results/report.md] LOG [LOG ...]
//
// A log is what `phpbm monitor` printed from the board's boot to the BENCH-END line (tools/capture.php saves
// one). Lines the suite did not print (the SDK's boot log) are ignored, except the phpbm start-up line and
// the event-drop warnings, which are kept as evidence.

declare(strict_types=1);

const ROWS = [
    'Footprint' => [
        ['External RAM used once PHP has started', 'memory.footprint', 'xram_used', 'kb'],
        ['External RAM free (largest block)', 'memory.footprint', 'xram_largest_free', 'kb'],
        ['Internal RAM free', 'memory.footprint', 'internal_free', 'kb'],
        ['Request heap at script start (memory_get_usage)', 'memory.footprint', 'zend_usage', 'kb'],
        ['memory_limit', 'env', 'memory_limit', 'raw'],
        ['Compile small (lines) kept / peak', 'memory.compile_small', ['lines', 'kept', 'peak'], 'compile'],
        ['Compile medium (lines) kept / peak', 'memory.compile_medium', ['lines', 'kept', 'peak'], 'compile'],
        ['Compile large (lines) kept / peak', 'memory.compile_large', ['lines', 'kept', 'peak'], 'compile'],
        ['Compile large: time (median)', 'memory.compile_large', 'compile_us.median', 'us'],
        ['Working set: bytes per row', 'memory.working_set', 'bytes_per_row', 'int'],
        ['Working set: rows that fit', 'memory.working_set', 'rows_that_fit', 'int'],
    ],
    'Interpreter (ns per operation, median)' => [
        ['loop iteration', 'cpu.loop_iteration', 'median', 'ns'],
        ['int add', 'cpu.int_add', 'median', 'ns'],
        ['float multiply', 'cpu.float_mul', 'median', 'ns'],
        ['string append', 'cpu.string_append', 'median', 'ns'],
        ['array append', 'cpu.array_append', 'median', 'ns'],
        ['array read', 'cpu.array_read', 'median', 'ns'],
        ['hash write', 'cpu.hash_write', 'median', 'ns'],
        ['hash read', 'cpu.hash_read', 'median', 'ns'],
        ['function call', 'cpu.function_call', 'median', 'ns'],
        ['method call', 'cpu.method_call', 'median', 'ns'],
        ['static call', 'cpu.static_call', 'median', 'ns'],
        ['closure call', 'cpu.closure_call', 'median', 'ns'],
        ['internal function call', 'cpu.internal_call', 'median', 'ns'],
        ['property write', 'cpu.property_write', 'median', 'ns'],
        ['new object', 'cpu.object_new', 'median', 'ns'],
        ['sprintf', 'cpu.sprintf', 'median', 'ns'],
        ['json_encode (4 keys)', 'cpu.json_encode', 'median', 'ns'],
        ['preg_match', 'cpu.preg_match', 'median', 'ns'],
    ],
    'GPIO' => [
        ['PHP gpio_write()', 'gpio.php_write', 'median', 'ns'],
        ['PHP toggle frequency', 'gpio.php_write', 'toggle_khz', 'khz'],
        ['C gpio_set_level()', 'gpio.c_write', 'median', 'ns'],
        ['C toggle frequency', 'gpio.c_write', 'toggle_khz', 'khz'],
        ['PHP / C', 'gpio.c_write', 'php_over_c', 'x'],
    ],
    'Memory speed (internal and external RAM)' => [
        ['C internal 64 KB read / write / copy', 'ram.c_internal_64k', ['read', 'write', 'copy'], 'mbs3'],
        ['C external 8 KB (cached) read / write / copy', 'ram.c_external_8k', ['read', 'write', 'copy'], 'mbs3'],
        ['C external 1 MB read / write / copy', 'ram.c_external_1024k', ['read', 'write', 'copy'], 'mbs3'],
        ['PHP array scan, cached', 'ram.php_scan_cached', 'median', 'ns'],
        ['PHP array scan, 1 MB in external RAM', 'ram.php_scan_external', 'median', 'ns'],
        ['PHP 1 MB scan / cached scan', 'ram.php_scan_external', 'slowdown', 'x'],
        ['PHP 256 KB str_repeat / strrev', 'ram.php_string_256k', ['str_repeat', 'strrev'], 'mbs2'],
        ['IMU listener body (median / p99)', 'handler.imu_sample', ['median', 'p99'], 'us2'],
    ],
    'Garbage collector: one full pass, worst case (median / max)' => [
        ['automatic threshold (roots) at the start of the group', 'gc.empty_pass', 'threshold', 'int'],
        ['empty buffer', 'gc.empty_pass', ['median', 'max'], 'us2'],
        ['0.25 MB live, at the threshold', 'gc.pause_0_25mb', ['median', 'max'], 'ms2'],
        ['0.25 MB live, threshold raised once', 'gc.pause_0_25mb', ['raised.median', 'raised.max'], 'ms2'],
        ['0.5 MB live, at the threshold', 'gc.pause_0_5mb', ['median', 'max'], 'ms2'],
        ['0.5 MB live, threshold raised once', 'gc.pause_0_5mb', ['raised.median', 'raised.max'], 'ms2'],
        ['1 MB live, at the threshold', 'gc.pause_1mb', ['median', 'max'], 'ms2'],
        ['1 MB live, threshold raised once', 'gc.pause_1mb', ['raised.median', 'raised.max'], 'ms2'],
        ['2 MB live, at the threshold', 'gc.pause_2mb', ['median', 'max'], 'ms2'],
        ['2 MB live, threshold raised once', 'gc.pause_2mb', ['raised.median', 'raised.max'], 'ms2'],
        ['4 MB live, at the threshold', 'gc.pause_4mb', ['median', 'max'], 'ms2'],
        ['4 MB live, threshold raised once', 'gc.pause_4mb', ['raised.median', 'raised.max'], 'ms2'],
        ['8 MB live, at the threshold', 'gc.pause_8mb', ['median', 'max'], 'ms2'],
        ['8 MB live, threshold raised once', 'gc.pause_8mb', ['raised.median', 'raised.max'], 'ms2'],
        ['automatic GC, 2 MB live: slowest iteration', 'gc.pause_2mb', 'auto_worst_us.0', 'ms'],
    ],
    'Event-driven runtime' => [
        ['20 Hz timer, idle: latency median / p99 / max', 'events.latency_idle', ['median', 'p99', 'max'], 'us3'],
        ['20 Hz timer, idle: worst period error', 'events.latency_idle', 'period_error_us.max', 'us'],
        ['20 Hz timer under GC load: latency median / p99 / max', 'events.latency_gc', ['median', 'p99', 'max'], 'us3'],
        ['20 Hz timer under GC load: worst period error', 'events.latency_gc', 'period_error_us.max', 'us'],
        ['GC load: live data / GC runs in the phase', 'events.latency_gc', ['live_mb', 'gc_runs'], 'raw2'],
        ['GC load: slowest churn listener', 'events.latency_gc', 'churn_worst_us.0', 'ms'],
        ['20 Hz timer under GC load: ticks dropped', 'events.latency_gc', 'counters.dropped', 'int'],
        ['Throughput: events delivered per second', 'events.throughput', 'delivered_per_s', 'int'],
        ['Throughput: dropped / delivered', 'events.throughput', ['counters.dropped', 'counters.delivered'], 'raw2'],
        ['Overload, no coalescing: delivered / dropped', 'events.drops', ['no_coalesce.delivered', 'no_coalesce.dropped'], 'raw2'],
        ['Overload, coalescing: delivered / coalesced / dropped', 'events.drops', ['coalesce.delivered', 'coalesce.coalesced', 'coalesce.dropped'], 'raw3'],
        ['Small slot pool: size / peak', 'events.drops', ['pools.small.size', 'pools.small.peak'], 'raw2'],
    ],
    'HTTP round trip from the computer (median / p99 / max; tools/http-latency.php output appended to the log)' => [
        ['during latency_idle', 'http.latency_idle', ['median', 'p99', 'max'], 'ms3'],
        ['during latency_gc', 'http.latency_gc', ['median', 'p99', 'max'], 'ms3'],
        ['during throughput', 'http.throughput', ['median', 'p99', 'max'], 'ms3'],
        ['during drops', 'http.drops', ['median', 'p99', 'max'], 'ms3'],
    ],
];

function parse_log(string $path): array
{
    $run = ['file' => basename($path), 'rows' => [], 'skipped' => [], 'warnings' => [], 'boot' => [], 'complete' => false];
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = preg_replace('/\e\[[0-9;]*m/', '', $line);
        $line = rtrim($line, "\r");
        if (str_starts_with($line, 'BENCH {')) {
            $row = json_decode(substr($line, 6), true);
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            if (isset($row['skipped'])) {
                $run['skipped'][$row['id']] = $row['skipped'];
            } else {
                $run['rows'][$row['id']] = $row;
            }
        } elseif (str_starts_with($line, 'BENCH-BEGIN ')) {
            $run['begin'] = json_decode(substr($line, 12), true);
        } elseif ($line === 'BENCH-END') {
            $run['complete'] = true;
        } elseif (str_contains($line, 'events: ') && (str_contains($line, 'dropped') || str_contains($line, 'refused'))) {
            $run['warnings'][] = trim($line);
        } elseif (preg_match('/^(project .*: PHP .*|phpbm: (PSRAM|external RAM|memory) .*)$/', $line)) {
            $run['boot'][] = $line;
        }
    }
    $env = $run['rows']['env'] ?? [];
    // Only what the platform reported: a missing memory clock is left out, not shown as '?'.
    $parts = array_filter([
        $env['platform'] ?? null,
        trim(($env['xram_mode'] ?? $env['xram_type'] ?? '') . (isset($env['xram_mhz']) ? " {$env['xram_mhz']} MHz" : '')),
        isset($env['cpu_mhz']) ? "CPU {$env['cpu_mhz']}" : null,
        $env['optimization'] ?? null,
        isset($env['vm_kind']) && $env['vm_kind'] !== 'call' ? "VM {$env['vm_kind']}" : null,
        ($env['opcache'] ?? 'off') === 'on' ? 'OPcache' : null,
    ], static fn ($p) => $p !== null && $p !== '');
    $run['label'] = ($env['label'] ?? $run['file']) . '<br>' . implode(' · ', $parts);
    return $run;
}

function dig(array $row, string $path): mixed
{
    $v = $row;
    foreach (explode('.', $path) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) {
            return null;
        }
        $v = $v[$k];
    }
    return $v;
}

function fmt(mixed $v, string $how): string
{
    if ($v === null) {
        return '–';
    }
    if (is_array($v)) {
        $parts = array_map(static fn ($x) => $x === null ? '–' : fmt_one($x, $how), $v);
        return implode(' / ', $parts);
    }
    return fmt_one($v, $how);
}

function fmt_one(mixed $v, string $how): string
{
    if (!is_int($v) && !is_float($v)) {
        return (string) $v;
    }
    return match ($how) {
        'kb' => number_format($v / 1024, 0) . ' KB',
        'ns' => $v >= 100 ? number_format($v, 0) . ' ns' : number_format($v, 1) . ' ns',
        'us', 'us2', 'us3' => $v >= 1000 ? number_format($v / 1000, 2) . ' ms' : number_format($v, 1) . ' µs',
        'ms', 'ms2' => number_format($v / 1000, 2) . ' ms',
        'ms3' => number_format($v, 1) . ' ms',
        'khz' => $v >= 1000 ? number_format($v / 1000, 2) . ' MHz' : number_format($v, 0) . ' kHz',
        'x' => number_format($v, 1) . '×',
        'mbs2', 'mbs3' => number_format($v, 0),
        'compile' => number_format((float) $v, 0),
        'int' => number_format($v, 0),
        default => is_float($v) ? (string) round($v, 2) : (string) $v,
    };
}

function cell(array $run, string $id, string|array $field, string $how): string
{
    if (isset($run['skipped'][$id])) {
        return 'skipped';
    }
    $row = $run['rows'][$id] ?? null;
    if ($row === null) {
        return '–';
    }
    if (is_array($field)) {
        $vals = array_map(static fn ($f) => dig($row, $f), $field);
        if ($how === 'compile') {
            [$lines, $kept, $peak] = $vals;
            return sprintf('(%s) %s / %s', $lines ?? '?', fmt($kept, 'kb'), fmt($peak, 'kb'));
        }
        $s = fmt($vals, $how);
        return str_starts_with($how, 'mbs') ? "$s MB/s" : $s;
    }
    return fmt(dig($row, $field), $how);
}

$opts = getopt('', ['json-dir:', 'out:'], $rest);
$logs = array_slice($argv, $rest);
if ($logs === []) {
    fwrite(STDERR, "usage: php tools/report.php [--json-dir=DIR] [--out=FILE] LOG [LOG ...]\n");
    exit(2);
}
$runs = array_map('parse_log', $logs);

if (isset($opts['json-dir'])) {
    @mkdir($opts['json-dir'], 0777, true);
    foreach ($runs as $run) {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo($run['file'], PATHINFO_FILENAME));
        file_put_contents("{$opts['json-dir']}/$name.json", json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
}

$md = "# php-baremetal benchmark results\n\n";
$md .= 'Generated by tools/report.php from ' . count($runs) . " log(s). Every run's full data is in its JSON file;\n";
$md .= "docs/benchmarks.md explains each row.\n\n";
$head = '| | ' . implode(' | ', array_column($runs, 'label')) . " |\n";
$sep = '| --- |' . str_repeat(' ---: |', count($runs)) . "\n";

$md .= "## Runs\n\n" . $head . $sep;
foreach (['platform', 'chip', 'php', 'os', 'os_version', 'cpu_mhz', 'xram_type', 'xram_mode', 'xram_mhz', 'flash_mode', 'flash_freq', 'optimization', 'vm_kind', 'opcache', 'php_core', 'resolution_ns', 'mode'] as $k) {
    $md .= "| $k | " . implode(' | ', array_map(static fn ($r) => fmt($r['rows']['env'][$k] ?? null, 'raw'), $runs)) . " |\n";
}
$md .= '| complete | ' . implode(' | ', array_map(static fn ($r) => $r['complete'] ? 'yes' : '**no** (no BENCH-END)', $runs)) . " |\n\n";

// GC sizes outside the default list (a small board measures the largest size that fits): one more row each.
$rowsBySection = ROWS;
$known = array_column($rowsBySection['Garbage collector: one full pass, worst case (median / max)'] ?? [], 1);
$extra = [];
foreach ($runs as $r) {
    foreach (array_keys($r['rows']) as $id) {
        if (str_starts_with($id, 'gc.pause_') && !in_array($id, $known, true) && !isset($extra[$id])) {
            $mb = str_replace('_', '.', substr($id, 9, -2));
            $extra[$id] = [["$mb MB live, at the threshold", $id, ['median', 'max'], 'ms2'], ["$mb MB live, threshold raised once", $id, ['raised.median', 'raised.max'], 'ms2']];
        }
    }
}
foreach ($extra as $pair) {
    array_splice($rowsBySection['Garbage collector: one full pass, worst case (median / max)'], 2, 0, $pair);   // after the threshold and empty-buffer rows
}
foreach ($rowsBySection as $section => $rows) {
    $md .= "## $section\n\n" . $head . $sep;
    foreach ($rows as [$label, $id, $field, $how]) {
        $md .= "| $label | " . implode(' | ', array_map(static fn ($r) => cell($r, $id, $field, $how), $runs)) . " |\n";
    }
    $md .= "\n";
}

$md .= "## Warnings printed by the firmware\n\n";
foreach ($runs as $run) {
    $md .= '- **' . strip_tags(str_replace('<br>', ' · ', $run['label'])) . '**: ';
    $md .= $run['warnings'] === [] ? "none\n" : "\n" . implode('', array_map(static fn ($w) => "  - `$w`\n", array_unique($run['warnings'])));
}
$skips = [];
foreach ($runs as $run) {
    foreach ($run['skipped'] as $id => $why) {
        $skips[] = '- ' . strip_tags(str_replace('<br>', ' · ', $run['label'])) . ": `$id`: $why";
    }
}
if ($skips !== []) {
    $md .= "\n## Skipped\n\n" . implode("\n", $skips) . "\n";
}

if (isset($opts['out'])) {
    file_put_contents($opts['out'], $md);
    fwrite(STDERR, "wrote {$opts['out']}\n");
} else {
    echo $md;
}
