<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Config\Config;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\Utils\Json;

/**
 * The libraries and the connections a test's config.json names, as the document
 * {@see \App\Library\Services\LibrariesAndConnectionsImport::replace()} imports into the tables.
 *
 * A fixture that writes them into config.json imports them this way, as the start that follows an
 * update from a version that kept them there does, because nothing else reads them from the file.
 */
final class ConfigJsonLibraries
{
    private function __construct() {}

    /** @return array<string, mixed> */
    public static function of(Config $config): array
    {
        $document = Json::decodeObjectOrEmpty((string) @file_get_contents($config->getConfigJsonPath()));

        return [
            'connections' => is_array($document['connections'] ?? null) ? $document['connections'] : [],
            'libraries'   => is_array($document['libraries'] ?? null) ? $document['libraries'] : [],
        ];
    }

    /**
     * Moves the libraries and the connections a test wrote into a new root's config.json into the
     * copy beside it, which a new database imports at its first start, and leaves config.json the
     * rest. A config.json of the current schema holds neither, so its blocks are read by nothing.
     */
    public static function moveIntoTheCopy(string $configPath): void
    {
        $document = Json::decodeObjectOrEmpty((string) @file_get_contents($configPath));
        $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
        $libraries = is_array($document['libraries'] ?? null) ? array_values($document['libraries']) : [];
        unset($document['connections'], $document['libraries']);
        file_put_contents($configPath, (string) Json::encodeValue($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        file_put_contents(LibrariesAndConnectionsCopy::pathBeside($configPath), (string) Json::encodeValue([
            'format'      => LibrariesAndConnectionsCopy::FORMAT,
            'connections' => (object) $connections,
            'libraries'   => $libraries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
