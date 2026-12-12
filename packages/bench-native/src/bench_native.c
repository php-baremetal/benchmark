/*
 * php-baremetal benchmark: bench_native.
 *
 * The C reference the PHP figures are compared with, and the firmware's own description of itself. Platform
 * neutral: what depends on the chip or the SDK is behind bench_hal.h. Every function runs on the PHP task,
 * inside the PHP call that asked for it.
 */
#include <stdint.h>
#include <string.h>

#include "php.h"
#include "bench_hal.h"

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_bench_native_info, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_bench_native_gpio_toggle, 0, 2, IS_DOUBLE, 1)
    ZEND_ARG_TYPE_INFO(0, pin, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, writes, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_bench_native_mem, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, region, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, rounds, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_bench_native_now, 0, 0, IS_DOUBLE, 0)
ZEND_END_ARG_INFO()

/* bench_native_info(): platform, default GPIO, and the platform's facts (bench_hal_facts()). */
PHP_FUNCTION(bench_native_info)
{
    ZEND_PARSE_PARAMETERS_NONE();
    array_init(return_value);
    add_assoc_string(return_value, "platform", (char *) bench_hal_platform());
    add_assoc_long(return_value, "default_gpio", bench_hal_default_gpio());
    bench_hal_fact_t facts[32];
    size_t n = bench_hal_facts(facts, sizeof(facts) / sizeof(facts[0]));
    for (size_t i = 0; i < n; i++) {
        if (facts[i].str != NULL) {
            add_assoc_string(return_value, (char *) facts[i].key, (char *) facts[i].str);
        } else {
            add_assoc_long(return_value, (char *) facts[i].key, (zend_long) facts[i].num);
        }
    }
}

/* bench_native_now(): the platform clock in ns (a float: PHP integers are 32-bit on these chips). */
PHP_FUNCTION(bench_native_now)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_DOUBLE((double) bench_hal_now_ns());
}

/* bench_native_gpio_toggle(pin, writes): ns for `writes` driver calls in a C loop, or null when the pin cannot be
 * an output. */
PHP_FUNCTION(bench_native_gpio_toggle)
{
    zend_long pin, writes;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(pin)
        Z_PARAM_LONG(writes)
    ZEND_PARSE_PARAMETERS_END();
    if (writes < 2) {
        zend_argument_value_error(2, "must be at least 2");
        RETURN_THROWS();
    }
    uint64_t ns = 0;
    if (!bench_hal_gpio_toggle((int) pin, (uint32_t) writes, &ns)) {
        RETURN_NULL();
    }
    RETURN_DOUBLE((double) ns);
}

static double mbps(double bytes, uint64_t ns)
{
    return ns == 0 ? 0.0 : bytes * 1000.0 / (double) ns;   /* bytes per µs = MB/s (10^6 bytes) */
}

/* bench_native_mem(region, bytes, rounds): MB/s of memset ('write'), a 32-bit read loop ('read') and memcpy
 * ('copy') on `bytes` of "internal" or "external" RAM, each repeated `rounds` times; null when the two blocks
 * cannot be allocated. */
PHP_FUNCTION(bench_native_mem)
{
    zend_string *name;
    zend_long bytes, rounds;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_STR(name)
        Z_PARAM_LONG(bytes)
        Z_PARAM_LONG(rounds)
    ZEND_PARSE_PARAMETERS_END();
    bench_ram_t region;
    if (zend_string_equals_literal(name, "internal")) {
        region = BENCH_RAM_INTERNAL;
    } else if (zend_string_equals_literal(name, "external")) {
        region = BENCH_RAM_EXTERNAL;
    } else {
        zend_argument_value_error(1, "must be \"internal\" or \"external\"");
        RETURN_THROWS();
    }
    if (bytes < 1024 || (bytes & 3) != 0) {
        zend_argument_value_error(2, "must be at least 1024 and a multiple of 4");
        RETURN_THROWS();
    }
    if (rounds < 1) {
        zend_argument_value_error(3, "must be at least 1");
        RETURN_THROWS();
    }
    uint8_t *a = bench_hal_alloc(region, (size_t) bytes);
    uint8_t *b = a == NULL ? NULL : bench_hal_alloc(region, (size_t) bytes);
    if (a == NULL || b == NULL) {
        bench_hal_free(a);
        RETURN_NULL();
    }
    double total = (double) bytes * (double) rounds;

    uint64_t t0 = bench_hal_now_ns();
    for (zend_long r = 0; r < rounds; r++) {
        memset(a, (int) (r & 0xff), (size_t) bytes);
    }
    uint64_t t1 = bench_hal_now_ns();

    volatile uint32_t sink = 0;
    const uint32_t *w = (const uint32_t *) a;
    size_t words = (size_t) bytes / 4;
    uint64_t t2 = bench_hal_now_ns();
    for (zend_long r = 0; r < rounds; r++) {
        uint32_t s = 0;
        for (size_t i = 0; i < words; i++) {
            s += w[i];
        }
        sink += s;
    }
    uint64_t t3 = bench_hal_now_ns();

    uint64_t t4 = bench_hal_now_ns();
    for (zend_long r = 0; r < rounds; r++) {
        memcpy(b, a, (size_t) bytes);
    }
    uint64_t t5 = bench_hal_now_ns();
    (void) sink;
    bench_hal_free(a);
    bench_hal_free(b);

    array_init(return_value);
    add_assoc_double(return_value, "write", mbps(total, t1 - t0));
    add_assoc_double(return_value, "read", mbps(total, t3 - t2));
    add_assoc_double(return_value, "copy", mbps(total, t5 - t4));
}

static const zend_function_entry bench_native_functions[] = {
    PHP_FE(bench_native_info, arginfo_bench_native_info)
    PHP_FE(bench_native_now, arginfo_bench_native_now)
    PHP_FE(bench_native_gpio_toggle, arginfo_bench_native_gpio_toggle)
    PHP_FE(bench_native_mem, arginfo_bench_native_mem)
    PHP_FE_END
};

zend_module_entry bench_native_module_entry = {
    STANDARD_MODULE_HEADER,
    "bench_native",
    bench_native_functions,
    NULL, NULL, NULL, NULL, NULL,
    "1.1.0",
    STANDARD_MODULE_PROPERTIES
};
