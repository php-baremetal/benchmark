<?php
// php-baremetal benchmark suite. Runs the groups of config.php in order and prints one "BENCH {json}" line
// per measurement; copy the console log and give it to tools/report.php. docs/benchmarks.md describes every
// group, docs/methodology.md how the numbers are taken.

require __DIR__ . '/lib/bench.php';
$config = require __DIR__ . '/config.php';
// Compile, before anything runs, the code of the configured groups and only that: compiling takes 64 KB blocks,
// which a small board has while its memory is still in one piece and no longer has once tests have run. On a
// board with 2 MB of PSRAM (PHP under 1 MB) not every group fits in one run: run them in passes, with `groups`
// in config.php (docs/running.md).
$files = [];
foreach ($config['groups'] as $group) {
    $files = array_merge($files, match ($group) {
        'gpio' => ['env', 'gpio'],          // the pin choice is in env
        'events' => ['gc', 'events'],       // the GC phase builds its live data with the gc group's code
        default => [$group],
    });
}
$events = in_array('events', $config['groups'], true) && class_exists(Baremetal\TimerEvent::class);
$files = array_unique($files);
usort($files, static fn ($a, $b) => filesize(__DIR__ . "/benches/$b.php") <=> filesize(__DIR__ . "/benches/$a.php"));
foreach ($files as $file) {       // largest first, while the free memory is in the largest pieces
    if ($file !== 'events' || $events) {     // the event classes extend ext-events' TimerEvent
        require_once __DIR__ . "/benches/$file.php";
    }
}

for ($i = (int) $config['start_delay_s']; $i > 0; $i--) {
    Bench\say("starting in $i s");
    function_exists('sys_delay') ? sys_delay(1000) : Bench\spin(1e6);
}
echo 'BENCH-BEGIN ', json_encode(['suite' => Bench\SUITE_VERSION, 'mode' => $config['mode']]), "\n";
$started = Bench\now();
foreach ($config['groups'] as $group) {
    if ($group === 'events') {
        continue;                     // after the others, from the reactor
    }
    Bench\say("group $group");
    $t0 = Bench\now();
    match ($group) {
        'env' => Bench\Env\run($config),
        'memory' => Bench\Memory\run($config),
        'cpu' => Bench\Cpu\run($config),
        'gpio' => Bench\Gpio\run($config),
        'ram' => Bench\Ram\run($config),
        'handler' => Bench\Handler\run($config),
        'gc' => Bench\Gc\run($config),
        default => Bench\skip($group, 'unknown group'),
    };
    Bench\settle();
    Bench\say(sprintf('group %s took %.1f s; memory left %s', $group, (Bench\now() - $t0) / 1e9, Bench\kb(Bench\headroom())));
}
Bench\say(sprintf('synchronous groups took %.1f s', (Bench\now() - $started) / 1e9));

if ($events) {
    Bench\Events\setup($config);      // registers the listeners; the reactor runs the phases
} else {
    if (in_array('events', $config['groups'], true)) {
        Bench\skip('events', 'ext-events is not in the firmware');
    }
    echo "BENCH-END\n";
}
