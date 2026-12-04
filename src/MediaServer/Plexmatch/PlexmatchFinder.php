<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Finds the app's `.plexmatch` in a folder.
 *
 * A folder that Sonarr or a person moved whole took its file along, and the record still names the
 * old folder. The bytes say it is the same file, where the old folder is known to hold none anymore.
 * A copy beside the original is someone else's, and so is one while the original's disk is away. The
 * bytes of an emptied file say nothing, so the series has to be the one it was emptied for.
 */
class PlexmatchFinder
{
    public function __construct(
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchDisk $disk,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Whose the file in a folder is, and the record of one the app wrote, whose folder may be the one
     * it was in before. {@see follow()} writes that down.
     *
     * @return Result<array{record: PlexmatchRecord|null, owner: PlexmatchOwner}>
     */
    public function at(string $folder): Result
    {
        $found = $this->records->find($folder);
        if ($found->isFailure()) {
            return $found;
        }
        $record = $found->getValue();
        $owner = $this->disk->owner($folder, $record);
        if ($owner->isFailure()) {
            return $owner;
        }
        if ($record === null && $owner->getValue() === PlexmatchOwner::SomeoneElse) {
            $moved = $this->movedHere($folder);
            if ($moved->isFailure()) {
                return $moved;
            }
            if ($moved->getValue() instanceof PlexmatchRecord) {
                return Result::successWithArray(['record' => $moved->getValue(), 'owner' => PlexmatchOwner::App], '', LogLevel::Debug);
            }
        }

        return Result::successWithArray(['record' => $record, 'owner' => $owner->getValue()], '', LogLevel::Debug);
    }

    /** The record, once it names the folder the file is in. */
    public function follow(PlexmatchRecord $record, string $folder): PlexmatchRecord
    {
        if ($record->folder !== $folder) {
            $this->records->move($record->folder, $folder)->log($this->resultHandler, __METHOD__);
        }

        return $record->in($folder);
    }

    /** @return Result<PlexmatchRecord|null> */
    private function movedHere(string $folder): Result
    {
        $hash = $this->disk->hash($folder);
        if ($hash->isFailure()) {
            return $hash;
        }
        $same = match ($hash->getValue()) {
            ''                                             => Result::successWithArray([], '', LogLevel::Debug),
            PlexmatchText::hash(PlexmatchText::EMPTY)      => $this->records->ofTitlesAt([rtrim(PathNormalizer::normalize($folder), '/')]),
            default                                        => $this->records->withHash($hash->getValue()),
        };
        if ($same->isFailure()) {
            return $same;
        }
        foreach ($same->getValue() as $record) {
            if ($record->wrote($hash->getValue()) && (PathNormalizer::equalsOnDisk($record->folder, $folder) || $this->disk->knownWithoutFile($record->folder))) {
                return Result::successWithObject($record, '', LogLevel::Debug);
            }
        }

        /** @var Result<PlexmatchRecord|null> */
        return Result::success('Tabularr wrote no such file.', LogLevel::Debug);
    }
}
