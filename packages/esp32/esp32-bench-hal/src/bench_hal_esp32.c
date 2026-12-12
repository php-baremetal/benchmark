/*
 * php-baremetal benchmark: the ESP32 (ESP-IDF) platform layer. The facts are read from the sdkconfig the
 * firmware was built with; the clock is esp_timer (1 µs steps).
 */
#include <stdlib.h>

#include "bench_hal.h"
#include "sdkconfig.h"
#include "esp_heap_caps.h"
#include "esp_idf_version.h"
#include "esp_timer.h"
#include "driver/gpio.h"
#include "freertos/FreeRTOS.h"
#include "freertos/task.h"

const char *bench_hal_platform(void)
{
    return "esp32";
}

uint64_t bench_hal_now_ns(void)
{
    return (uint64_t) esp_timer_get_time() * 1000u;
}

#define FACT_STR(k, v) do { if (n < max) { out[n].key = (k); out[n].str = (v); out[n].num = 0; n++; } } while (0)
#define FACT_NUM(k, v) do { if (n < max) { out[n].key = (k); out[n].str = NULL; out[n].num = (int64_t) (v); n++; } } while (0)

size_t bench_hal_facts(bench_hal_fact_t *out, size_t max)
{
    size_t n = 0;
    FACT_STR("os", "ESP-IDF");
    FACT_STR("os_version", IDF_VER);
#ifdef CONFIG_ESP_DEFAULT_CPU_FREQ_MHZ
    FACT_NUM("cpu_mhz_config", CONFIG_ESP_DEFAULT_CPU_FREQ_MHZ);
#endif
#if defined(CONFIG_SPIRAM)
    FACT_STR("xram_type", "psram");
#else
    FACT_STR("xram_type", "none");
#endif
#if defined(CONFIG_SPIRAM_MODE_HEX)
    FACT_STR("xram_mode", "hex");
#elif defined(CONFIG_SPIRAM_MODE_OCT)
    FACT_STR("xram_mode", "octal");
#elif defined(CONFIG_SPIRAM_MODE_QUAD)
    FACT_STR("xram_mode", "quad");
#endif
#ifdef CONFIG_SPIRAM_SPEED
    FACT_NUM("xram_mhz", CONFIG_SPIRAM_SPEED);
#endif
#ifdef CONFIG_ESPTOOLPY_FLASHMODE
    FACT_STR("flash_mode", CONFIG_ESPTOOLPY_FLASHMODE);
#endif
    /* On the ESP32-S3 the image header says 80m with a 120 MHz flash: the MSPI is tuned at boot. */
#if defined(CONFIG_ESPTOOLPY_FLASHFREQ_120M)
    FACT_STR("flash_freq", "120m");
#elif defined(CONFIG_ESPTOOLPY_FLASHFREQ)
    FACT_STR("flash_freq", CONFIG_ESPTOOLPY_FLASHFREQ);
#endif
#if defined(CONFIG_COMPILER_OPTIMIZATION_PERF)
    FACT_STR("optimization", "performance");
#elif defined(CONFIG_COMPILER_OPTIMIZATION_SIZE)
    FACT_STR("optimization", "size");
#elif defined(CONFIG_COMPILER_OPTIMIZATION_DEBUG)
    FACT_STR("optimization", "debug");
#else
    FACT_STR("optimization", "none");
#endif
#ifdef CONFIG_ESP32S3_INSTRUCTION_CACHE_SIZE
    FACT_NUM("icache_bytes", CONFIG_ESP32S3_INSTRUCTION_CACHE_SIZE);
#endif
#ifdef CONFIG_ESP32S3_DATA_CACHE_SIZE
    FACT_NUM("dcache_bytes", CONFIG_ESP32S3_DATA_CACHE_SIZE);
#endif
#ifdef CONFIG_CACHE_L2_CACHE_SIZE
    FACT_NUM("l2cache_bytes", CONFIG_CACHE_L2_CACHE_SIZE);
#endif
    FACT_NUM("tick_hz", CONFIG_FREERTOS_HZ);
    FACT_NUM("php_core", xPortGetCoreID());
    return n;
}

int bench_hal_default_gpio(void)
{
    return 2;   /* free on the generic ESP32-S3 and ESP32-P4 boards */
}

bool bench_hal_gpio_toggle(int pin, uint32_t writes, uint64_t *ns)
{
    if (pin < 0 || !GPIO_IS_VALID_OUTPUT_GPIO((gpio_num_t) pin)) {
        return false;
    }
    gpio_num_t g = (gpio_num_t) pin;
    gpio_set_direction(g, GPIO_MODE_OUTPUT);
    int64_t t0 = esp_timer_get_time();
    for (uint32_t i = 0; i < writes; i += 2) {
        gpio_set_level(g, 1);
        gpio_set_level(g, 0);
    }
    int64_t t1 = esp_timer_get_time();
    *ns = (uint64_t) (t1 - t0) * 1000u;
    return true;
}

void *bench_hal_alloc(bench_ram_t region, size_t bytes)
{
    uint32_t caps = region == BENCH_RAM_EXTERNAL ? (MALLOC_CAP_SPIRAM | MALLOC_CAP_8BIT)
                                                 : (MALLOC_CAP_INTERNAL | MALLOC_CAP_8BIT);
    return heap_caps_malloc(bytes, caps);
}

void bench_hal_free(void *block)
{
    heap_caps_free(block);
}
