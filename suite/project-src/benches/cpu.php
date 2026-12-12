<?php
// cpu: what one PHP operation costs on the board, in nanoseconds. Each case is a loop that does the operation
// once per iteration; the same loop with an empty body is timed too and subtracted (Bench\per_op), so the
// figure is the operation, not the loop. Every case keeps its result and returns it, and takes its operands from
// variables, so OPcache's optimizer (the `opcache` variant) has nothing to fold or drop: with and without it, the
// loop does the same work.

namespace Bench\Cpu;

use function Bench\emit;
use function Bench\per_op;
use function Bench\stats;

final class Point
{
    public function __construct(public int $x, public int $y)
    {
    }

    public function sum(int $k): int
    {
        return $this->x + $k;
    }

    public static function twice(int $k): int
    {
        return $k + $k;
    }
}

function add(int $a, int $b): int
{
    return $a + $b;
}

function cases(): array
{
    $packed = range(0, 1023);
    $keys = [];
    for ($i = 0; $i < 256; $i++) {
        $keys[] = 'key' . $i;
    }
    $hash = array_fill_keys($keys, 0);
    $point = new Point(1, 2);
    $closure = static fn (int $k): int => $k + 1;
    $row = ['id' => 7, 'name' => 'sensor', 'value' => 21.5, 'ok' => true];
    $text = 'abcdef';

    return [
        'int_add' => static function (int $n): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = $i + 3;
            }
            return $x;
        },
        'float_mul' => static function (int $n): mixed {
            $f = 1.0;
            for ($i = 0; $i < $n; $i++) {
                $f = $f * 1.000001;
            }
            return $f;
        },
        'string_append' => static function (int $n): mixed {
            $s = '';
            for ($i = 0; $i < $n; $i++) {
                if (($i & 255) === 0) {
                    $s = '';        // at most 256 bytes: a long string needs contiguous memory a small board may lack
                }
                $s .= 'x';
            }
            return $s;
        },
        'array_append' => static function (int $n): mixed {
            $a = [];
            for ($i = 0; $i < $n; $i++) {
                if (($i & 255) === 0) {
                    $a = [];        // at most 256 elements (4 KB): small boards have no larger free block
                }
                $a[] = $i;
            }
            return $a;
        },
        'array_read' => static function (int $n) use ($packed): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = $packed[$i & 1023];
            }
            return $x;
        },
        'hash_write' => static function (int $n) use ($keys, $hash): mixed {
            for ($i = 0; $i < $n; $i++) {
                $hash[$keys[$i & 255]] = $i;
            }
            return $hash;
        },
        'hash_read' => static function (int $n) use ($keys, $hash): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = $hash[$keys[$i & 255]];
            }
            return $x;
        },
        'function_call' => static function (int $n): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = add($i, 2);
            }
            return $x;
        },
        'method_call' => static function (int $n) use ($point): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = $point->sum($i);
            }
            return $x;
        },
        'static_call' => static function (int $n): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = Point::twice($i);
            }
            return $x;
        },
        'closure_call' => static function (int $n) use ($closure): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = $closure($i);
            }
            return $x;
        },
        'internal_call' => static function (int $n) use ($text): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = strlen($text);     // not a literal: OPcache would compute strlen('abcdef') once, at compile time
            }
            return $x;
        },
        'property_write' => static function (int $n) use ($point): mixed {
            for ($i = 0; $i < $n; $i++) {
                $point->y = $i;
            }
            return $point;
        },
        'object_new' => static function (int $n): mixed {
            for ($i = 0; $i < $n; $i++) {
                $p = new Point($i, 2);
            }
            return $p;
        },
        'sprintf' => static function (int $n): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = sprintf('%d:%.2f', $i, 1.5);
            }
            return $x;
        },
        'json_encode' => static function (int $n) use ($row): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = json_encode($row);
            }
            return $x;
        },
        'preg_match' => static function (int $n): mixed {
            for ($i = 0; $i < $n; $i++) {
                $x = preg_match('/^T(\d+)=(-?\d+\.\d+)$/', 'T3=-12.75', $m);
            }
            return $x;
        },
    ];
}

function run(array $config): void
{
    [$n, $reps] = $config['mode'] === 'quick' ? [2000, 5] : [20000, 15];
    $empty = static function (int $n): void {
        for ($i = 0; $i < $n; $i++) {
        }
    };
    // The empty loop on its own: what every other figure has had subtracted.
    $loop = [];
    for ($r = 0; $r < $reps; $r++) {
        $t0 = \Bench\now();
        $empty($n);
        $loop[] = (\Bench\now() - $t0) / $n;
    }
    emit('cpu.loop_iteration', 'ns/op', stats($loop) + ['iterations' => $n]);
    foreach (cases() as $name => $body) {
        emit("cpu.$name", 'ns/op', stats(per_op($body, $empty, $n, $reps)) + ['iterations' => $n]);
    }
}
