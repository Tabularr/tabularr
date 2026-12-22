<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;

/**
 * Takes the app's `.plexmatch` along when the app moves a whole series folder.
 *
 * The new folder gets the file before the first video is in it, so Plex never reads the folder
 * without it. The old folder keeps its own until no video is left there, so a run that stops
 * partway leaves both right, and the next run goes on from there. A file that is not the app's stays.
 */
class PlexmatchCarry
{
    public function __construct(
        private readonly PlexmatchFinder $finder,
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchDecider $decider,
        private readonly PlexmatchSeriesRepository $series,
        private readonly PlexmatchDisk $disk,
        private readonly TitlePathResolver $titlePaths,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The series folders these moves take whole and whose file is the app's, by the old folder.
     *
     * @param list<array{oldPath: string, newPath: string}> $moves Every file of the run.
     * @param list<string> $links The folder links the run moves as links.
     * @return array<string, PlexmatchFolderMove>
     */
    public function plan(array $moves, array $links): array
    {
        $records = $this->records->all()->log($this->resultHandler, __METHOD__);
        if ($records->isFailure() || $records->getValue() === []) {
            return [];
        }

        return $this->planWithin($moves, $links);
    }

    /**
     * The folders that hold the app's file, which alone a move can take along, so a run whose plan is
     * read in pages asks {@see planWithin()} about the moves below each of them. None when the records
     * cannot be read.
     *
     * @return list<string>
     */
    public function recordFolders(): array
    {
        $records = $this->records->all()->log($this->resultHandler, __METHOD__);

        return $records->isFailure() ? [] : array_values(array_map(static fn(PlexmatchRecord $record): string => $record->folder, $records->getValue()));
    }

    /**
     * {@see plan()} for moves a caller already read below the folders of {@see recordFolders()}.
     *
     * @param list<array{oldPath: string, newPath: string}> $moves
     * @param list<string> $links
     * @return array<string, PlexmatchFolderMove>
     */
    public function planWithin(array $moves, array $links): array
    {
        /** @var array<string, array<string, string>> $byFolder the new path of each file, by its path in its title folder */
        $byFolder = [];
        foreach ($moves as $move) {
            $folder = $this->titlePaths->getTitlePath($move['oldPath']);
            $below = $folder === '' ? '' : PlexmatchSeriesRepository::below($folder, $move['oldPath']);
            if ($below !== '') {
                $byFolder[$folder][$below] = PathNormalizer::normalize($move['newPath']);
            }
        }
        $found = [];
        foreach ($byFolder as $folder => $files) {
            $folder = (string) $folder;
            $to = self::destination($files);
            if ($to === '' || PathNormalizer::equalsOnDisk($to, $folder) || !$this->takesItsFile($folder, $to, $files)) {
                continue;
            }
            $found[$folder] = new PlexmatchFolderMove($folder, $to, array_any($links, static fn(string $link): bool => PathNormalizer::isAncestorOrEqualOnDisk($link, $folder)));
        }

        return $found;
    }

    /**
     * Puts the file into the new folder, before the first video goes there.
     *
     * @return Result<list<string>> the folders that were made
     */
    public function begin(PlexmatchFolderMove $move): Result
    {
        if ($move->byLink) {
            return Result::successWithArray([], 'The link takes the file along.', LogLevel::Debug);
        }
        $old = $this->finder->at($move->from);
        $new = $old->isFailure() ? $old : $this->finder->at($move->to);
        if ($new->isFailure()) {
            return Result::fileSystemFailure($new->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $record = $old->getValue()['record'];
        if ($record === null || $old->getValue()['owner'] !== PlexmatchOwner::App) {
            return Result::successWithArray([], 'The .plexmatch is no longer Tabularr\'s.', LogLevel::Debug);
        }
        if (!$this->isFree($move->to, $new->getValue()['owner'])) {
            return Result::successWithArray([], 'The new folder holds another series or a .plexmatch of another program.', LogLevel::Debug);
        }
        $record = $this->finder->follow($record, $move->from);
        $lines = $record->lines;
        $held = $new->getValue()['record'];
        if ($held !== null && $new->getValue()['owner'] === PlexmatchOwner::App) {
            // An earlier run moved some of the files.
            $named = array_map(static fn(PlexmatchLine $line): string => $line->path, $lines);
            $lines = [...$lines, ...array_values(array_filter($held->lines, static fn(PlexmatchLine $line): bool => !in_array($line->path, $named, true)))];
            usort($lines, static fn(PlexmatchLine $a, PlexmatchLine $b): int => strnatcmp($a->path, $b->path));
        }
        $text = $record->state === PlexmatchState::Emptied ? PlexmatchText::EMPTY : PlexmatchText::of($lines);
        $made = $this->disk->makeFolder($move->to);
        $kept = $made->isFailure() ? $made : $this->replace($text, new PlexmatchRecord($move->to, $record->titleId, $record->state, PlexmatchText::hash($text), $lines, $record->order, $record->readOwed, $record->writtenAt), $held);
        if ($kept->isFailure()) {
            return Result::fileSystemFailure($kept->getMessage())->withCause($kept)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(array_values(array_filter($made->getValue(), is_string(...))), 'The .plexmatch is in "' . $move->to . '", before the videos.', LogLevel::Verbose)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes the old folder's file away once no video is left there and the library has none there,
     * after the run's last move and before any server is told. Nothing of the new folder stays where
     * no file arrived.
     *
     * @param list<array{oldPath: string, newPath: string}> $moved The files that are at their new path.
     * @param list<string> $made The folders {@see begin()} made.
     */
    public function finish(PlexmatchFolderMove $move, array $moved, array $made): void
    {
        $arrived = array_values(array_filter($moved, static fn(array $one): bool => PlexmatchSeriesRepository::below($move->from, $one['oldPath']) !== ''));
        $new = $this->finder->at($move->to)->log($this->resultHandler, __METHOD__);
        if ($new->isFailure()) {
            return;
        }
        ['record' => $record, 'owner' => $owner] = $new->getValue();
        if ($record === null || $owner !== PlexmatchOwner::App) {
            if ($record !== null && $owner === PlexmatchOwner::SomeoneElse) {
                $this->records->forget($record->folder)->log($this->resultHandler, __METHOD__);
            }

            return;
        }
        if ($arrived === []) {
            if (!$move->byLink && !$this->holdsVideo($move->to)) {
                $this->takeAway($move->to)->log($this->resultHandler, __METHOD__);
                array_map($this->disk->dropEmptyFolder(...), array_reverse($made));
            }

            return;
        }
        $record = $this->finder->follow($record, $move->to);
        $this->nameAsLanded($move, $record, $arrived);
        $old = $move->byLink ? null : $this->finder->at($move->from)->log($this->resultHandler, __METHOD__);
        if ($old !== null && $old->isSuccess() && $old->getValue()['record'] !== null && $old->getValue()['owner'] === PlexmatchOwner::App && !$this->holdsVideo($move->from)) {
            $this->takeAway($move->from)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Deletes a file of the app's in a folder that holds no video. No server is asked, because it
     * has no file there that the lines could be about.
     *
     * @return Result<int>
     */
    public function takeAway(string $folder): Result
    {
        $found = $this->records->find($folder);
        $record = $found->isSuccess() ? $found->getValue() : null;
        if ($record === null) {
            return $found->isFailure() ? Result::databaseFailure($found->getMessage())->withCategory(LogCategory::forClass(self::class)) : Result::successWithInt(0, '', LogLevel::Debug);
        }
        $emptied = $this->replace(PlexmatchText::EMPTY, new PlexmatchRecord($folder, $record->titleId, PlexmatchState::Emptied, PlexmatchText::hash(PlexmatchText::EMPTY), $record->lines, $record->order, false, $record->writtenAt), $record)->log($this->resultHandler, __METHOD__);
        if ($emptied->isFailure()) {
            return Result::fileSystemFailure($emptied->getMessage())->withCause($emptied)->withCategory(LogCategory::forClass(self::class));
        }
        $deleted = $this->disk->deleteEmptied($folder)->log($this->resultHandler, __METHOD__);

        return $deleted->isFailure()
            ? Result::fileSystemFailure($deleted->getMessage())->withCause($deleted)->withCategory(LogCategory::forClass(self::class))
            : $this->records->forget($folder);
    }

    /**
     * Replaces the file's bytes while its record says both what it held and what it will, so a run
     * that ends in between leaves a file that is still the app's.
     *
     * @return Result<int>
     */
    private function replace(string $text, PlexmatchRecord $now, ?PlexmatchRecord $before): Result
    {
        $begun = $this->records->save($now->replacing($before->hash ?? ''));
        if ($begun->isFailure()) {
            return $begun;
        }
        $written = $this->disk->write($now->folder, $text);
        if ($written->isFailure()) {
            $this->records->putBack($now->folder, $before)->log($this->resultHandler, __METHOD__);

            return Result::fileSystemFailure($written->getMessage())->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->records->save($now);
    }

    /**
     * The one folder every file keeps its place under, '' where there is none.
     *
     * @param array<string, string> $files
     */
    private static function destination(array $files): string
    {
        $folder = '';
        foreach ($files as $below => $newPath) {
            $tail = '/' . $below;
            $candidate = str_ends_with($newPath, $tail) ? substr($newPath, 0, -strlen($tail)) : '';
            if ($candidate === '' || ($folder !== '' && $candidate !== $folder)) {
                return '';
            }
            $folder = $candidate;
        }

        return $folder;
    }

    /**
     * Whether the app's file is in the old folder, every episode of the series there moves, and the
     * new folder is free of another series and of a file that is not the app's.
     *
     * @param array<string, string> $files
     */
    private function takesItsFile(string $from, string $to, array $files): bool
    {
        $old = $this->finder->at($from)->log($this->resultHandler, __METHOD__);
        if ($old->isFailure() || $old->getValue()['record'] === null || $old->getValue()['owner'] !== PlexmatchOwner::App) {
            return false;
        }
        if ($this->titlePaths->getTitlePath(PathNormalizer::join($to, PlexmatchText::FILE_NAME)) !== $to) {
            return false;
        }
        $series = $this->decider->seriesAt($from)->log($this->resultHandler, __METHOD__);
        $file = $this->finder->at($to)->log($this->resultHandler, __METHOD__);
        if ($series->isFailure() || !$series->getValue() instanceof PlexmatchSeries || $file->isFailure()) {
            return false;
        }
        if (!$this->isFree($to, $file->getValue()['owner'])) {
            return false;
        }
        $episodes = $this->series->files($series->getValue())->log($this->resultHandler, __METHOD__);

        return $episodes->isSuccess() && array_all($episodes->getValue(), static fn(PlexmatchSourceFile $file): bool => isset($files[$file->path]));
    }

    /**
     * Whether the new folder takes the file: one of the app's is there, or none and no video. A title
     * outlives its files, so one that is there without any is in nobody's way.
     */
    private function isFree(string $to, PlexmatchOwner $owner): bool
    {
        return $owner === PlexmatchOwner::App
            || ($owner === PlexmatchOwner::Nobody && ($this->disk->isMissing($to) || !$this->disk->holdsVideo($to)) && !$this->libraryHoldsVideo($to));
    }

    /** Whether a video is in a folder, or the library holds one there whose disk may be away. */
    private function holdsVideo(string $folder): bool
    {
        return $this->disk->holdsVideo($folder) || $this->libraryHoldsVideo($folder);
    }

    private function libraryHoldsVideo(string $folder): bool
    {
        $known = $this->series->holdsVideo($folder)->log($this->resultHandler, __METHOD__);

        return $known->isFailure() || $known->getValue();
    }

    /**
     * A name that was too long landed shorter, and its line names it as it is.
     *
     * @param list<array{oldPath: string, newPath: string}> $arrived
     */
    private function nameAsLanded(PlexmatchFolderMove $move, PlexmatchRecord $record, array $arrived): void
    {
        if ($record->state !== PlexmatchState::Written) {
            return;
        }
        $lines = $record->lines;
        foreach ($arrived as $one) {
            $was = PlexmatchSeriesRepository::below($move->from, $one['oldPath']);
            $is = PlexmatchSeriesRepository::below($move->to, $one['newPath']);
            if ($is !== '' && $is !== $was) {
                $lines = PlexmatchLine::moved($lines, $was, $is);
            }
        }
        if (PlexmatchLine::toJson($lines) === PlexmatchLine::toJson($record->lines)) {
            return;
        }
        $text = PlexmatchText::of($lines);
        $written = $this->replace($text, new PlexmatchRecord($move->to, $record->titleId, $record->state, PlexmatchText::hash($text), $lines, $record->order, $record->readOwed, $record->writtenAt), $record)->log($this->resultHandler, __METHOD__);
        if ($written->isSuccess()) {
            $this->logger->verbose('The .plexmatch in "' . $move->to . '" names the files as they landed.', LogCategory::forClass(self::class));
        }
    }
}
