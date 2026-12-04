<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\Model\MediaKind;
use App\MediaServer\ValueObjects\MediaServerLibraryState;

/**
 * One remote library as a sync adapter reports it: a Plex section or a Jellyfin family
 * virtual folder. `$raw` is the server's own payload, which only the adapter reads.
 */
final readonly class MediaServerLibrary
{
    /**
     * @param string $id the remote library id, TEXT as `remote_library_id` stores it, or ''
     *        when the server reported none
     * @param string $label the name the logs use, qualified by the service, such as `Emby/Music`
     * @param MediaKind|null $kind the kind the library holds, or null for one that holds nothing
     *        the app tracks, such as Plex photos or Jellyfin box sets, which the sync skips
     * @param string $type the server's own type string, for the log line of an unsupported kind
     * @param list<string> $locations the library's folders as the server reports them
     * @param array<array-key, mixed> $raw
     * @param MediaServerLibraryState|null $listingState the display fields the listing carries
     */
    public function __construct(
        public string                   $id,
        public string                   $name,
        public string                   $label,
        public ?MediaKind               $kind,
        public string                   $type,
        public array                    $locations,
        public array                    $raw,
        public ?MediaServerLibraryState $listingState = null,
    ) {}
}
