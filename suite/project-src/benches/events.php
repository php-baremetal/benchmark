<?php
// events: the event-driven runtime under load, measured from inside the listeners. Runs after the top-level
// script has returned, in phases driven by a timer:
//
//   latency_idle   a 20 Hz timer alone: how late its listener starts (now - $e->time) and how far each period
//                  is from 50 ms. The floor every other phase is compared with.
//   latency_gc     the same 20 Hz timer while a churn timer (every 2 ms) makes garbage cycles next to
//                  event_live_mb MB of live data: the automatic GC runs inside the churn listener and the
//                  reactor's every-256-events GC between events; both delay the timer. With ext-web the
//                  board also answers GET /ping here (tools/http-latency.php measures it).
//   throughput     a 0.1 ms timer that never coalesces and an empty listener: how many events per second the
//                  reactor delivers, and what is dropped when the source is faster.
//   drops          a 5 ms timer whose listener takes 20 ms, without and then with coalescing: the 64 small
//                  slots fill up, and the drops (or the coalesced ticks) appear in Events::stats() and as one
//                  warning per class.
//
// Each phase uses its own event classes, so the per-class counters of Events::stats() belong to one phase.

namespace Bench\Events;

use Baremetal\Events;
use Baremetal\TimerEvent;

use function Bench\emit;
use function Bench\now;
use function Bench\say;
use function Bench\skip;
use function Bench\spin;
use function Bench\stats;

final class TickIdle extends TimerEvent {}
final class TickGc extends TimerEvent {}
final class Churn extends TimerEvent {}
final class Flood extends TimerEvent {}
final class Slow extends TimerEvent {}
final class SlowCoalesced extends TimerEvent {}

const TICK_MS = 50.0;

final class State
{
    public string $phase = 'starting';
    public float $phaseStart = 0.0;
    /** @var array<string, \Baremetal\Timer> */
    public array $timers = [];
    /** @var list<float> */
    public array $latency = [];
    /** @var list<float> */
    public array $period = [];
    public float $prev = 0.0;
    public array $churnWorst = [0.0, 0.0, 0.0];
    public int $churnCalls = 0;
    public int $flood = 0;
    public array $gc0 = [];
    public int $http = 0;
    /** @var list<\Bench\Gc\Node> */
    public array $live = [];
    public array $order = [];
    public float $phaseSeconds = 0.0;
    public float $liveMb = 0.0;
    public bool $secondHalf = false;
    /** Garbage roots at which the churn listener collects by itself; 0: it leaves it to the automatic threshold. */
    public int $collectAt = 0;
    /** How many times it did: 0 means every collection in the phase was automatic. */
    public int $ownCollects = 0;
}

function tick(State $s, TimerEvent $e): void
{
    $t = now();
    $s->latency[] = ($t - $e->time) / 1000.0;
    if ($s->prev > 0.0) {
        $s->period[] = ($t - $s->prev) / 1000.0 - TICK_MS * 1000.0;
    }
    $s->prev = $t;
    check($s);
}

/**
 * Moves to the next phase when this one has run its time. Called by the listeners of the running phase, not by
 * a timer of its own: in the throughput and drops phases every small slot is taken most of the time, and a
 * phase timer's event would be dropped like any other.
 */
function check(State $s): void
{
    if ($s->phase === 'done') {
        return;                                // events still queued when the last phase ended
    }
    $elapsed = (now() - $s->phaseStart) / 1e9;
    if ($s->phase === 'drops' && !$s->secondHalf && $elapsed >= $s->phaseSeconds / 2) {
        $s->secondHalf = true;                 // second half: the same load, coalescing
        $s->timers['slow']->stop();
        $s->timers['slowc']->start();
    }
    if ($elapsed < $s->phaseSeconds) {
        return;
    }
    finish($s);
    begin($s, $s->order[array_search($s->phase, $s->order, true) + 1] ?? 'done');
}

function class_counters(string $class): array
{
    return Events::stats()['classes'][$class] ?? [];
}

function finish(State $s): void
{
    $elapsed = (now() - $s->phaseStart) / 1e9;
    switch ($s->phase) {
        case 'latency_idle':
        case 'latency_gc':
            $s->timers[$s->phase === 'latency_idle' ? 'idle' : 'gc']->stop();
            $class = $s->phase === 'latency_idle' ? TickIdle::class : TickGc::class;
            $extra = [];
            if ($s->phase === 'latency_gc') {
                $s->timers['churn']->stop();
                $g = gc_status();
                $extra = [
                    'live_mb' => $s->liveMb,
                    'collect_at_roots' => $s->collectAt ?: null,
                    'own_collections' => $s->ownCollects,
                    'churn_calls' => $s->churnCalls,
                    'churn_worst_us' => $s->churnWorst,
                    'gc_runs' => $g['runs'] - $s->gc0['runs'],
                    'gc_collector_s' => $g['collector_time'] - $s->gc0['collector_time'],
                    'http_requests' => $s->http,
                ];
                $s->live = [];          // before the statistics, which copy the samples
                \Bench\settle();
            }
            $fields = stats($s->latency) + [
                'period_error_us' => stats($s->period),
                'counters' => class_counters($class),
            ] + $extra;
            emit("events.{$s->phase}", 'us', $fields, 'latency = listener start - $e->time; period_error = period - 50 ms');
            break;
        case 'throughput':
            $s->timers['flood']->stop();
            emit('events.throughput', 'events/s', [
                'delivered_per_s' => $s->flood / $elapsed,
                'seconds' => $elapsed,
                'counters' => class_counters(Flood::class),
            ], 'every(0.1 ms, coalesce: false) with an empty listener');
            break;
        case 'drops':
            $s->timers['slow']->stop();
            $s->timers['slowc']->stop();
            emit('events.drops', 'events', [
                'no_coalesce' => class_counters(Slow::class),
                'coalesce' => class_counters(SlowCoalesced::class),
                'pools' => Events::stats()['pools'],
            ], 'every(5 ms) with a 20 ms listener; half the phase without coalescing, half with');
            break;
    }
    $s->latency = $s->period = [];
    $s->prev = 0.0;
}

/** What one garbage cycle of the churn listener holds until it is collected, measured on 200 of them. */
function garbage_cycle_bytes(): float
{
    $wasOn = gc_enabled();
    gc_disable();
    $m0 = memory_get_usage();
    for ($i = 0; $i < 200; $i++) {
        $g = new \Bench\Gc\Node();
        $g->parent = $g;
        unset($g);
    }
    $bytes = max(32.0, (memory_get_usage() - $m0) / 200 * 1.25);   // 25% for the allocator's slack
    gc_collect_cycles();
    if ($wasOn) {
        gc_enable();
    }
    return $bytes;
}

function begin(State $s, string $phase): void
{
    $s->phase = $phase;
    $s->phaseStart = now();
    say("events phase: $phase");
    switch ($phase) {
        case 'latency_idle':
            $s->timers['idle']->start();
            break;
        case 'latency_gc':
            [, $all, $live] = \Bench\Gc\build($s->liveMb * 1048576.0);
            $s->live = $all;
            $s->liveMb = round($live / 1048576, 2);
            $s->gc0 = gc_status();
            // The garbage cycles wait in memory until the automatic threshold: where that much garbage does
            // not fit, the listener collects earlier, by itself.
            // The threshold may start raised (the gc group leaves it at 14 001): the cap only has to hold until
            // the first automatic run brings it back down. A board with less than 1 MB to spare gets a tighter
            // cap, since its free memory is in small pieces.
            $free = \Bench\headroom();
            $cap = (int) ($free * ($free >= 1048576 ? 0.6 : 0.12) / garbage_cycle_bytes());
            $s->collectAt = $cap < $s->gc0['threshold'] ? $cap : 0;
            if ($s->collectAt > 0) {
                say(sprintf('churn collects by itself at %d roots if the automatic collector has not run by then (threshold %d, %.0f bytes per garbage cycle)', $s->collectAt, $s->gc0['threshold'], garbage_cycle_bytes()));
            }
            $s->timers['churn']->start();
            $s->timers['gc']->start();
            break;
        case 'throughput':
            $s->timers['flood']->start();
            break;
        case 'drops':
            $s->timers['slow']->start();
            break;
        case 'done':
            foreach ($s->timers as $t) {
                $t->stop();
            }
            emit('events.stats', 'counters', Events::stats());
            echo "BENCH-END\n";
            say('done: copy the console log and run tools/report.php on it');
            break;
    }
}

function setup(array $config): void
{
    if (!class_exists(Events::class) || !function_exists('every')) {
        skip('events', 'ext-events is not in the firmware (or the runtime is not event-driven)');
        echo "BENCH-END\n";
        return;
    }
    $s = new State();
    $s->phaseSeconds = $config['mode'] === 'quick' ? 5.0 : (float) $config['event_phase_s'];
    $s->liveMb = (float) $config['event_live_mb'];
    if (!\Bench\fits($s->liveMb * 1048576 * 1.4)) {
        $s->liveMb = floor(\Bench\headroom() * 0.25 / 1048576 * 100) / 100;   // 0.01 MB steps; 0 on the smallest boards
        say("event_live_mb lowered to {$s->liveMb} MB to fit memory_limit");
    }
    $s->order = ['latency_idle', 'latency_gc', 'throughput', 'drops', 'done'];

    Events::listen(TickIdle::class, static fn (TickIdle $e) => tick($s, $e));
    Events::listen(TickGc::class, static fn (TickGc $e) => tick($s, $e));
    Events::listen(Churn::class, static function (Churn $e) use ($s): void {
        // A tick already queued when latency_gc ended arrives after the live data is gone: nothing to do.
        $n = count($s->live);
        if ($s->phase !== 'latency_gc' || $n === 0) {
            return;
        }
        $t0 = now();
        for ($i = 0; $i < 100; $i++) {
            $g = new \Bench\Gc\Node();    // a garbage cycle
            $g->parent = $g;
            unset($g);
            $tmp = $s->live[($s->churnCalls * 101 + $i * 7919) % $n];   // a possible root in the live data
            unset($tmp);
        }
        if ($s->collectAt > 0 && gc_status()['roots'] >= $s->collectAt) {
            gc_collect_cycles();
            $s->ownCollects++;
        }
        $s->churnCalls++;
        $dt = (now() - $t0) / 1000.0;
        if ($dt > $s->churnWorst[2]) {
            $s->churnWorst[2] = $dt;
            rsort($s->churnWorst);
        }
    });
    Events::listen(Flood::class, static function (Flood $e) use ($s): void {
        $s->flood++;
        check($s);
    });
    Events::listen(Slow::class, static function (Slow $e) use ($s): void {
        spin(20000);
        check($s);
    });
    Events::listen(SlowCoalesced::class, static function (SlowCoalesced $e) use ($s): void {
        spin(20000);
        check($s);
    });
    // HTTP: over Wi-Fi (ext-wifi and an SSID in config.php) or over the board's wired network (the `network`
    // option, which brings it up with DHCP before PHP starts). serve_http() throws when there is no interface.
    $wifi = $config['wifi_ssid'] !== '';
    if (function_exists('serve_http') && (!$wifi || function_exists('wifi_connect'))) {
        Events::listen(\Baremetal\Http\Request::class, static function (\Baremetal\Http\Request $r) use ($s): \Baremetal\Http\Response {
            $s->http++;
            return \Baremetal\Http\Response::json(['phase' => $s->phase, 't' => now()]);
        });
        try {
            if (($wifi ? wifi_connect($config['wifi_ssid'], $config['wifi_password'] ?: null) : true) && serve_http(80)) {
                // The wired network has no PHP function for its address: phpbm prints it when it starts.
                $ip = $wifi && function_exists('wifi_ip') ? wifi_ip() : 'see-the-phpbm-network-line';
                echo 'BENCH-HTTP ', $ip, "\n";
                say("run: php tools/http-latency.php http://$ip/ping");
            } else {
                skip('events.http', 'cannot connect to Wi-Fi or start the HTTP server');
            }
        } catch (\Throwable $e) {
            skip('events.http', 'no network: ' . $e->getMessage());
        }
    }

    // Every source exists from the start (the table of 32 is filled once) and is switched on by its phase.
    $s->timers['idle'] = every(TICK_MS, TickIdle::class, coalesce: false);
    $s->timers['gc'] = every(TICK_MS, TickGc::class, coalesce: false);
    $s->timers['churn'] = every(2, Churn::class);
    $s->timers['flood'] = every(0.1, Flood::class, coalesce: false);
    $s->timers['slow'] = every(5, Slow::class, coalesce: false);
    $s->timers['slowc'] = every(5, SlowCoalesced::class, coalesce: true);
    foreach ($s->timers as $t) {
        $t->stop();
    }
    begin($s, 'latency_idle');
}
