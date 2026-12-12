<?php
// The measuring kit every benchmark uses: the clock, the statistics and the output lines.
// docs/methodology.md explains each choice; keep the two in step.

namespace Bench;

const SUITE_VERSION = '1.0.0';

/** Nanoseconds on the monotonic clock. hrtime(true) is a float on 32-bit PHP (the ESP32 builds). */
function now(): float
{
    return (float) hrtime(true);
}

/** Busy-waits $us microseconds on the PHP task (a listener that is slow on purpose). */
function spin(float $us): void
{
    $end = now() + $us * 1000.0;
    while (now() < $end) {
    }
}

/**
 * The summary of a list of samples: count, min, median, p90, p99, max, mean, standard deviation.
 * Percentiles are nearest-rank on the sorted samples, so every reported value is one that was measured.
 */
function stats(array $samples): array
{
    $n = count($samples);
    if ($n === 0) {
        return ['n' => 0];
    }
    sort($samples);
    $rank = static fn (float $p): float => $samples[max(0, (int) ceil($p * $n) - 1)];
    $mean = array_sum($samples) / $n;
    $var = 0.0;
    foreach ($samples as $s) {
        $var += ($s - $mean) ** 2;
    }
    return [
        'n' => $n,
        'min' => $samples[0],
        'median' => $rank(0.5),
        'p90' => $rank(0.9),
        'p99' => $rank(0.99),
        'max' => $samples[$n - 1],
        'mean' => $mean,
        'stddev' => $n > 1 ? sqrt($var / ($n - 1)) : 0.0,
    ];
}

/** One machine-readable line: tools/report.php reads every line that starts with "BENCH ". */
function emit(string $id, string $unit, array $fields, string $note = ''): void
{
    $row = ['id' => $id, 'unit' => $unit] + array_map(
        static fn ($v) => is_float($v) ? round($v, 3) : $v,
        $fields,
    );
    if ($note !== '') {
        $row['note'] = $note;
    }
    echo 'BENCH ', json_encode($row, JSON_UNESCAPED_SLASHES), "\n";
}

/** A line for the people reading the console; the report ignores it. */
function say(string $text): void
{
    echo '# ', $text, "\n";
}

/** A benchmark that could not run here (a missing extension, not enough memory), recorded as such. */
function skip(string $id, string $why): void
{
    echo 'BENCH ', json_encode(['id' => $id, 'skipped' => $why], JSON_UNESCAPED_SLASHES), "\n";
}

/**
 * Times $body($n) $reps times and returns the nanoseconds per iteration of each run, after subtracting the
 * same loop with nothing in it ($empty($n), timed the same way, its median). The first run of each is a
 * warm-up and is thrown away (it fills the instruction cache and the runtime cache slots of the opcodes).
 *
 * @param callable(int): void $body
 * @param callable(int): void $empty
 * @return list<float>
 */
function per_op(callable $body, callable $empty, int $n, int $reps): array
{
    settle();
    $time = static function (callable $f) use ($n): float {
        $t0 = now();
        $f($n);
        return now() - $t0;
    };
    $time($empty);
    $base = [];
    for ($r = 0; $r < $reps; $r++) {
        $base[] = $time($empty);
    }
    $overhead = stats($base)['median'];
    $time($body);
    $out = [];
    for ($r = 0; $r < $reps; $r++) {
        $out[] = max(0.0, $time($body) - $overhead) / $n;
    }
    return $out;
}

/** The clock itself: its resolution (smallest step it shows) and the cost of reading it. */
function clock_profile(): array
{
    $steps = [];
    for ($i = 0; $i < 200; $i++) {
        $a = now();
        do {
            $b = now();
        } while ($b === $a);
        $steps[] = $b - $a;
    }
    $n = 20000;
    $t0 = now();
    for ($i = 0; $i < $n; $i++) {
        now();
    }
    $cost = (now() - $t0) / $n;
    return ['resolution_ns' => stats($steps)['min'], 'read_ns' => $cost];
}

/** memory_limit in bytes (phpbm sets it from the external RAM left after the engine and the firmware reserve). */
function memory_limit_bytes(): float
{
    $v = trim((string) ini_get('memory_limit'));
    $n = (float) $v;
    return match (strtoupper(substr($v, -1))) {
        'G' => $n * 1073741824,
        'M' => $n * 1048576,
        'K' => $n * 1024,
        default => $n,
    };
}

/**
 * Request memory that can still be had. PHP's allocator takes memory from the system in chunks (256 KB on
 * php-baremetal) and memory_limit counts the chunks, not what is in use: memory_limit - memory_get_usage()
 * overstates it. What can be had is the chunks not yet taken, plus part of the free space inside the taken
 * ones (half: it is split in pieces, and a large block needs one piece).
 */
function headroom(): float
{
    settle();
    $real = memory_get_usage(true);
    return max(0.0, memory_limit_bytes() - $real) + max(0, $real - memory_get_usage()) * 0.5;
}

/** Whether $bytes more of request memory fit, keeping 30 % of the headroom as a margin. */
function fits(float $bytes): bool
{
    return $bytes <= headroom() * 0.7;
}

/** Bytes as KB with one decimal, for the human lines. */
function kb(float $bytes): string
{
    return number_format($bytes / 1024, 1) . ' KB';
}

/**
 * Collects garbage cycles and gives the allocator's caches back. Freed small blocks stay cached for blocks of
 * the same size; memory_get_usage() counts them as free, but a block of another size cannot use them, and on a
 * board where memory_limit is a few chunks that is the difference between running and a fatal error.
 */
function settle(): void
{
    gc_collect_cycles();
    gc_mem_caches();
}
