<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Library\Paths\TitlePathResolver;

/**
 * Reopens the owed media manager read of the titles holding files a media manager reported,
 * so a title settled as not listed by its media manager is read once more.
 */
class OwedReadReopener
{
    public function __construct(
        private readonly MediaManagerOwedReads $owedReads,
        private readonly TitlePathResolver $titlePaths,
    ) {}

    /** @param list<string> $filePaths files as this machine spells them */
    public function reopenTitlesOf(array $filePaths): void
    {
        $titles = [];
        foreach ($filePaths as $filePath) {
            $title = $this->titlePaths->getTitlePath($filePath);
            if ($title !== '') {
                $titles[$title] = true;
            }
        }
        $this->owedReads->reopen(array_map(strval(...), array_keys($titles)));
    }
}
