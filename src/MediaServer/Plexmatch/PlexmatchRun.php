<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Config\Model\PathMapper;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\NewTitleReads;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;

/**
 * Writes or removes the `.plexmatch` of one series after another. One run uses one of these.
 *
 * Plex keeps what a deleted file said, so a removal empties the file, has Plex read that, and only
 * then deletes it. One Plex could not be asked about stays empty until the next run.
 */
class PlexmatchRun
{
    public function __construct(
        private readonly PlexmatchRunOptions $options,
        private readonly PlexmatchDecider $decider,
        private readonly PlexmatchPlaces $places,
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchSeriesRepository $series,
        private readonly PlexmatchDisk $disk,
        private readonly PlexmatchFinder $finder,
        private readonly MetadataMergeService $merge,
        private readonly PlexmatchWatchHistory $history,
        private readonly PlexmatchWait $wait,
        private readonly MediaServerSync $sync,
        private readonly ResultHandler $resultHandler,
        private readonly SeriesWriters $writers,
        private readonly PlexmatchNoLineRepository $noLines,
        private readonly NewTitleReads $reads,
    ) {}

    public function write(string $titlePath): PlexmatchResult
    {
        return $this->claimed(SeriesWriters::WRITE_PLEXMATCH, $titlePath, fn(): PlexmatchResult => $this->writeSeries($titlePath));
    }

    public function remove(string $titlePath): PlexmatchResult
    {
        return $this->claimed(SeriesWriters::REMOVE_PLEXMATCH, $titlePath, fn(): PlexmatchResult => $this->removeSeries($titlePath));
    }

    /**
     * Holds the series while it is worked on, so no other task moves its marks meanwhile.
     *
     * @param callable(): PlexmatchResult $work
     */
    private function claimed(string $task, string $titlePath, callable $work): PlexmatchResult
    {
        if ($this->options->dryRun) {
            return $work();
        }
        $claim = $this->writers->claim($task, [$titlePath])->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure()) {
            return $claim->isRuntimeFailure() ? PlexmatchResult::refused(PlexmatchRefusal::Busy)->withDetails([ReaderMessage::of($claim)]) : PlexmatchResult::failed($claim);
        }
        try {
            return $work();
        } finally {
            $claim->getValue()->release();
        }
    }

    private function writeSeries(string $titlePath): PlexmatchResult
    {
        $found = $this->look($titlePath);
        if ($found->isFailure()) {
            return PlexmatchResult::failed($found);
        }
        ['series' => $series, 'record' => $record, 'owner' => $owner] = $found->getValue();
        if ($series === null) {
            return PlexmatchResult::refused(PlexmatchRefusal::NotSeries);
        }
        if ($owner === PlexmatchOwner::SomeoneElse) {
            return $this->someoneElses($record);
        }
        $found = $this->places($series, $titlePath);
        if ($found instanceof PlexmatchResult) {
            return $found;
        }
        ['places' => $places, 'listed' => $listed] = $found;
        if ($places !== [] && !$this->options->dryRun) {
            $series = $this->current($this->readAsAScanWould($series, $listed));
        }
        $decided = $this->decider->decide($series, $places)->log($this->resultHandler, __METHOD__);
        if ($decided->isFailure()) {
            return PlexmatchResult::failed($decided);
        }
        $decision = $decided->getValue();
        $plan = $decision->plan;
        $this->rememberNoLine($series->id, $places, $decision);
        if ($decision->refusal !== null || $plan === null) {
            $refused = PlexmatchResult::refused($decision->refusal ?? PlexmatchRefusal::NoLines, $decision->orderName)->withNoLine($plan?->noLine())->withDetails($plan === null ? [] : self::planDetails($plan, 0));

            return $record === null ? $refused : $refused->withDetails(['Its .plexmatch by Tabularr is still there. Remove .plexmatch Files takes it away.']);
        }

        $text = PlexmatchText::of($plan->lines);
        // A run that was ended in between left a file that may hold either lines, so it is written again.
        $before = $owner === PlexmatchOwner::App && $record?->state === PlexmatchState::Written && $record->isSettled() ? $record->lines : [];
        if ($record !== null && $before !== [] && PlexmatchText::of($before) === $text) {
            return $record->readOwed && $this->options->refresh ? $this->readWritten($series, $places, $titlePath, $record) : PlexmatchResult::refused(PlexmatchRefusal::Current);
        }
        $moves = self::changed($before, $plan);
        $details = self::planDetails($plan, $moves);
        if ($this->options->dryRun) {
            return PlexmatchResult::would(self::summary($plan, $before, $moves, true), $details, $text);
        }
        $blocked = $this->beforeChange($places, $record);
        if ($blocked !== null) {
            return $blocked;
        }
        $now = new PlexmatchRecord($titlePath, $series->id, PlexmatchState::Written, PlexmatchText::hash($text), $plan->lines, $decision->order, true);
        $stopped = $this->replace($titlePath, $text, $now, $record);
        if ($stopped !== null) {
            return $stopped;
        }
        $expected = [];
        foreach ($plan->lines as $line) {
            $expected[$line->path] = $line->place();
        }
        foreach ($before as $line) {
            if (!isset($expected[$line->path]) && isset($plan->ownPlaces[$line->path])) {
                $expected[$line->path] = $plan->ownPlaces[$line->path];
            }
        }
        $done = PlexmatchResult::done(self::summary($plan, $before, $moves, false), $details, $text);
        if (!$this->options->refresh) {
            return $done->withDetails(['Plex reads the file at its next scan.', ...($this->options->saveWatchHistory ? [NameMark::fromStars('Watch history was saved, and *Restore Watch History* puts it back after that.')] : [])]);
        }

        return $done->withDetails($this->settle($series, $places, $titlePath, $expected, $now));
    }

    /**
     * Where Plex shows the series, or, for a series no Plex server lists yet, such as one Sonarr just
     * imported, each Plex library whose own folder holds the series folder, in the order it gives a
     * series it adds. Plex's first library scan of the folder then adds the series and places every
     * episode by its line.
     *
     * @return array{places: list<PlexmatchPlace>, listed: bool}|PlexmatchResult the places, with whether a
     *         Plex server lists the series there, or why there are none to be had
     */
    private function places(PlexmatchSeries $series, string $titlePath): array|PlexmatchResult
    {
        $held = $this->places->of($series->id)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return PlexmatchResult::failed($held);
        }
        if ($held->getValue()['places'] !== []) {
            return ['places' => $held->getValue()['places'], 'listed' => true];
        }
        $covering = $this->places->covering($series->id, $titlePath)->log($this->resultHandler, __METHOD__);

        return $covering->isFailure() ? PlexmatchResult::failed($covering) : ['places' => $covering->getValue(), 'listed' => false];
    }

    /**
     * Remembers for the series' card why a live run found no line, or forgets what was remembered
     * when the run decided otherwise. It only adds to the card, so a failure is logged and the run
     * goes on, and a dry run changes nothing.
     *
     * @param list<PlexmatchPlace> $places
     */
    private function rememberNoLine(int $titleId, array $places, PlexmatchDecision $decision): void
    {
        if ($this->options->dryRun) {
            return;
        }
        $cause = $decision->refusal === PlexmatchRefusal::NoLines ? $decision->plan?->noLine() : null;
        if ($cause === null) {
            $this->noLines->forget($titleId)->log($this->resultHandler, __METHOD__);

            return;
        }
        $keys = array_values(array_unique(array_map(static fn(PlexmatchPlace $place): string => $place->connection->id, $places)));
        $this->noLines->remember($titleId, $keys, $cause, $decision->orderName)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The series once Tabularr has read its folder as a library scan reads a series it finds, for a
     * series no Plex server lists yet or no scan has read yet, as one Sonarr just imported, whose run
     * the import trigger starts before any scan. Sonarr imports the files of a series one by one and
     * starts a run for each, so the first run is handed one file while the others are on the disk
     * already, and Plex places an episode only when it adds it. Reading every file of the folder
     * first lets that run write every line before Plex's first library scan of the folder. The
     * metadata providers are read only for a series no scan has read. See {@see NewTitleReads}.
     */
    private function readAsAScanWould(PlexmatchSeries $series, bool $listed): PlexmatchSeries
    {
        if ($listed && !$series->readByNoScan) {
            return $series;
        }
        $this->reads->read($series->titlePath, $series->readByNoScan);
        $again = $this->decider->series($series->id)->log($this->resultHandler, __METHOD__);

        return $again->isSuccess() && $again->getValue() instanceof PlexmatchSeries ? $again->getValue() : $series;
    }

    /**
     * The series once the episode map has judged its files. A run right after an import comes before
     * the scan that merges the series.
     */
    private function current(PlexmatchSeries $series): PlexmatchSeries
    {
        $judged = $series->tmdbFits === null ? null : $this->decider->judged($series)->log($this->resultHandler, __METHOD__);
        if ($judged === null || $judged->isFailure() || $judged->getValue()) {
            return $series;
        }
        $this->merge->mergeTitles([$series->id])->log($this->resultHandler, __METHOD__);
        $again = $this->decider->series($series->id)->log($this->resultHandler, __METHOD__);

        return $again->isSuccess() && $again->getValue() instanceof PlexmatchSeries ? $again->getValue() : $series;
    }

    /**
     * Has Plex read a file an earlier run wrote and did not see read.
     *
     * @param list<PlexmatchPlace> $places
     */
    private function readWritten(PlexmatchSeries $series, array $places, string $titlePath, PlexmatchRecord $record): PlexmatchResult
    {
        if ($this->options->dryRun) {
            return PlexmatchResult::would('Would have Plex read the file', []);
        }
        $blocked = $this->beforeChange($places, $record);
        if ($blocked !== null) {
            return $blocked;
        }
        $expected = [];
        foreach ($record->lines as $line) {
            $expected[$line->path] = $line->place();
        }

        return PlexmatchResult::done('Asked Plex to read the file', $this->settle($series, $places, $titlePath, $expected, $record));
    }

    /**
     * @param list<PlexmatchPlace> $places
     * @param array<string, string> $expected
     * @return list<string>
     */
    private function settle(PlexmatchSeries $series, array $places, string $titlePath, array $expected, PlexmatchRecord $record): array
    {
        $read = $this->read($series, $places, $titlePath, $expected, true);
        if ($read['placed']) {
            $this->records->save($record->read())->log($this->resultHandler, __METHOD__);
        }

        return $read['details'];
    }

    private function removeSeries(string $titlePath): PlexmatchResult
    {
        $found = $this->look($titlePath);
        if ($found->isFailure()) {
            return PlexmatchResult::failed($found);
        }
        ['series' => $series, 'record' => $record, 'owner' => $owner] = $found->getValue();
        if ($series === null) {
            return PlexmatchResult::refused(PlexmatchRefusal::NotSeries);
        }
        if ($owner === PlexmatchOwner::SomeoneElse) {
            return $this->someoneElses($record);
        }
        if ($record === null) {
            return PlexmatchResult::refused(PlexmatchRefusal::NoneWritten);
        }
        // Only a run that asks Plex sees it read the empty file, and Plex keeps what a file deleted
        // before that said, so a run that asks no server leaves an emptied file as it is.
        if ($record->state === PlexmatchState::Emptied && !$this->options->refresh) {
            return PlexmatchResult::refused(PlexmatchRefusal::WaitsForARefresh);
        }
        $files = CountFormatter::withNoun(count($record->lines), 'file', 'files');
        if ($this->options->dryRun) {
            return PlexmatchResult::would('Would remove the file', ['Plex shows ' . $files . ' by their own numbers again.', ...self::lost(count($record->lines))]);
        }
        $found = $this->places->of($series->id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure() && $this->options->saveWatchHistory) {
            // The watch history cannot be saved, and an emptied file moves it at Plex's next scan.
            return PlexmatchResult::failed($found);
        }
        $places = $found->isSuccess() ? $found->getValue()['places'] : [];
        $asked = $places !== [] || ($found->isSuccess() && $found->getValue()['gone']);
        $blocked = $this->beforeChange($places, $record);
        if ($blocked !== null) {
            return $blocked;
        }
        $stopped = $this->replace($titlePath, PlexmatchText::EMPTY, new PlexmatchRecord($titlePath, $series->id, PlexmatchState::Emptied, PlexmatchText::hash(PlexmatchText::EMPTY), $record->lines, $record->order), $record);
        if ($stopped !== null) {
            return $stopped;
        }
        if (!$asked || !$this->options->refresh) {
            return PlexmatchResult::done($this->options->refresh ? 'Emptied the file, which the next run deletes' : 'Emptied the file, which a run that has Plex scan the series deletes', [$asked
                ? 'Plex reads the empty file at its next scan.'
                : ($found->isFailure() ? $found->getMessage() : 'No Plex server could be asked.') . ' The file stays empty, because Plex keeps what a deleted one said.']);
        }
        $own = $this->ownPlaces($series);
        if ($own->isFailure()) {
            return PlexmatchResult::failed($own);
        }
        $expected = [];
        foreach ($record->lines as $line) {
            if (isset($own->getValue()[$line->path])) {
                $expected[$line->path] = $own->getValue()[$line->path];
            }
        }
        $read = $this->read($series, $places, $titlePath, $expected, false);
        if (!$read['placed']) {
            return PlexmatchResult::done('Emptied the file, which the next run deletes', $read['details']);
        }
        $deleted = $this->disk->deleteEmptied($titlePath)->log($this->resultHandler, __METHOD__);
        $forgotten = $deleted->isFailure() ? $deleted : $this->records->forget($titlePath)->log($this->resultHandler, __METHOD__);

        return $forgotten->isFailure()
            ? PlexmatchResult::failed($forgotten)
            : PlexmatchResult::done('Removed the file', ['Plex shows ' . $files . ' by their own numbers again.', ...self::lost(count($record->lines)), ...$read['details']]);
    }

    /**
     * Replaces the file's bytes, and why it did not. The file is looked at again first, because
     * saving the watch history of a large run takes minutes, and so is the record, because another
     * run may have written the file since. The record says both what it held and what it will, so a
     * run that ends in between leaves a file that is still known.
     */
    private function replace(string $titlePath, string $text, PlexmatchRecord $now, ?PlexmatchRecord $before): ?PlexmatchResult
    {
        $still = $this->records->find($titlePath)->log($this->resultHandler, __METHOD__);
        if ($still->isFailure()) {
            return PlexmatchResult::failed($still);
        }
        $kept = $still->getValue();
        if (($kept instanceof PlexmatchRecord ? $kept->hash : '') !== ($before->hash ?? '')) {
            return PlexmatchResult::failed(Result::runtimeFailure('Another task changed its .plexmatch meanwhile.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class)));
        }
        $owner = $this->disk->owner($titlePath, $before)->log($this->resultHandler, __METHOD__);
        if ($owner->isFailure()) {
            return PlexmatchResult::failed($owner);
        }
        if ($owner->getValue() === PlexmatchOwner::SomeoneElse) {
            return $this->someoneElses($before);
        }
        $begun = $this->records->save($now->replacing($before->hash ?? ''))->log($this->resultHandler, __METHOD__);
        if ($begun->isFailure()) {
            return PlexmatchResult::failed($begun);
        }
        $written = $this->disk->write($titlePath, $text)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->records->putBack($titlePath, $before)->log($this->resultHandler, __METHOD__);

            return PlexmatchResult::failed($written);
        }
        $saved = $this->records->save($now)->log($this->resultHandler, __METHOD__);

        return $saved->isFailure() ? PlexmatchResult::failed($saved) : null;
    }

    /** @return Result<array{series: PlexmatchSeries|null, record: PlexmatchRecord|null, owner: PlexmatchOwner}> */
    private function look(string $titlePath): Result
    {
        $series = $this->decider->seriesAt($titlePath)->log($this->resultHandler, __METHOD__);
        if ($series->isFailure()) {
            return $series;
        }
        $found = $series->getValue();
        if (!$found instanceof PlexmatchSeries) {
            return Result::successWithArray(['series' => null, 'record' => null, 'owner' => PlexmatchOwner::Nobody], '', LogLevel::Debug);
        }
        $file = $this->finder->at($titlePath)->log($this->resultHandler, __METHOD__);
        if ($file->isFailure()) {
            return $file;
        }
        ['record' => $record, 'owner' => $owner] = $file->getValue();
        if ($record !== null && !$this->options->dryRun) {
            $record = $this->finder->follow($record, $titlePath);
        }

        return Result::successWithArray(['series' => $found, 'record' => $record, 'owner' => $owner], '', LogLevel::Debug);
    }

    /** A file someone else wrote or changed is theirs from then on, so the app forgets it. */
    private function someoneElses(?PlexmatchRecord $record): PlexmatchResult
    {
        if ($record !== null && !$this->options->dryRun) {
            $forgotten = $this->records->forget($record->folder)->log($this->resultHandler, __METHOD__);
            if ($forgotten->isFailure()) {
                return PlexmatchResult::failed($forgotten);
            }
        }

        return PlexmatchResult::refused(PlexmatchRefusal::SomeoneElses);
    }

    /**
     * Saves the watch history where the run was asked to, and why the series is left as it is when
     * that cannot be done. Where Plex may have read a file of an earlier run since, that run's save
     * is the one to put back.
     *
     * @param list<PlexmatchPlace> $places
     */
    private function beforeChange(array $places, ?PlexmatchRecord $record): ?PlexmatchResult
    {
        if (!$this->options->saveWatchHistory) {
            return null;
        }
        // A series a library does not list yet has no watch history there to save.
        foreach (array_filter($places, static fn(PlexmatchPlace $place): bool => $place->show->isListed()) as $place) {
            if ($this->options->refresh && !PlexmatchWatchHistory::allowed($place->connection)) {
                return PlexmatchResult::refused(PlexmatchRefusal::WatchHistoryNotAllowed, $place->connection->name);
            }
            if ($record !== null && $record->owesRead() && $this->history->useSaveBefore($place->connection, $place->show->remoteId, $record->writtenAt)) {
                continue;
            }
            $saved = $this->history->save($place->connection, $place->show->remoteId);
            if ($saved->isFailure()) {
                return PlexmatchResult::failed($saved);
            }
        }

        return null;
    }

    /**
     * Has every server read the folder, waits for it, and puts the watch history back.
     *
     * @param list<PlexmatchPlace> $places
     * @param array<string, string> $expected The place each file is to be at, by its path in the series folder.
     * @return array{placed: bool, details: list<string>}
     */
    private function read(PlexmatchSeries $series, array $places, string $titlePath, array $expected, bool $needsMatch): array
    {
        $details = [];
        $all = true;
        foreach ($places as $place) {
            if (!$place->show->isListed()) {
                $all = false;
                $details[] = $this->scanNotListed($place, $titlePath);
                continue;
            }
            $before = $place->reader->episodes($place->connection, $place->baseUrl, $place->show->remoteId)->log($this->resultHandler, __METHOD__);
            $folder = self::serverFolder($place, $titlePath, $before->isSuccess() ? array_map(strval(...), array_keys($before->getValue())) : []);
            $asked = $place->reader->scanFolder($place->connection, $place->baseUrl, $place->library->key, $folder)->log($this->resultHandler, __METHOD__);
            $onServer = [];
            foreach ($expected as $path => $number) {
                $onServer[$folder . '/' . $path] = $number;
            }
            if (!$needsMatch && $before->isSuccess()) {
                // A file that left the series since has no number to go back to.
                $onServer = array_intersect_key($onServer, $before->getValue());
            }
            $seen = $asked->isFailure() || $asked->getValue() === false ? ['placed' => false, 'unmatched' => 0] : $this->wait->until(function () use ($place): ?array {
                $episodes = $place->reader->episodes($place->connection, $place->baseUrl, $place->show->remoteId);

                return $episodes->isSuccess() ? $episodes->getValue() : null;
            }, $onServer, $needsMatch);
            if (!$seen['placed']) {
                $all = false;
                $details[] = $place->connection->name . ' has not read the file yet. It reads it at its next scan.' . ($this->options->saveWatchHistory ? NameMark::fromStars(' The watch history is saved, and *Restore Watch History* puts it back after that.') : '');
                continue;
            }
            if ($needsMatch && $seen['unmatched'] > 0) {
                $details[] = sprintf('%s no episode for %s yet.', $place->connection->name . ' has', CountFormatter::withNoun($seen['unmatched'], 'file', 'files'));
            }
            // A file at another number is another item of the server, which the app learns here.
            $stats = $this->sync->syncConnection($place->connection, new MediaServerSyncRequest(), [$titlePath]);
            if ($this->options->saveWatchHistory) {
                $put = $stats->getPagesFailed() > 0 ? NameMark::fromStars('The watch history is saved, and *Restore Watch History* puts it back.') : $this->history->putBack($place->connection, $series->id, $place->show->remoteId);
                $details = [...$details, ...($put === '' ? [] : [$put]), ...$this->history->leftOut($place->connection)];
            }
        }

        return ['placed' => $all, 'details' => array_values(array_unique($details))];
    }

    /**
     * Asks a library that does not list the series yet for a library scan of the series folder, which
     * adds the series and places each episode by its line. Plex answers before it has done so, and no
     * series is there to wait on, so the file keeps its owed read, and the next run that asks Plex
     * sees it read.
     */
    private function scanNotListed(PlexmatchPlace $place, string $titlePath): string
    {
        $candidates = (new PathMapper($place->connection->pathMappings))->toRemoteCandidates($titlePath);
        $folder = rtrim($place->library->holdsFolder($candidates) ?? $candidates[0], '/');
        $asked = $place->reader->scanFolder($place->connection, $place->baseUrl, $place->library->key, $folder)->log($this->resultHandler, __METHOD__);

        return $asked->isSuccess() && $asked->getValue() === true
            ? $place->connection->name . ' does not list the series yet. It was asked to scan the series folder, which adds the series and places each episode at the number its line gives.'
            : $place->connection->name . ' does not list the series yet, and places each episode at the number its line gives when it adds the series at its next scan.';
    }

    /**
     * The server's own name of the series folder, the one its files lie in where several mappings fit.
     *
     * @param list<string> $files
     */
    private static function serverFolder(PlexmatchPlace $place, string $titlePath, array $files): string
    {
        $candidates = array_map(static fn(string $path): string => rtrim($path, '/'), (new PathMapper($place->connection->pathMappings))->toRemoteCandidates($titlePath));

        return array_find($candidates, static fn(string $folder): bool => array_any($files, static fn(string $file): bool => str_starts_with($file, $folder . '/'))) ?? $candidates[0];
    }

    /** @return Result<array<string, string>> the number each file's name states, by path */
    private function ownPlaces(PlexmatchSeries $series): Result
    {
        $files = $this->series->files($series)->log($this->resultHandler, __METHOD__);
        if ($files->isFailure()) {
            return $files;
        }
        $own = [];
        foreach ($files->getValue() as $file) {
            if ($file->named && count($file->ownPlaces) === 1) {
                $own[$file->path] = $file->ownPlaces[0];
            }
        }

        return Result::successWithArray($own, '', LogLevel::Debug);
    }

    /**
     * How many of the series' files are told another number than before. A line whose file is gone
     * changes nothing.
     *
     * @param list<PlexmatchLine> $before
     */
    private static function changed(array $before, PlexmatchPlan $plan): int
    {
        $was = [];
        foreach ($before as $line) {
            $was[$line->path] = $line->place();
        }
        $count = 0;
        foreach ($plan->lines as $line) {
            $count += ($was[$line->path] ?? '') === $line->place() ? 0 : 1;
            unset($was[$line->path]);
        }

        return $count + count(array_intersect_key($was, array_flip($plan->files)));
    }

    /** @param list<PlexmatchLine> $before */
    private static function summary(PlexmatchPlan $plan, array $before, int $moves, bool $would): string
    {
        return $before !== []
            ? ($would ? 'Would change ' : 'Changed ') . CountFormatter::withNoun($moves, 'line', 'lines')
            : ($would ? 'Would write ' : 'Wrote ') . CountFormatter::withNoun(count($plan->lines), 'line', 'lines') . ' for ' . CountFormatter::withNoun(count($plan->files), 'file', 'files');
    }

    /** @return list<string> */
    private static function planDetails(PlexmatchPlan $plan, int $moves): array
    {
        $details = [];
        if ($plan->doubles > 0) {
            $details[] = sprintf('%s no line for holding several episodes, because a line can name only one. Plex shows them as before.', CountFormatter::withNoun($plan->doubles, 'file gets', 'files get'));
        }
        if ($plan->unsure > 0) {
            $details[] = sprintf(NameMark::fromStars('%s no line for want of a sure episode in this order. Compare, on the *Order* tab, is where you say which it is.'), CountFormatter::withNoun($plan->unsure, 'file gets', 'files get'));
        }
        if ($plan->taken > 0) {
            $details[] = sprintf('%s no line, because another file has the number of the episode.', CountFormatter::withNoun($plan->taken, 'file gets', 'files get'));
        }
        if ($plan->notListed > 0) {
            $details[] = sprintf('%s no line, because Plex\'s list of the order has the episode at no number or at more than one.', CountFormatter::withNoun($plan->notListed, 'file gets', 'files get'));
        }
        if ($plan->right > 0) {
            $details[] = CountFormatter::withNoun($plan->right, 'file is right by its name.', 'files are right by their names.');
        }

        return [...$details, ...self::lost($moves)];
    }

    /** @return list<string> */
    private static function lost(int $moves): array
    {
        return $moves < 1 ? [] : [sprintf('%s to another season or number in Plex. Posters and locks set by hand on those episodes are lost.', CountFormatter::withNoun($moves, 'file moves', 'files move'))];
    }
}
