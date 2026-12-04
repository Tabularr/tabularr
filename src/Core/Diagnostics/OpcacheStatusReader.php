<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * The real {@see OpcacheStatusSource}, which calls through to `opcache_get_status()`.
 *
 * Both calls are error-suppressed and shape-checked. `opcache.restrict_api` makes the
 * function fail for a caller outside the permitted path, and it returns false when opcache
 * is disabled. Neither is worth logging, and both mean the breakdown has no opcache rows to
 * show.
 */
final class OpcacheStatusReader implements OpcacheStatusSource
{
    /** @return array<string, mixed>|null */
    public function summary(): ?array
    {
        return $this->read(false);
    }

    /** @return array<string, mixed>|null */
    public function withScripts(): ?array
    {
        return $this->read(true);
    }

    /** @return array<string, mixed>|null */
    private function read(bool $includeScripts): ?array
    {
        if (!function_exists('opcache_get_status')) {
            return null;
        }

        $status = @opcache_get_status($includeScripts);
        if (!is_array($status)) {
            return null;
        }

        // opcache_get_status() is declared as a plain array, its keys are strings in
        // practice, and the rebuild states that rather than asserting it.
        $normalized = [];
        foreach ($status as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }
}
