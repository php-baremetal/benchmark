<?php
// gc: how long the cycle collector stops the PHP task, worst case, with a given amount of live data.
//
// PHP's collector does not scan the heap: it walks the objects and arrays reachable from its "possible roots"
// (values whose refcount went down but not to zero). It runs by itself when the buffer reaches a threshold:
// 4 001 roots at start on php-baremetal (the SDKs lower PHP's 10 001 to keep the buffer small), raised by
// 10 000 each time a run frees fewer than 100 values, and lowered again when runs free more. The threshold is
// read from gc_status(), not assumed. A pass costs the size of the graph its roots reach, so the bad case is a
// buffer of roots that all sit in one big connected structure: the collector walks all of it. That is what this
// group builds, for several sizes of live data, and times with hrtime() around gc_collect_cycles() (the same
// call the event-driven reactor makes every 256 events) and around the automatic collection that runs inside
// ordinary code.

namespace Bench\Gc;

use function Bench\emit;
use function Bench\fits;
use function Bench\now;
use function Bench\say;
use function Bench\skip;
use function Bench\stats;

final class Node
{
    public ?Node $parent = null;
    /** @var list<Node> */
    public array $children = [];
    public int $id = 0;
    public float $value = 0.0;
}

/**
 * Builds a tree of about $bytes of live objects. Every node points back to its parent, so the whole tree is
 * one strongly connected graph (each node is in a cycle with its parent): a root anywhere reaches all of it.
 *
 * @return array{0: Node, 1: list<Node>, 2: int} the root, every node, the bytes they take
 */
function build(float $bytes): array
{
    $before = memory_get_usage();
    $root = new Node();
    $all = [$root];
    $level = [$root];
    $id = 1;
    while (memory_get_usage() - $before < $bytes) {
        $next = [];
        foreach ($level as $p) {
            for ($k = 0; $k < 4 && memory_get_usage() - $before < $bytes; $k++) {
                $n = new Node();
                $n->id = $id++;
                $n->value = $id * 0.5;
                $n->parent = $p;
                $p->children[] = $n;
                $all[] = $n;
                $next[] = $n;
            }
        }
        $level = $next;
    }
    return [$root, $all, memory_get_usage() - $before];
}

/** Puts up to $count possible roots in the collector's buffer, all inside the live graph. */
function touch(array $all, int $count): void
{
    $step = max(1, intdiv(count($all), $count));
    for ($i = 0, $k = 0; $i < count($all) && $k < $count; $i += $step, $k++) {
        $tmp = $all[$i];   // refcount up ...
        unset($tmp);       // ... and down again, not to zero: a possible root
    }
}

/** Fills the buffer with up to $count roots inside the graph and times one gc_collect_cycles(), $reps times. */
function explicit_passes(array $all, int $count, int $reps): array
{
    $pause = [];
    $roots = 0;
    gc_disable();       // no automatic run while the buffer fills; gc_collect_cycles() still works
    for ($r = 0; $r < $reps; $r++) {
        touch($all, $count);
        $roots = gc_status()['roots'];
        $t0 = now();
        gc_collect_cycles();
        $pause[] = (now() - $t0) / 1000.0;
    }
    gc_enable();
    return [$pause, $roots];
}

function run(array $config): void
{
    $reps = $config['mode'] === 'quick' ? 2 : 7;
    // The automatic threshold as the firmware has it now (4 001 unless a run of an earlier group raised it).
    $threshold = gc_status()['threshold'];
    $step = 10000;      // GC_THRESHOLD_STEP: one adaptive raise

    // Nothing to collect: what the reactor's periodic gc_collect_cycles() costs on an idle program.
    gc_collect_cycles();
    $idle = [];
    for ($r = 0; $r < 50; $r++) {
        $t0 = now();
        gc_collect_cycles();
        $idle[] = (now() - $t0) / 1000.0;
    }
    emit('gc.empty_pass', 'us', stats($idle) + ['threshold' => $threshold]);

    // On a board where none of the sizes fits (2 MB of PSRAM leave PHP under 1 MB), the largest size that does,
    // in 0.01 MB steps, so that the board still answers the question.
    $sizes = $config['gc_live_mb'];
    if (array_filter($sizes, static fn ($mb) => fits($mb * 1048576.0 * 1.4)) === []) {
        $small = floor(\Bench\headroom() * 0.7 / 1.4 / 1048576 * 100) / 100;
        if ($small >= 0.01) {
            $sizes[] = $small;
        }
    }
    foreach ($sizes as $mb) {
        $id = sprintf('gc.pause_%smb', str_replace('.', '_', (string) $mb));
        $bytes = $mb * 1048576.0;
        // The tree, the list of its nodes (about a quarter more) and the collector's own buffers.
        if (!fits($bytes * 1.4)) {
            skip($id, sprintf('%s MB of live data does not fit in memory_limit', $mb));
            continue;
        }
        [$root, $all, $live] = build($bytes);
        $nodes = count($all);

        // Explicit passes. With the buffer just below the threshold: the longest pass the collector makes in
        // a normal program, by itself or from the reactor, since it never lets the buffer grow past it. With
        // one adaptive raise more: what a program that keeps live data and frees little ends up with. A tree
        // with fewer nodes than roots asked for gives one root per node.
        [$pause, $roots] = explicit_passes($all, $threshold - 1, $reps);
        [$pauseRaised, $rootsRaised] = explicit_passes($all, $threshold - 1 + $step, $reps);

        // Automatic collection: ordinary code that makes garbage cycles and touches live objects, timed one
        // iteration at a time. The slowest iterations are the ones the collector ran in. The collector runs
        // when the garbage reaches the threshold, so a threshold's worth of garbage cycles (about 150 bytes
        // each on 32-bit builds) must fit first; on the smallest boards it does not, and this part is left out.
        $auto = fits(gc_status()['threshold'] * 150.0);
        $s0 = gc_status();
        $worst = [0.0, 0.0, 0.0];   // the three slowest iterations (keeping every sample would cost memory)
        $total = 0.0;
        $count = count($all);
        $loops = !$auto ? 0 : ($config['mode'] === 'quick' ? 10000 : 40000);
        for ($i = 0; $i < $loops; $i++) {
            $t0 = now();
            $g = new Node();          // garbage cycle: collectable only by the GC
            $g->parent = $g;
            unset($g);
            $tmp = $all[($i * 7919) % $count];
            unset($tmp);
            $dt = (now() - $t0) / 1000.0;
            $total += $dt;
            if ($dt > $worst[2]) {
                $worst[2] = $dt;
                rsort($worst);
            }
        }
        $s1 = gc_status();

        $autoFields = !$auto ? ['auto' => 'skipped: a threshold of garbage cycles does not fit in memory_limit'] : [
            'auto_runs' => $s1['runs'] - $s0['runs'],
            'auto_collected' => $s1['collected'] - $s0['collected'],
            'auto_worst_us' => $worst,
            'auto_mean_iteration_us' => $total / $loops,
            'auto_collector_s' => $s1['collector_time'] - $s0['collector_time'],
            // PHP raises the automatic threshold (4 001 roots at start on php-baremetal) by 10 000 when a run
            // frees little: more roots per run, so fewer and longer automatic pauses.
            'auto_threshold' => [$s0['threshold'], $s1['threshold']],
        ];
        emit($id, 'us', stats($pause) + [
            'live_bytes' => $live,
            'nodes' => $nodes,
            'roots' => $roots,
            'threshold' => $threshold,
            'raised' => stats($pauseRaised) + ['roots' => $rootsRaised],
        ] + $autoFields);
        say(sprintf(
            'GC with %.2f MB live (%d nodes): worst pass %.1f ms at %d roots, %.1f ms at %d roots',
            $live / 1048576,
            $nodes,
            max($pause) / 1000,
            $roots,
            max($pauseRaised) / 1000,
            $rootsRaised,
        ));
        unset($root, $all);
        gc_collect_cycles();
    }
}
