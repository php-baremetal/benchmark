/*
 * php-baremetal benchmark: the platform layer under bench_native.
 *
 * bench_native (the PHP functions and the memory loops) is the same on every platform; what it needs from the
 * platform is here. Each SDK has one implementation, a bm-hal package named <platform>-bench-hal that provides
 * php-baremetal-bench/bench-hal (packages/esp32/esp32-bench-hal, packages/stm32/stm32-bench-hal). A new platform
 * is one new package implementing these functions; the suite does not change.
 *
 * Every function is called on the PHP task, inside the PHP call that asked for it.
 */
#ifndef BENCH_HAL_H
#define BENCH_HAL_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

/* The platform name the suite reports and keys its per-platform defaults on ("esp32", "stm32", ...). */
const char *bench_hal_platform(void);

/* A monotonic clock in nanoseconds, as fine as the platform has (its resolution is measured by the suite).
 * Only differences are used; the longest interval timed is a few seconds. */
uint64_t bench_hal_now_ns(void);

/* One fact about how the firmware was built or how the chip runs (clock, memory, compiler, cache, ...). */
typedef struct {
    const char *key;
    const char *str;   /* the value when it is a string, else NULL */
    int64_t num;       /* the value when str is NULL */
} bench_hal_fact_t;

/* Fills out[] with up to max facts and returns how many. Keys the suite knows (report them when the platform
 * has them): cpu_mhz_config, xram_type, xram_mode, xram_mhz, flash_mode, flash_freq, optimization,
 * icache_bytes, dcache_bytes, l2cache_bytes, tick_hz, php_core, os, os_version. Any other key is kept as is. */
size_t bench_hal_facts(bench_hal_fact_t *out, size_t max);

/* A GPIO the GPIO benchmark may toggle when the board names none (no LED_BUILTIN), or -1. */
int bench_hal_default_gpio(void);

/* Makes `pin` an output and toggles it `writes` times (high, low, ...) with the platform's own GPIO driver call
 * in a C loop; *ns is the time of the loop. false when the pin cannot be an output. */
bool bench_hal_gpio_toggle(int pin, uint32_t writes, uint64_t *ns);

/* Memory regions the bandwidth benchmark compares. */
typedef enum {
    BENCH_RAM_INTERNAL = 0,   /* the chip's own SRAM */
    BENCH_RAM_EXTERNAL = 1,   /* external RAM: PSRAM on ESP32, SDRAM on STM32 (where PHP's heap lives) */
} bench_ram_t;

/* A block of `bytes` in `region`, 4-byte aligned, or NULL when it cannot be had; freed with bench_hal_free(). */
void *bench_hal_alloc(bench_ram_t region, size_t bytes);
void bench_hal_free(void *block);

#endif
