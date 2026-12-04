<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * One folder directly under a library path, as the title folder exceptions list shows it.
 *
 * `$titleDepth` is the folder's exception counted from the folder, or null when it reads
 * the path's own Title Folders setting. `$onDisk` is null when the share was not checked.
 * `$suggestedDepth` is the depth a signal or its indexed media suggests, or null when nothing
 * does, and `$suggestionReason` is the sentence naming a signal, or null for the media.
 */
final readonly class TitleFolderRow
{
    public function __construct(
        public string $folder,
        public ?int   $titleDepth,
        public ?bool  $onDisk,
        public ?int   $suggestedDepth = null,
        public ?string $suggestionReason = null,
    ) {}
}
