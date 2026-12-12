<?php
// Compile fixture "large": the medium fixture plus a state machine and a small command protocol.
namespace Fixture;

interface Sensor
{
    public function read(): array;
}

final class RingBuffer
{
    private array $items = [];
    private int $head = 0;

    public function __construct(private readonly int $size)
    {
    }

    public function push(mixed $value): void
    {
        $this->items[$this->head] = $value;
        $this->head = ($this->head + 1) % $this->size;
    }

    public function all(): array
    {
        $out = [];
        for ($i = 0; $i < $this->size; $i++) {
            $k = ($this->head + $i) % $this->size;
            if (array_key_exists($k, $this->items)) {
                $out[] = $this->items[$k];
            }
        }
        return $out;
    }

    public function average(): ?float
    {
        $all = $this->all();
        return $all === [] ? null : array_sum($all) / count($all);
    }
}

final class Thermometer implements Sensor
{
    private RingBuffer $history;

    public function __construct(private readonly int $pin, int $depth = 16)
    {
        $this->history = new RingBuffer($depth);
    }

    public function read(): array
    {
        $raw = $this->sample();
        $celsius = ($raw / 4095) * 165 - 40;
        $this->history->push($celsius);
        return ['pin' => $this->pin, 'celsius' => round($celsius, 2), 'avg' => $this->history->average()];
    }

    private function sample(): int
    {
        return random_int(0, 4095);
    }
}

function format_reading(array $r): string
{
    return match (true) {
        $r['celsius'] > 50 => sprintf('HOT %.1f', $r['celsius']),
        $r['celsius'] < 0 => sprintf('COLD %.1f', $r['celsius']),
        default => sprintf('%.1f', $r['celsius']),
    };
}

enum State: string
{
    case Idle = 'idle';
    case Sampling = 'sampling';
    case Alarm = 'alarm';
    case Fault = 'fault';

    public function canGoTo(self $next): bool
    {
        return match ($this) {
            self::Idle => in_array($next, [self::Sampling, self::Fault], true),
            self::Sampling => $next !== self::Sampling,
            self::Alarm => in_array($next, [self::Idle, self::Fault], true),
            self::Fault => $next === self::Idle,
        };
    }
}

final class Controller
{
    private State $state = State::Idle;
    private array $log = [];
    private int $alarms = 0;

    public function __construct(private readonly Sensor $sensor, private readonly float $limit = 45.0)
    {
    }

    public function state(): State
    {
        return $this->state;
    }

    public function tick(): void
    {
        if ($this->state === State::Fault || $this->state === State::Idle) {
            return;
        }
        try {
            $r = $this->sensor->read();
        } catch (\Throwable $e) {
            $this->go(State::Fault, $e->getMessage());
            return;
        }
        if ($r['celsius'] > $this->limit) {
            $this->alarms++;
            $this->go(State::Alarm, format_reading($r));
        } elseif ($this->state === State::Alarm) {
            $this->go(State::Idle, 'back below the limit');
        }
    }

    public function command(string $json): string
    {
        $cmd = json_decode($json, true);
        if (!is_array($cmd) || !isset($cmd['op'])) {
            return json_encode(['ok' => false, 'error' => 'bad command']);
        }
        return json_encode(match ($cmd['op']) {
            'start' => ['ok' => $this->go(State::Sampling, 'command')],
            'stop' => ['ok' => $this->go(State::Idle, 'command')],
            'status' => ['ok' => true, 'state' => $this->state->value, 'alarms' => $this->alarms],
            'log' => ['ok' => true, 'log' => array_slice($this->log, -($cmd['n'] ?? 10))],
            'reset' => ['ok' => $this->reset()],
            default => ['ok' => false, 'error' => 'unknown op ' . $cmd['op']],
        });
    }

    private function go(State $next, string $why): bool
    {
        if (!$this->state->canGoTo($next)) {
            return false;
        }
        $this->log[] = sprintf('%s -> %s (%s)', $this->state->value, $next->value, $why);
        if (count($this->log) > 64) {
            array_shift($this->log);
        }
        $this->state = $next;
        return true;
    }

    private function reset(): bool
    {
        $this->alarms = 0;
        $this->log = [];
        $this->state = State::Idle;
        return true;
    }
}

function parse_line(string $line): ?array
{
    if (!preg_match('/^(?<key>[A-Z]+)(?<idx>\d+)=(?<val>-?\d+(?:\.\d+)?)$/', trim($line), $m)) {
        return null;
    }
    return ['key' => $m['key'], 'index' => (int) $m['idx'], 'value' => (float) $m['val']];
}
