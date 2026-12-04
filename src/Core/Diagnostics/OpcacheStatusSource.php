<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Access to `opcache_get_status()`, behind a port so the memory breakdown can be tested
 * against real payloads.
 *
 * The seam exists because of one payload: on a production server, under PHP 8.5 ZTS and FrankenPHP,
 * `memory_usage.used_memory` comes back negative. Without an injectable source that is
 * untestable, because CLI has opcache off and the whole branch is unreachable locally, which
 * is how the defect reached production.
 */
interface OpcacheStatusSource
{
    /**
     * `opcache_get_status(false)`, which is the summary without the script table. It is null
     * when opcache is disabled or the API is restricted.
     *
     * @return array<string, mixed>|null
     */
    public function summary(): ?array;

    /**
     * `opcache_get_status(true)`, which is the summary plus every cached script. It is
     * materially more expensive, so it is for when the summary's own figures are unusable.
     *
     * @return array<string, mixed>|null
     */
    public function withScripts(): ?array;
}
