<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\CountFormatter;
use App\Library\Rename\StoppedRename;
use App\Tasks\Batch\Processors\StoppedFileRecord;

/**
 * Says what became of the files that a stopped run left in the middle of a rename, a run at a time, so
 * a person can tell the run that ended and the files that have their names now together.
 */
final class StoppedRenameSentences
{
    /** How many files of one run are named before the rest are counted. */
    private const int NAMED = 3;

    /**
     * @param string $run The run that ended, such as "Rename Files #12".
     * @param list<StoppedRename> $renames What that run left, with everything the person was not told yet.
     * @return list<string>
     */
    public static function of(string $run, array $renames): array
    {
        $traded = [];
        $kept = [];
        $gone = [];
        $followed = [];
        $sentences = [];
        $listed = [];
        $listedFolders = [];
        foreach ($renames as $rename) {
            if ($rename->why !== null) {
                $sentences[] = self::waiting($run, $rename);
                continue;
            }
            if ($rename->isLibraryOnly) {
                array_push($listedFolders, ...array_map(basename(...), array_values($rename->folders)));
                array_push($listed, ...array_map(basename(...), array_values($rename->videos)));
                continue;
            }
            if (!$rename->isTrade) {
                $followed[] = $rename;
                continue;
            }
            array_push($gone, ...array_map(basename(...), $rename->gone));
            foreach ($rename->videos as $before => $now) {
                if ($now === (string) $before) {
                    $kept[] = basename($now);
                } else {
                    $traded[] = basename((string) $before) . ' is ' . basename($now) . ' now';
                }
            }
        }
        if ($traded !== [] || $kept !== [] || $gone !== []) {
            $count = count($traded) + count($kept) + count($gone);
            array_unshift($sentences, sprintf(
                '%s ended while %s were trading file names. %s',
                $run,
                CountFormatter::withNoun($count, 'file', 'files'),
                implode(' ', array_filter([
                    $traded === [] ? '' : 'Tabularr finished the trade: ' . self::some($traded) . '.',
                    $kept === [] ? '' : ($traded === [] ? 'No file was renamed yet, so each has its old file name: ' : 'These have their old file name: ') . self::some($kept) . '.',
                    $gone === [] ? '' : 'Tabularr did not find these where it put them, and if you moved them, they stay where you put them: ' . self::some($gone) . '.',
                ])),
            ));
        }
        $videos = [];
        $asBefore = [];
        foreach ($followed as $rename) {
            foreach ($rename->videos as $before => $now) {
                $now === (string) $before ? $asBefore[] = basename($now) : $videos[] = basename($now);
            }
        }
        $beside = array_sum(array_map(static fn(StoppedRename $rename): int => $rename->besideCount, $followed));
        if ($beside > 0) {
            $sentences[] = sprintf(
                '%s ended before the subtitles and other files of %s had their new file names. Tabularr renamed them: %s beside %s.',
                $run,
                count($videos) === 1 ? 'a video' : CountFormatter::withNoun(count($videos), 'video', 'videos'),
                CountFormatter::withNoun($beside, 'file is', 'files are'),
                self::some($videos),
            );
        }
        if ($asBefore !== []) {
            $sentences[] = sprintf(
                '%s ended before it renamed %s, so the subtitles and other files beside %s have their old file names again: %s.',
                $run,
                count($asBefore) === 1 ? 'a video' : CountFormatter::withNoun(count($asBefore), 'video', 'videos'),
                count($asBefore) === 1 ? 'it' : 'them',
                self::some($asBefore),
            );
        }

        if ($listedFolders !== []) {
            $sentences[] = count($listedFolders) === 1
                ? sprintf('%s ended before the library had the new name of a title folder. The library has it now: %s.', $run, $listedFolders[0])
                : sprintf('%s ended before the library had the new names of %s. The library has them now: %s.', $run, CountFormatter::withNoun(count($listedFolders), 'title folder', 'title folders'), self::some($listedFolders));
        }
        if ($listed !== []) {
            $sentences[] = count($listed) === 1
                ? sprintf('%s ended before the library had the new file name of one file. The library has it now: %s.', $run, $listed[0])
                : sprintf('%s ended before the library had the new file names of %s. The library has them now: %s.', $run, CountFormatter::withNoun(count($listed), 'file', 'files'), self::some($listed));
        }

        return $sentences;
    }

    /**
     * What became of the details of renamed files that a run could not give back to their media manager.
     *
     * @param list<StoppedFileRecord> $records
     * @return list<string>
     */
    public static function ofRecords(array $records): array
    {
        return array_map(static fn(StoppedFileRecord $record): string => $record->why === null
            ? sprintf('%s keeps the details of %s of %s.', $record->manager, CountFormatter::withNoun($record->count, 'renamed file', 'renamed files'), $record->title)
            : sprintf('%s does not have the details of %s of %s yet, because %s. Tabularr tries again by itself.', $record->manager, CountFormatter::withNoun($record->count, 'renamed file', 'renamed files'), $record->title, $record->why), $records);
    }

    private static function waiting(string $run, StoppedRename $rename): string
    {
        if ($rename->isLibraryOnly && $rename->folders !== []) {
            return sprintf('%s ended before the library had the new name of the title folder %s, because %s. Tabularr tries again by itself.', $run, basename((string) array_key_first($rename->folders)), rtrim((string) $rename->why, '.'));
        }
        if ($rename->isLibraryOnly) {
            return sprintf('%s ended before the library had the new file names of its files, and the library still lists them by the old ones, because %s. Tabularr tries again by itself.', $run, rtrim((string) $rename->why, '.'));
        }

        return sprintf(
            $rename->isTrade
                ? '%s ended while files were trading file names, and the trade is not finished yet, because %s. Tabularr tries again by itself: %s.'
                : '%s ended before the subtitles and other files of a video had their new file names, and they still have the old ones, because %s. Tabularr tries again by itself: %s.',
            $run,
            rtrim((string) $rename->why, '.'),
            self::some(array_map(static fn(string|int $before): string => basename((string) $before), array_keys($rename->videos))),
        );
    }

    /** @param list<string> $names */
    private static function some(array $names): string
    {
        $more = count($names) - self::NAMED;

        return implode(', ', array_slice($names, 0, self::NAMED)) . ($more > 0 ? ', and ' . CountFormatter::format($more) . ' more' : '');
    }
}
