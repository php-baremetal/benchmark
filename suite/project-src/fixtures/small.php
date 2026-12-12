<?php
// Compile fixture "small": a function and a tiny class. Only compiled, never called.
namespace Fixture;

function celsius_to_fahrenheit(float $c): float
{
    return $c * 9 / 5 + 32;
}

final class Reading
{
    public function __construct(public readonly string $sensor, public readonly float $value)
    {
    }

    public function label(): string
    {
        return sprintf('%s=%.2f', $this->sensor, $this->value);
    }
}
