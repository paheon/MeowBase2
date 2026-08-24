<?php
/**
 * Static-analysis stubs for ext-apcu.
 *
 * Not autoloaded. Provides signatures when the APCu extension is absent
 * so analyzers (PHP0417) recognize apcu_* functions.
 */
declare(strict_types=1);

if (!function_exists('apcu_fetch')) {
    /**
     * @param string|array<string> $key
     */
    function apcu_fetch(string|array $key, ?bool &$success = null): mixed
    {
        $success = false;

        return false;
    }
}

if (!function_exists('apcu_store')) {
    /**
     * @param string|array<string> $key
     * @return bool|array<string, bool>
     */
    function apcu_store(string|array $key, mixed $var, int $ttl = 0): bool|array
    {
        return false;
    }
}

if (!function_exists('apcu_add')) {
    /**
     * @param string|array<string> $key
     * @return bool|array<string, bool>
     */
    function apcu_add(string|array $key, mixed $var, int $ttl = 0): bool|array
    {
        return false;
    }
}

if (!function_exists('apcu_delete')) {
    /**
     * @return bool|array<string, bool>
     */
    function apcu_delete(mixed $key): bool|array
    {
        return false;
    }
}

if (!function_exists('apcu_clear_cache')) {
    function apcu_clear_cache(): bool
    {
        return false;
    }
}
