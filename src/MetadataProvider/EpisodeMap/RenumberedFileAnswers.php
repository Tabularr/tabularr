<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Takes a person's choice of a provider's episode along with the file it was made for, once a rename
 * moved the file to another episode of its series.
 *
 * A match belongs to an episode of the library, and a person chooses it for the file that is on that
 * episode, so without this the choice would stay behind for a file that comes there next. Every
 * other match is worked out again from the file's new place, so it is left alone.
 *
 * The choice stays with the episode instead while another video is still on it, and it replaces
 * nothing on an episode that another video was already on, because there the choice is that video's.
 * Files that swap their numbers pass their choices around in one step, so all files of one scan or
 * one run are handed over together.
 */
final readonly class RenumberedFileAnswers
{
    public function __construct(
        private EpisodeMapRepository $map,
    ) {}

    /**
     * Carries the choices of the files whose rows a rename replaced. A file that stayed on its
     * episodes, and a file whose number of episodes changed, carries none.
     *
     * @param array<int, int> $files The row each file has now, by the row it had before.
     * @return Result<list<int>> The series whose files moved to other episodes.
     */
    public function carry(array $files): Result
    {
        $files = array_filter($files, static fn(int $now, int $before): bool => $now > 0 && $before > 0, ARRAY_FILTER_USE_BOTH);
        if ($files === []) {
            return self::titles([]);
        }
        $read = $this->map->placesOf([...array_keys($files), ...array_values($files)]);
        if ($read->isFailure()) {
            return $read;
        }
        $places = $read->getValue();
        /** @var array<int, array<int, int>> $moves By title, the entry a file has now by the one it had. */
        $moves = [];
        $titles = [];
        foreach ($files as $before => $now) {
            $from = $places[$before] ?? null;
            $to = $places[$now] ?? null;
            if ($from === null || $to === null || $from['title_id'] !== $to['title_id'] || $from['entry_ids'] === $to['entry_ids']) {
                continue;
            }
            $titles[$to['title_id']] = true;
            if (count($from['entry_ids']) === count($to['entry_ids'])) {
                $moves[$to['title_id']] = ($moves[$to['title_id']] ?? []) + array_combine($from['entry_ids'], $to['entry_ids']);
            }
        }
        foreach ($moves as $titleId => $entries) {
            $carried = $this->carryInTitle($titleId, $entries, array_values($files));
            if ($carried->isFailure()) {
                return $carried;
            }
        }

        return self::titles(array_keys($titles));
    }

    /**
     * Carries the choices of files of one series that Sonarr's placement put on other episodes, whose
     * rows stayed the same. A file whose number of episodes changed carries none, as in {@see carry()}.
     *
     * @param array<int, array{before: list<int>, after: list<int>}> $files The entries of each file before and after, by file.
     * @return Result<null>
     */
    public function carryPlaced(int $titleId, array $files): Result
    {
        $entries = [];
        foreach ($files as $file) {
            if (count($file['before']) === count($file['after'])) {
                $entries += array_combine($file['before'], $file['after']);
            }
        }

        return $entries === []
            ? Result::success('No choice of a person to carry.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : $this->carryInTitle($titleId, $entries, array_keys($files));
    }

    /**
     * @param array<int, int> $entries The entry each file has now by the one it had.
     * @param list<int> $movedFiles
     * @return Result<null>
     */
    private function carryInTitle(int $titleId, array $entries, array $movedFiles): Result
    {
        $read = $this->map->storedMatches($titleId);
        if ($read->isFailure()) {
            return $read;
        }
        $stored = $read->getValue();
        $held = $this->map->entriesHoldingOtherVideos([...array_keys($entries), ...array_values($entries)], $movedFiles);
        if ($held->isFailure()) {
            return $held;
        }
        $others = array_fill_keys($held->getValue(), true);

        /** @var array<int, array<string, array<string, mixed>>> $rows By entry and provider. */
        $rows = [];
        foreach ([...array_keys($entries), ...array_values($entries)] as $entryId) {
            foreach ($stored[$entryId] ?? [] as $row) {
                $leaves = isset($entries[$entryId]) && !isset($others[$entryId]) && self::isAPersons($row);
                if (!$leaves) {
                    $rows[$entryId][RowCast::string($row['service'] ?? null)] = $row;
                }
            }
        }
        $carried = false;
        foreach ($entries as $from => $to) {
            foreach ($stored[$from] ?? [] as $row) {
                if (self::isAPersons($row) && !isset($others[$from]) && !isset($others[$to])) {
                    $rows[$to][RowCast::string($row['service'] ?? null)] = $row;
                    $carried = true;
                }
            }
        }

        return $carried
            ? $this->map->carry(array_values(array_unique([...array_keys($entries), ...array_values($entries)])), array_map(array_values(...), $rows))
            : Result::success('No choice of a person to carry.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a person chose the match, or chose one that Sonarr's placement of the file sets aside.
     *
     * @param array<string, mixed> $row
     */
    private static function isAPersons(array $row): bool
    {
        return RowCast::string($row['state'] ?? null) === EpisodeMatchState::Person->value || RowCast::nullableString($row['set_aside_answer_json'] ?? null) !== null;
    }

    /**
     * @param list<int> $titles
     * @return Result<list<int>>
     */
    private static function titles(array $titles): Result
    {
        return Result::successWithArray($titles, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
