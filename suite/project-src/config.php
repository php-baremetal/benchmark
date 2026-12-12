<?php
// What the suite runs and on which pins. Change it, rebuild (phpbm flash repacks the sources in a second).

return [
    // 'full' repeats every measurement enough for stable medians and a meaningful p99; 'quick' is a smoke test
    // (a few seconds per group and 5 s per event phase), not for publishing.
    'mode' => 'full',

    // Seconds the suite waits after boot before it starts, so tools/capture.php (or phpbm monitor) is
    // listening when the first line comes out.
    'start_delay_s' => 5,

    // A label for this run, printed in the results: the board as you know it (the firmware reports the chip,
    // the memory and the clocks by itself).
    'label' => 'my-board',

    // The groups to run, in this order; 'events' always runs last, from the reactor. Keep 'env' first and
    // 'memory' second: the footprint is read before the other groups have allocated anything.
    'groups' => ['env', 'memory', 'cpu', 'gpio', 'ram', 'handler', 'gc', 'events'],

    // The pin the GPIO benchmark toggles as fast as it can: nothing may be wired to it but a probe or an LED.
    // null: the board's LED_BUILTIN when its board file names one, else the platform's default (GPIO 2 on
    // ESP32; none on STM32, where the group is then skipped). Numbers are the platform's (STM32: port * 16 + line).
    'gpio_pin' => null,

    // Live data the GC benchmark keeps while it measures, in MB. Sizes that do not fit in memory_limit with a
    // 30 % margin are skipped (and reported as skipped).
    'gc_live_mb' => [0.25, 0.5, 1, 2, 4, 8],

    // The event phases: how long each one lasts, in seconds, and the live data kept during "latency under GC".
    'event_phase_s' => 20,
    'event_live_mb' => 2,

    // ext-web phase (optional): with ext-web in composer.json, the board serves GET /ping during the event
    // phases and tools/http-latency.php measures it from your computer. On Wi-Fi, also ext-wifi and an SSID
    // here; on a board with a wired network (Ethernet), the `network: on` option and no SSID.
    'wifi_ssid' => '',
    'wifi_password' => '',
];
