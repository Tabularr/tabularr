<?php

declare(strict_types=1);

namespace App\Realtime\Mercure {
    use Tests\Support\Http\MercureCurlScript;

    /** Creates a local handle or supplies an initialization failure. */
    function curl_init(): \CurlHandle|false
    {
        return MercureCurlScript::$failInitialization ? false : \curl_init();
    }

    /** Supplies a controlled clock for circuit boundary tests. */
    function microtime(bool $asFloat): float
    {
        return MercureCurlScript::$now ?? \microtime(true);
    }

    /** Resets recorded options while retaining the real handle identity. */
    function curl_reset(\CurlHandle $handle): void
    {
        MercureCurlScript::$options[spl_object_id($handle)] = [];
    }

    /** Records an option without configuring a network transfer. */
    function curl_setopt(\CurlHandle $handle, int $option, mixed $value): bool
    {
        MercureCurlScript::$options[spl_object_id($handle)][$option] = $value;

        return true;
    }

    /** Supplies the next scripted response without contacting a hub. */
    function curl_exec(\CurlHandle $handle): string|false
    {
        return MercureCurlScript::execute($handle);
    }

    /** Supplies the scripted connection error. */
    function curl_error(\CurlHandle $handle): string
    {
        return MercureCurlScript::$last['error'];
    }

    /** Supplies the scripted HTTP status. */
    function curl_getinfo(\CurlHandle $handle, int $option): int
    {
        return MercureCurlScript::$last['code'];
    }

    /** Supplies the scripted cURL error number, 0 when a script names none. */
    function curl_errno(\CurlHandle $handle): int
    {
        return MercureCurlScript::$last['errno'] ?? 0;
    }
}

namespace App\Realtime\Mercure\Presence {
    /** Creates a local handle for the presence adapter. */
    function curl_init(): \CurlHandle|false
    {
        return \App\Realtime\Mercure\curl_init();
    }

    /** Resets recorded options for the presence adapter. */
    function curl_reset(\CurlHandle $handle): void
    {
        \App\Realtime\Mercure\curl_reset($handle);
    }

    /** Records an option for the presence adapter. */
    function curl_setopt(\CurlHandle $handle, int $option, mixed $value): bool
    {
        return \App\Realtime\Mercure\curl_setopt($handle, $option, $value);
    }

    /** Supplies a scripted presence response without contacting a hub. */
    function curl_exec(\CurlHandle $handle): string|false
    {
        return \App\Realtime\Mercure\curl_exec($handle);
    }

    /** Supplies the scripted presence connection error. */
    function curl_error(\CurlHandle $handle): string
    {
        return \App\Realtime\Mercure\curl_error($handle);
    }

    /** Supplies the scripted presence HTTP status. */
    function curl_getinfo(\CurlHandle $handle, int $option): int
    {
        return \App\Realtime\Mercure\curl_getinfo($handle, $option);
    }

    /** Supplies the scripted presence cURL error number. */
    function curl_errno(\CurlHandle $handle): int
    {
        return \App\Realtime\Mercure\curl_errno($handle);
    }
}
