<?php

declare(strict_types=1);

namespace App\Library\OwedRefreshes;

/** One `connection_versions` row: the version a connection was last seen at. */
final readonly class ConnectionVersion
{
    /**
     * @param string       $version       The version the monitor last saw, empty before the first probe.
     * @param list<string> $metRefreshKeys The version refreshes this connection already raised or met when added.
     */
    public function __construct(
        public string $version,
        public array  $metRefreshKeys,
    ) {}
}
