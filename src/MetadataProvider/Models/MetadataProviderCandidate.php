<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

use App\Config\Model\MediaKind;

/**
 * One result of a metadata provider's search by name and year, before any scoring.
 *
 * `$posterPath` is the provider's image path for the poster, which its artwork service fetches,
 * and '' when it answers none. `$overview` is the summary in the pass's language, or ''.
 * `$slug` is the word the provider names the title by in its addresses, '' when it uses none.
 */
final readonly class MetadataProviderCandidate
{
    /** @param string $originalLanguageCode The ISO 639 code the provider answers, or '' when it answers none. */
    public function __construct(
        public string $providerId,
        public MediaKind $kind,
        public string $title,
        public string $originalTitle,
        public ?int $year,
        public string $originalLanguageCode,
        public string $posterPath = '',
        public string $overview = '',
        public string $slug = '',
    ) {}
}
