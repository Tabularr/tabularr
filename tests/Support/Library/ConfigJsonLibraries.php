<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Config\Config;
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
}
