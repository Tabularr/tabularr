<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * A tag mapping's remote application, resolved once per drain or refresh.
 *
 * `connectionId` is the `connections` table id that `tag_mappings.connection_id`,
 * `mediamanager_titles.connection_id` and `mediaserver_titles.connection_id` all carry.
 * Everything else is what a gateway needs to make a request, flattened from the
 * config.json record so a gateway reaches no registry of its own. `pathMappings` turns a
 * folder the remote names into the folder this machine opens.
 */
final readonly class RemoteTagConnection
{
    /** @param list<array{remote: string, local: string}> $pathMappings */
    public function __construct(
        public int $connectionId,
        public string $provider,
        public string $name,
        public string $type,
        public string $baseUrl,
        #[\SensitiveParameter]
        public string $credential,
        public array $pathMappings = [],
    ) {}
}
