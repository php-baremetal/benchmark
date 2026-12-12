<?php
// Compile fixture "medium": a small driver-shaped class with a ring buffer and a few helpers.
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
