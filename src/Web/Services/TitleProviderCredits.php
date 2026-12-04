<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * The metadata providers a title's detail band credits, each with the link its terms require.
 *
 * A provider is credited when a connection of its type that is on holds an answered row for the
 * title, because the merge reads only the rows of a connection that is on, as docs/METADATA_PROVIDERS.md
 * "Which connection's row counts" says, and those rows until they expire. Its
 * descriptor must name an attribution page, as TheTVDB's terms ask for a direct link to
 * TheTVDB.com wherever its data shows. TMDB's terms ask for its credit on the About page alone.
 */
final readonly class TitleProviderCredits
{
    public function __construct(
        private MetadataProviderTitleRepository $titles,
        private ResultHandler $resultHandler,
    ) {}

    /** @return list<string> Each credited provider's connection type once, in connection order. */
    public function forTitle(?int $mediaTitleId): array
    {
        if ($mediaTitleId === null || $mediaTitleId < 1) {
            return [];
        }
        $answered = $this->titles->answeredFor($mediaTitleId)->log($this->resultHandler, __METHOD__);
        if ($answered->isFailure()) {
            return [];
        }

        $credits = [];
        foreach ($answered->getValue() as $row) {
            if (ConnectionTypeCatalog::attributionUrl($row['type']) !== null) {
                $credits[$row['type']] = true;
            }
        }

        return array_keys($credits);
    }
}
