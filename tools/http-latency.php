<?php
// Measures the board's HTTP answer time from your computer while the suite runs its event phases (the board
// answers GET /ping with the name of the current phase). Run it as soon as the board prints BENCH-HTTP.
//
//   php tools/http-latency.php http://192.168.1.50/ping [--rate=5] [--seconds=120] [--out=results/raw/x-http.log]
//
// One request at a time, $rate per second, each on a new connection. The time is the whole round trip (connection
// and network included), so compare the phases with each other, not with the in-board latencies: the network
// part is the same in every phase.

declare(strict_types=1);

// Options before or after the URL (getopt() stops at the first argument that is not an option).
$opts = [];
$url = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(rate|seconds|out)=(.*)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif ($url === null && !str_starts_with($arg, '--')) {
        $url = $arg;
    } else {
        fwrite(STDERR, "unknown argument: $arg\n");
        exit(2);
    }
}
if ($url === null) {
    fwrite(STDERR, "usage: php tools/http-latency.php URL [--rate=5] [--seconds=120] [--out=FILE]\n");
    exit(2);
}
$rate = max(0.1, (float) ($opts['rate'] ?? 5));
$seconds = (int) ($opts['seconds'] ?? 120);

/**
 * One GET on a new connection, read up to Content-Length: PHP's http:// wrapper speaks HTTP/1.0 and waits for
 * the server to close the connection, which a server that keeps it open after its answer never does.
 *
 * @return array{int, string|false} the status (0 when there was no answer) and the body
 */
function get(string $url): array
{
    $u = parse_url($url);
    $host = $u['host'] ?? '';
    $sock = @stream_socket_client('tcp://' . $host . ':' . ($u['port'] ?? 80), $errno, $error, 10);
    if ($sock === false) {
        return [0, false];
    }
    stream_set_timeout($sock, 10);
    fwrite($sock, 'GET ' . ($u['path'] ?? '/') . (isset($u['query']) ? "?{$u['query']}" : '') . " HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
    $status = 0;
    $length = null;
    while (($line = fgets($sock)) !== false && ($line = rtrim($line, "\r\n")) !== '') {
        if ($status === 0 && preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($line, 'content-length:') === 0) {
            $length = (int) trim(substr($line, 15));
        }
    }
    $body = '';
    while (!feof($sock) && ($length === null || strlen($body) < $length)) {
        $chunk = fread($sock, $length === null ? 8192 : $length - strlen($body));
        if ($chunk === false || ($chunk === '' && stream_get_meta_data($sock)['timed_out'])) {
            break;
        }
        $body .= $chunk;
    }
    fclose($sock);
    return [$status, $status === 0 ? false : $body];
}

$byPhase = [];
$errors = 0;
$end = microtime(true) + $seconds;
while (microtime(true) < $end) {
    $t0 = hrtime(true);
    [$status, $body] = get($url);
    $ms = (hrtime(true) - $t0) / 1e6;
    if ($body === false || $status !== 200) {
        $errors++;
        $byPhase['(error ' . $status . ')'][] = $ms;
    } else {
        $phase = json_decode($body, true)['phase'] ?? '?';
        $byPhase[$phase][] = $ms;
        if ($phase === 'done') {
            break;
        }
    }
    $sleep = 1 / $rate - $ms / 1000;
    if ($sleep > 0) {
        usleep((int) ($sleep * 1e6));
    }
}

$lines = [];
foreach ($byPhase as $phase => $samples) {
    sort($samples);
    $n = count($samples);
    $p = static fn (float $q) => $samples[max(0, (int) ceil($q * $n) - 1)];
    $row = ['id' => "http.$phase", 'unit' => 'ms', 'n' => $n, 'min' => $samples[0], 'median' => $p(0.5), 'p90' => $p(0.9), 'p99' => $p(0.99), 'max' => $samples[$n - 1]];
    $row = array_map(static fn ($v) => is_float($v) ? round($v, 2) : $v, $row);
    $lines[] = 'BENCH ' . json_encode($row);
    printf("%-14s n=%4d  median %7.1f ms  p99 %7.1f ms  max %7.1f ms\n", $phase, $n, $row['median'], $row['p99'], $row['max']);
}
if (isset($opts['out'])) {
    file_put_contents($opts['out'], implode("\n", $lines) . "\n");
}
exit($errors > 0 ? 1 : 0);
