<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/** Says which numbers the app's `.plexmatch` gives the files of a series, for a run that gives them others. */
class PlexmatchNumbers
{
    public function __construct(
        private readonly PlexmatchFinder $finder,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The number of each file a line of the app's names, as `season:number` by the file's path, and
     * whether the series has a file the app did not write or that was changed since.
     *
     * @return array{places: array<string, string>, foreign: bool}
     */
    public function of(string $titlePath): array
    {
        $found = $this->finder->at($titlePath)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return ['places' => [], 'foreign' => false];
        }
        ['record' => $record, 'owner' => $owner] = $found->getValue();
        $places = [];
        foreach ($owner === PlexmatchOwner::App && $record?->state === PlexmatchState::Written ? $record->lines : [] as $line) {
            $places[PathNormalizer::join($titlePath, $line->path)] = $line->place();
        }

        return ['places' => $places, 'foreign' => $owner === PlexmatchOwner::SomeoneElse];
    }
}
