<?php

declare(strict_types=1);

namespace App\MetadataProvider\NfoIds;

use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * An id of an NFO file that differs from the one a media manager, a media server, or the folder names, or
 * from the record a metadata provider stands on.
 */
final readonly class NfoIdConflict
{
    /**
     * @param string $source The `MetadataSource` value of the first source that names another id, or `folder`.
     * @param bool $confirmed Whether a person confirmed the provider's record.
     */
    public function __construct(
        public ExternalIdScheme $scheme,
        public string $fileId,
        public string $source,
        public string $sourceId,
        public bool $confirmed = false,
    ) {}
}
