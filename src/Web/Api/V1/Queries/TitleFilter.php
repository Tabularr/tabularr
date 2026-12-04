<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

/**
 * The equality filters `GET /api/v1/titles` takes. A null field does not filter.
 *
 * `libraryPaths` holds the folders of the library a caller asked for, and an empty list
 * matches no title, which is the answer for a library with no active path.
 */
final readonly class TitleFilter
{
    /** @param list<string>|null $libraryPaths */
    public function __construct(
        public ?array $libraryPaths = null,
        public ?string $kind = null,
        public ?int $tagId = null,
        public ?int $tvdbId = null,
        public ?int $tmdbId = null,
        public ?string $imdbId = null,
        public ?string $updatedSince = null,
    ) {}
}
