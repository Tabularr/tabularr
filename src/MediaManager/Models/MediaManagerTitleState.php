<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * The values of a title's `mediamanager_titles` row that Edit Title can change, as the media
 * manager answered after a Save. A null means the media manager holds no such value.
 */
final readonly class MediaManagerTitleState
{
    /** @param list<string> $tagIds the remote tag ids, as `tags_json` stores them */
    public function __construct(
        public ?bool   $monitored,
        public ?string $qualityProfile,
        public ?string $metadataLanguage,
        public ?string $episodeOrder,
        public ?string $episodeOrderName,
        public ?string $seriesType,
        public array   $tagIds,
    ) {}
}
