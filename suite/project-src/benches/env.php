<?php
// env: what this run is. Every result is only as good as the description of the machine that produced it,
// so the firmware reports its own configuration instead of trusting the label in config.php.

namespace Bench\Env;

use function Bench\clock_profile;
use function Bench\emit;
use function Bench\say;

function run(array $config): void
{
    $env = [
        'label' => $config['label'],
        'mode' => $config['mode'],
        'suite' => \Bench\SUITE_VERSION,
        'php' => PHP_VERSION,
        'int_size' => PHP_INT_SIZE,
        'memory_limit' => ini_get('memory_limit'),
        'extensions' => implode(',', get_loaded_extensions()),
    ];
    if (function_exists('sys_available')) {
        $env += [
            'chip' => sys_chip_model(),
            'cpu_mhz' => sys_cpu_freq_mhz(),
            'sdk_os' => sys_idf_version(),
            'xram_size' => sys_psram_size(),
            'internal_heap_size' => sys_heap_size(),
        ];
    }
    if (function_exists('bench_native_info')) {
        // From the platform layer: the platform name and the build's own configuration (memory type, mode and
        // clock, flash, compiler optimisation, caches, the core the PHP task runs on, ...).
        $env += bench_native_info();
    }
    // How the engine dispatches opcodes: call (a C function call per opcode) or hybrid (computed goto).
    if (defined('ZEND_VM_KIND')) {
        $env['vm_kind'] = strtolower(str_replace('ZEND_VM_KIND_', '', constant('ZEND_VM_KIND')));
    }
    // OPcache (without JIT on these chips): whether the suite's own code went through its optimizer.
    $on = function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false);
    $env['opcache'] = $on ? 'on' : 'off';
    if (defined('Baremetal\Board\Pin::LED_BUILTIN')) {
        $env['board_led'] = constant('Baremetal\Board\Pin::LED_BUILTIN');
    }
    $env += clock_profile();
    emit('env', 'info', $env);
    $xram = implode(' ', array_filter([
        $env['xram_type'] ?? null,
        $env['xram_mode'] ?? null,
        isset($env['xram_mhz']) ? "{$env['xram_mhz']} MHz" : null,
        isset($env['xram_size']) ? round($env['xram_size'] / 1048576, 1) . ' MB' : null,
    ]));
    say(sprintf(
        '%s: %s, PHP %s on %s, CPU %s MHz, external RAM %s, optimization %s, VM %s, OPcache %s',
        $env['label'],
        $env['platform'] ?? '?',
        $env['php'],
        $env['chip'] ?? '?',
        $env['cpu_mhz'] ?? '?',
        $xram !== '' ? $xram : '?',
        $env['optimization'] ?? '?',
        $env['vm_kind'] ?? '?',
        $env['opcache'],
    ));
}

/** The pin the GPIO group drives: config.php, else the board's LED_BUILTIN, else the platform's default. */
function gpio_pin(array $config): ?int
{
    if ($config['gpio_pin'] !== null) {
        return (int) $config['gpio_pin'];
    }
    if (defined('Baremetal\Board\Pin::LED_BUILTIN')) {
        return (int) constant('Baremetal\Board\Pin::LED_BUILTIN');
    }
    if (function_exists('bench_native_info')) {
        $pin = bench_native_info()['default_gpio'] ?? -1;
        return $pin >= 0 ? $pin : null;
    }
    return null;
}
