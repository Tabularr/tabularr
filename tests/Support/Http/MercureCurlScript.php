<?php

declare(strict_types=1);

namespace Tests\Support\Http;

/** Records Mercure cURL options and supplies responses without network access. */
final class MercureCurlScript
{
    public static bool $failInitialization = false;
    public static ?float $now = null;

    /** @var list<\CurlHandle> Retained handles prevent object ID reuse from masking a new connection. */
    public static array $handles = [];

    /** @var array<int, array<int, mixed>> */
    public static array $options = [];

    /** @var list<array<int, mixed>> */
    public static array $requests = [];

    /**
     * Each response may name the connection cURL made for it, as `[address, port, local port]`.
     * The transfer then runs the handle's `CURLOPT_PREREQFUNCTION` on it first, as cURL does, and
     * a hook that aborts ends the transfer as cURL ends it.
     *
     * @var list<array{body: string|false, error: string, code: int, errno?: int, connect?: array{0: string, 1: int, 2: int}}>
     */
    public static array $responses = [];

    /** @var array{body: string|false, error: string, code: int, errno?: int, connect?: array{0: string, 1: int, 2: int}} */
    public static array $last = ['body' => false, 'error' => 'Offline test transport', 'code' => 0];

    /** Per-test resets prevent a scripted failure from reaching another test. */
    public static function reset(): void
    {
        self::$failInitialization = false;
        self::$now = null;
        self::$handles = [];
        self::$options = [];
        self::$requests = [];
        self::$responses = [];
        self::$last = ['body' => false, 'error' => 'Offline test transport', 'code' => 0];
    }

    /** Unscripted requests fail without network access. */
    public static function execute(\CurlHandle $handle): string|false
    {
        self::$handles[] = $handle;
        $options = self::$options[spl_object_id($handle)] ?? [];
        self::$requests[] = $options;
        $next = array_shift(self::$responses) ?? ['body' => false, 'error' => 'Offline test transport', 'code' => 0];
        $hook = $options[CURLOPT_PREREQFUNCTION] ?? null;
        if (isset($next['connect']) && $hook instanceof \Closure) {
            [$address, $port, $localPort] = $next['connect'];
            if ($hook($handle, $address, '127.0.0.1', $port, $localPort) !== CURL_PREREQFUNC_OK) {
                $next = ['body' => false, 'error' => 'Callback aborted', 'code' => 0, 'errno' => CURLE_ABORTED_BY_CALLBACK];
            }
        }
        self::$last = $next;

        return self::$last['body'];
    }
}
