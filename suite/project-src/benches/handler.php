<?php
// handler: the time of one realistic listener body, outside the reactor. It is what an IMU listener of the
// examples does per sample: unpack 12 raw bytes, scale six axes, compute the tilt, keep a ring of the last
// 64 samples and, every tenth sample, summarise them as JSON. Its time depends on the interpreter, on the
// allocator and on the external RAM (the ring and the strings live in the heap), so it moves with every knob of
// the platform pages (docs/platforms/); compare it across runs, not against the cpu group.

namespace Bench\Handler;

use function Bench\emit;
use function Bench\now;
use function Bench\stats;

final class Imu
{
    /** @var list<array{0: float, 1: float, 2: float}> */
    private array $ring = [];
    private int $seen = 0;
    public string $last = '';

    public function onSample(string $raw): void
    {
        $v = unpack('s6', $raw);
        $ax = $v[1] / 8192.0;
        $ay = $v[2] / 8192.0;
        $az = $v[3] / 8192.0;
        $gx = $v[4] / 64.0;
        $gy = $v[5] / 64.0;
        $gz = $v[6] / 64.0;
        $tilt = rad2deg(atan2(sqrt($ax * $ax + $ay * $ay), $az));
        $this->ring[] = [$tilt, $ax, $gz];
        if (count($this->ring) > 64) {
            array_shift($this->ring);
        }
        if (++$this->seen % 10 === 0) {
            $tilts = array_column($this->ring, 0);
            $this->last = json_encode([
                'n' => $this->seen,
                'tilt' => round(array_sum($tilts) / count($tilts), 2),
                'max' => round(max($tilts), 2),
                'gyro' => sprintf('%+.1f %+.1f %+.1f', $gx, $gy, $gz),
            ]);
        }
    }
}

function run(array $config): void
{
    [$n, $reps] = $config['mode'] === 'quick' ? [500, 5] : [2000, 15];
    $samples = [];
    for ($i = 0; $i < 64; $i++) {
        $samples[] = pack('s6', 120 + $i, -40, 8100, 3 * $i, -7, 64);
    }
    $imu = new Imu();
    $out = [];
    for ($r = 0; $r <= $reps; $r++) {
        $t0 = now();
        for ($i = 0; $i < $n; $i++) {
            $imu->onSample($samples[$i & 63]);
        }
        $dt = (now() - $t0) / $n / 1000.0;
        if ($r > 0) {
            $out[] = $dt;
        }
    }
    emit('handler.imu_sample', 'us/call', stats($out) + ['calls' => $n], 'unpack + 6 scales + atan2/sqrt + ring of 64 + JSON every 10');
}
