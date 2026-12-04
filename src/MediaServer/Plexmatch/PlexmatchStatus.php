<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Says what a series' `.plexmatch` of the app holds and which files it misses, from the library
 * alone. No server is asked, and no file is read but one whose record names another folder.
 */
class PlexmatchStatus
{
    public function __construct(
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchDecider $decider,
        private readonly PlexmatchReaders $readers,
        private readonly PlexmatchFinder $finder,
    ) {}

    /** @return Result<array{record: PlexmatchRecord, missing: list<string>}|null> null where the app wrote none */
    public function of(int $titleId): Result
    {
        $series = $this->decider->series($titleId);
        if ($series->isFailure()) {
            return $series;
        }
        $found = $series->getValue() instanceof PlexmatchSeries ? $this->record($series->getValue()) : $series;
        if ($found->isFailure()) {
            return $found;
        }
        $record = $found->getValue();
        if (!$record instanceof PlexmatchRecord || !$series->getValue() instanceof PlexmatchSeries) {
            /** @var Result<array{record: PlexmatchRecord, missing: list<string>}|null> */
            return Result::success('Tabularr wrote no .plexmatch here.', LogLevel::Debug);
        }
        $missing = $record->state === PlexmatchState::Written ? $this->missing($series->getValue(), $record) : Result::successWithArray([], '', LogLevel::Debug);

        return $missing->isFailure() ? $missing : Result::successWithArray(['record' => $record, 'missing' => $missing->getValue()], '', LogLevel::Debug);
    }

    /**
     * The record of the file in the series folder. One written for another folder counts where the
     * file was seen to have come along.
     *
     * @return Result<mixed>
     */
    private function record(PlexmatchSeries $series): Result
    {
        $here = $this->records->find($series->titlePath);
        if ($here->isFailure() || $here->getValue() instanceof PlexmatchRecord) {
            return $here;
        }
        $elsewhere = $this->records->ofTitle($series->id);
        if ($elsewhere->isFailure() || $elsewhere->getValue() === []) {
            return $elsewhere->isFailure() ? $elsewhere : $here;
        }
        $file = $this->finder->at($series->titlePath);
        if ($file->isFailure()) {
            return $file;
        }
        $record = $file->getValue()['record'];

        return $record === null ? $here : Result::successWithObject($record, '', LogLevel::Debug);
    }

    /** @return Result<list<string>> the files that would get a line now and have none */
    private function missing(PlexmatchSeries $series, PlexmatchRecord $record): Result
    {
        $reader = $this->readers->services()[0] ?? null;
        if ($reader === null) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $decision = $this->decider->planFor($series, $record->order, $reader->tmdbOrder($record->order));
        if ($decision->isFailure()) {
            return $decision;
        }
        $named = array_map(static fn(PlexmatchLine $line): string => $line->path, $record->lines);
        $wanted = array_map(static fn(PlexmatchLine $line): string => $line->path, $decision->getValue()->plan->lines ?? []);

        return Result::successWithArray(array_values(array_diff($wanted, $named)), '', LogLevel::Debug);
    }
}
