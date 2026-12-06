<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;

/**
 * Keeps the app's `.plexmatch` files in step with the renames the app makes itself.
 *
 * A line names its file exactly, so a renamed file loses it. The line is rewritten before any media
 * server is told of the rename, and the scan that finds the new name reads it. A rename by anything
 * else is shown on the Order tab, because a scan writes no `.plexmatch`.
 */
class PlexmatchUpkeep
{
    public function __construct(
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchFinder $finder,
        private readonly PlexmatchDisk $disk,
        private readonly TitlePathResolver $titlePaths,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Rewrites the lines of files the app moved. A file that left its series folder loses its line
     * there, and {@see PlexmatchCarry} has put the lines of a series that moved whole in its new folder.
     *
     * @param list<array{oldPath: string, newPath: string, places?: array<string, string>}> $moves Files, or folders of
     *        them. `places` gives files of the series other numbers, as `season:number` by the path they have by now.
     */
    public function afterMoves(array $moves): void
    {
        $byTitle = [];
        foreach ($moves as $move) {
            if ($move['oldPath'] !== $move['newPath'] && $move['oldPath'] !== '') {
                // A title folder that moved whole took its file along, and its lines are relative to it.
                $titlePath = $this->titlePaths->getTitlePath($move['oldPath']);
                if ($titlePath !== '' && $titlePath !== $move['oldPath']) {
                    $byTitle[$titlePath][] = $move;
                }
            }
        }
        foreach ($byTitle as $titlePath => $of) {
            $this->rewrite((string) $titlePath, $of)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * @param list<array{oldPath: string, newPath: string, places?: array<string, string>}> $moves
     * @return Result<null>
     */
    private function rewrite(string $titlePath, array $moves): Result
    {
        $found = $this->finder->at($titlePath);
        if ($found->isFailure()) {
            return Result::fileSystemFailure($found->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        ['record' => $record, 'owner' => $owner] = $found->getValue();
        if ($record === null || $record->state !== PlexmatchState::Written || $owner === PlexmatchOwner::Nobody) {
            return Result::success('No .plexmatch that Tabularr wrote is there.', LogLevel::Debug);
        }
        $lines = $record->lines;
        foreach ($moves as $move) {
            $lines = PlexmatchLine::moved($lines, PlexmatchSeriesRepository::below($titlePath, $move['oldPath']), PlexmatchSeriesRepository::below($titlePath, $move['newPath']));
            $places = [];
            foreach ($move['places'] ?? [] as $path => $place) {
                $places[PlexmatchSeriesRepository::below($titlePath, (string) $path)] = $place;
            }
            $lines = array_map(static fn(PlexmatchLine $line): PlexmatchLine => $line->numbered($places[$line->path] ?? ''), $lines);
        }
        if (PlexmatchLine::toJson($lines) === PlexmatchLine::toJson($record->lines)) {
            return Result::success('No line names these files.', LogLevel::Debug);
        }
        if ($owner !== PlexmatchOwner::App) {
            $this->logger->info('The .plexmatch of "' . LogText::path($titlePath) . '" is no longer as Tabularr wrote it, so the renamed files get no new line.', LogCategory::forClass(self::class));

            return Result::success('The .plexmatch is not Tabularr\'s.', LogLevel::Debug);
        }
        $text = PlexmatchText::of($lines);
        $held = $this->finder->follow($record, $titlePath);
        $now = new PlexmatchRecord($titlePath, $held->titleId, PlexmatchState::Written, PlexmatchText::hash($text), $lines, $held->order, $held->readOwed, $held->writtenAt);
        $begun = $this->records->save($now->replacing($held->hash));
        $written = $begun->isFailure() ? $begun : $this->disk->write($titlePath, $text);
        $kept = $written->isFailure() ? $written : $this->records->save($now);
        if ($kept->isFailure()) {
            if ($begun->isSuccess() && $written->isFailure()) {
                $this->records->save($held)->log($this->resultHandler, __METHOD__);
            }

            return Result::fileSystemFailure($kept->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success(sprintf('Rewrote %s of the .plexmatch in "%s" for renamed files.', CountFormatter::withNoun(count($lines), 'line', 'lines'), LogText::path($titlePath)), LogLevel::Verbose)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
