<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Database\Migration\OwedRefresh;

/**
 * A refresh a connection type owes once its service reaches a version.
 *
 * A descriptor declares one when the app reads data that a release of the service first
 * provides. A connection owes the refresh the first time the monitor sees it at or above
 * {@see self::$minimumVersion}, whether the service or the app upgraded last. See
 * docs/HEALTH.md "Owed refreshes".
 */
final readonly class ServiceVersionRefresh
{
    /**
     * @param string      $minimumVersion The first release that provides the data, as dotted numbers such as `5.0`.
     * @param OwedRefresh $refresh        The run that reads it, keyed apart from every other owed refresh.
     */
    public function __construct(
        public string      $minimumVersion,
        public OwedRefresh $refresh,
    ) {}

    /** Whether `$version`, as the service reports it, is at or above the minimum. */
    public function isMetBy(string $version): bool
    {
        $numeric = self::numeric($version);

        return $numeric !== null && version_compare($numeric, $this->minimumVersion, '>=');
    }

    /**
     * The dotted numbers a reported version starts with, or null when it starts with none.
     *
     * Plex reports `1.41.6.9685-d301f511a` and Sonarr `5.0.0.2742`, so the build suffix is cut.
     */
    public static function numeric(string $version): ?string
    {
        return preg_match('/^v?(\d+(?:\.\d+)*)/i', trim($version), $match) === 1 ? $match[1] : null;
    }
}
