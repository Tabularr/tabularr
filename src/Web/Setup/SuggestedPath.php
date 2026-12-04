<?php

declare(strict_types=1);

namespace App\Web\Setup;

/**
 * One folder of a suggested library, with the media type, media manager, and media servers
 * its library path is created with.
 *
 * A missing folder names in `$mappingConnection` the connection whose path mapping the
 * Libraries step writes once the user chooses the same folder on this machine.
 */
final class SuggestedPath
{
    /** @param list<string> $servers the media servers' connection ids */
    public function __construct(
        public readonly ResolvedFolder $folder,
        public string                  $mediaType,
        public ?string                 $manager,
        public array                   $servers,
        public readonly ?string        $mappingConnection,
    ) {}
}
