<?php

declare(strict_types=1);

namespace App\Config;

/** The config.json format understood and written by this build. */
final class ConfigSchema
{
    /**
     * Version 5 holds no libraries and no connections, because the database is their one store
     * and config.json keeps only the machine's wiring.
     */
    public const int VERSION = 5;

    /**
     * Whether `$document` is a config.json from a version that kept the libraries and the
     * connections in it, so the start that follows an update still has to move them into the
     * database. A version 5 document that names them was edited by hand, and nothing reads them.
     *
     * @param array<array-key, mixed> $document
     */
    public static function holdsLibrariesAndConnections(array $document): bool
    {
        $version = $document['schema_version'] ?? null;
        $version = is_int($version) ? $version : (is_string($version) && ctype_digit($version) ? (int) $version : 0);

        return $version < self::VERSION
            && (array_key_exists('libraries', $document) || array_key_exists('connections', $document));
    }
}
