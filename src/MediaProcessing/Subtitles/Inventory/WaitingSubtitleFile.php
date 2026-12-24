<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\NameMark;

/**
 * A subtitle file a task wrote beside a video that waits in Staged Files: the row it waits in, its
 * video, where its bytes are now, and the path Accept installs it at.
 */
final readonly class WaitingSubtitleFile
{
    /** Why a step other than Edit leaves a waiting file, which Edit Subtitles shows on the step and Apply refuses with. */
    public const string ONLY_EDIT = 'This SRT file waits in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ', so only the ' . NameMark::OPEN . 'Edit' . NameMark::CLOSE . ' and ' . NameMark::OPEN . 'Spelling' . NameMark::CLOSE . ' steps change it before you accept it.';

    public function __construct(
        public int $stagedId,
        public int $videoId,
        public string $path,
        public string $finalPath,
    ) {}
}
