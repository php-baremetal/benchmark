<?php
// Saves the suite's console output to a file, from now until the BENCH-END line (or a time limit).
//
//   php tools/capture.php /dev/ttyACM0 results/raw/s3-octal-80.log [--baud=115200] [--timeout=1800]
//
// Linux and macOS (it sets the port up with stty). Start it, then press the board's RESET button: the suite
// waits start_delay_s seconds after boot (config.php) so nothing is missed. On Windows, or if you prefer, run
// `phpbm monitor` and save its output by hand: tools/report.php reads that the same way.

declare(strict_types=1);

$opts = getopt('', ['baud:', 'timeout:'], $rest);
[$port, $out] = array_slice($argv, $rest) + [null, null];
if ($port === null || $out === null) {
    fwrite(STDERR, "usage: php tools/capture.php PORT OUTPUT.log [--baud=115200] [--timeout=1800]\n");
    exit(2);
}
$baud = (int) ($opts['baud'] ?? 115200);
$timeout = (int) ($opts['timeout'] ?? 1800);

// Boards on the chip's native USB (ESP32-S3, ESP32-P4) disappear from the computer on every reset and come back,
// often under another name (/dev/ttyACM0 -> /dev/ttyACM1 while the old one is still held open). The port is
// therefore reopened whenever it goes away, and when it does not come back under the same name, the first port
// of the same family (/dev/ttyACM*, /dev/ttyUSB*, /dev/cu.usbmodem*) is taken.
function find_port(string $port): ?string
{
    if (file_exists($port)) {
        return $port;
    }
    $family = preg_replace('/\d+$/', '', $port) . '*';
    return glob($family)[0] ?? null;
}

/** @return resource|null the port, set up raw at $baud */
function open_port(string $port, int $baud)
{
    $flag = PHP_OS_FAMILY === 'Darwin' ? '-f' : '-F';
    exec(sprintf('stty %s %s %d raw -echo -hupcl 2>&1', $flag, escapeshellarg($port), $baud), $o, $rc);
    if ($rc !== 0) {
        return null;
    }
    $in = @fopen($port, 'rb');
    if ($in === false) {
        return null;
    }
    stream_set_blocking($in, false);
    return $in;
}

$log = fopen($out, 'wb');
if ($log === false) {
    fwrite(STDERR, "cannot open $out\n");
    exit(1);
}
fwrite(STDERR, "capturing $port into $out; press RESET on the board\n");
$end = time() + $timeout;
$buf = '';
$in = null;
$current = null;
while (time() < $end) {
    if ($in === null) {
        $current = find_port($port);
        $in = $current === null ? null : open_port($current, $baud);
        if ($in === null) {
            usleep(200000);
            continue;
        }
        fwrite(STDERR, "(reading $current)\n");
    }
    $r = [$in];
    $w = $e = null;
    if (@stream_select($r, $w, $e, 1) < 1) {
        if (!file_exists($current)) {      // gone while idle
            fclose($in);
            $in = null;
        }
        continue;
    }
    $chunk = @fread($in, 4096);
    if ($chunk === false || $chunk === '') {
        // Readable but empty: the device went away (a reset on native USB). Reopen it.
        fclose($in);
        $in = null;
        usleep(200000);
        continue;
    }
    fwrite($log, $chunk);
    fflush($log);
    $buf .= $chunk;
    while (($nl = strpos($buf, "\n")) !== false) {
        $line = rtrim(substr($buf, 0, $nl), "\r");
        $buf = substr($buf, $nl + 1);
        if (str_starts_with($line, '# ') || str_starts_with($line, 'BENCH-') || str_contains($line, 'Warning')) {
            fwrite(STDERR, $line . "\n");
        }
        if ($line === 'BENCH-END') {
            fwrite(STDERR, "done: $out\n");
            exit(0);
        }
        if (str_starts_with($line, '--- stopped')) {      // phpbm: the program ended without BENCH-END
            fwrite(STDERR, "the firmware stopped before BENCH-END ($line); the log is incomplete: $out\n");
            exit(1);
        }
    }
}
fwrite(STDERR, "time limit reached without BENCH-END; the log is incomplete\n");
exit(1);
