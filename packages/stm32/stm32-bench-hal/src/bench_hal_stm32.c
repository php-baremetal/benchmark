/*
 * php-baremetal benchmark: the STM32 (Zephyr) platform layer. The facts come from the Kconfig the firmware was
 * built with; the clock is the kernel's hardware cycle counter. External RAM is malloc()'s C heap (in the
 * board's SDRAM/SRAM, as PHP's heap), internal RAM Zephyr's system heap (k_malloc) when the firmware has one.
 *
 * Pin numbers are the board files' (port * 16 + line: PA0 = 0, PI12 = 140), as ext-gpio's.
 */
#include <stdlib.h>

#include <zephyr/kernel.h>
#include <zephyr/device.h>
#include <zephyr/devicetree.h>
#include <zephyr/drivers/gpio.h>

#include "bench_hal.h"
#include "phpbm.h"

const char *bench_hal_platform(void)
{
    return "stm32";
}

uint64_t bench_hal_now_ns(void)
{
#ifdef CONFIG_TIMER_HAS_64BIT_CYCLE_COUNTER
    return k_cyc_to_ns_floor64(k_cycle_get_64());
#else
    /* 32-bit counter extended in software: correct while two calls are less than one wrap apart (about 9 s at
     * 480 MHz), which holds for every interval the benchmark times. */
    static uint32_t last;
    static uint64_t high;
    uint32_t now = k_cycle_get_32();
    if (now < last) {
        high += (uint64_t) 1 << 32;
    }
    last = now;
    return k_cyc_to_ns_floor64(high | now);
#endif
}

#define FACT_STR(k, v) do { if (n < max) { out[n].key = (k); out[n].str = (v); out[n].num = 0; n++; } } while (0)
#define FACT_NUM(k, v) do { if (n < max) { out[n].key = (k); out[n].str = NULL; out[n].num = (int64_t) (v); n++; } } while (0)

size_t bench_hal_facts(bench_hal_fact_t *out, size_t max)
{
    size_t n = 0;
    FACT_STR("os", "Zephyr");
    FACT_STR("os_version", phpbm_os_version());
    FACT_STR("soc", CONFIG_SOC);
    FACT_STR("zephyr_board", CONFIG_BOARD);
    FACT_NUM("hw_cycle_hz", sys_clock_hw_cycles_per_sec());
    FACT_STR("xram_type", phpbm_memory_external() > 0 ? "external" : "none");
#if defined(CONFIG_SPEED_OPTIMIZATIONS)
    FACT_STR("optimization", "performance");
#elif defined(CONFIG_SIZE_OPTIMIZATIONS)
    FACT_STR("optimization", "size");
#elif defined(CONFIG_DEBUG_OPTIMIZATIONS)
    FACT_STR("optimization", "debug");
#else
    FACT_STR("optimization", "none");
#endif
#ifdef CONFIG_ICACHE
    FACT_STR("icache", "on");
#endif
#ifdef CONFIG_DCACHE
    FACT_STR("dcache", "on");
#endif
    FACT_NUM("tick_hz", CONFIG_SYS_CLOCK_TICKS_PER_SEC);
    return n;
}

int bench_hal_default_gpio(void)
{
    return -1;   /* no pin is free on every STM32 board: the board's LED_BUILTIN, or gpio_pin in config.php */
}

#define BENCH_PORT(label) \
    COND_CODE_1(DT_NODE_HAS_STATUS_OKAY(DT_NODELABEL(label)), (DEVICE_DT_GET(DT_NODELABEL(label))), (NULL))

static const struct device *pin_port(int pin, gpio_pin_t *line)
{
    static const struct device *const ports[] = {
#if DT_NODE_EXISTS(DT_NODELABEL(gpioa))
        BENCH_PORT(gpioa), BENCH_PORT(gpiob), BENCH_PORT(gpioc), BENCH_PORT(gpiod),
        BENCH_PORT(gpioe), BENCH_PORT(gpiof), BENCH_PORT(gpiog), BENCH_PORT(gpioh),
        BENCH_PORT(gpioi), BENCH_PORT(gpioj), BENCH_PORT(gpiok),
#else
        BENCH_PORT(gpio0), BENCH_PORT(gpio1), BENCH_PORT(gpio2), BENCH_PORT(gpio3),
#endif
    };
    if (pin < 0 || pin / 16 >= (int) ARRAY_SIZE(ports)) {
        return NULL;
    }
    const struct device *port = ports[pin / 16];
    if (port == NULL || !device_is_ready(port)) {
        return NULL;
    }
    *line = (gpio_pin_t) (pin % 16);
    return port;
}

bool bench_hal_gpio_toggle(int pin, uint32_t writes, uint64_t *ns)
{
    gpio_pin_t line;
    const struct device *port = pin_port(pin, &line);
    if (port == NULL || gpio_pin_configure(port, line, GPIO_OUTPUT) != 0) {
        return false;
    }
    uint64_t t0 = bench_hal_now_ns();
    for (uint32_t i = 0; i < writes; i += 2) {
        gpio_pin_set_raw(port, line, 1);
        gpio_pin_set_raw(port, line, 0);
    }
    *ns = bench_hal_now_ns() - t0;
    return true;
}

/* Each block remembers where it came from in 8 bytes before it (keeps the 8-byte alignment of both heaps). */
void *bench_hal_alloc(bench_ram_t region, size_t bytes)
{
    uint8_t *p;
    if (region == BENCH_RAM_EXTERNAL) {
        p = malloc(bytes + 8);
    } else {
#if defined(CONFIG_HEAP_MEM_POOL_SIZE) && CONFIG_HEAP_MEM_POOL_SIZE > 0
        p = k_malloc(bytes + 8);
#else
        p = NULL;
#endif
    }
    if (p == NULL) {
        return NULL;
    }
    p[0] = (uint8_t) region;
    return p + 8;
}

void bench_hal_free(void *block)
{
    if (block == NULL) {
        return;
    }
    uint8_t *p = (uint8_t *) block - 8;
    if (p[0] == BENCH_RAM_EXTERNAL) {
        free(p);
    } else {
#if defined(CONFIG_HEAP_MEM_POOL_SIZE) && CONFIG_HEAP_MEM_POOL_SIZE > 0
        k_free(p);
#endif
    }
}
