<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\ChangedRows;
use App\Library\Owed\RenamedFileReads;

/**
 * Marks the files a media server shows as another episode or with no match, and takes the mark off
 * when the server agrees. It runs inside the merge, after the episode map, and asks no server.
 *
 * What a media server shows is the last read of it, so between a rename of a series' files and the
 * next read of a server the two are of different names, and judging one by the other would call files
 * wrong that the server is only about to list again. While Tabularr owes that server a read of the
 * renamed files, {@see RenamedFileReads}, the series keeps the marks it had there before the rename
 * and gets no new one, so it moves to no other view and no notification names it. The same holds
 * while the server gives no answer, for as long as its cell says Not read yet, also after Tabularr
 * stopped asking. The end of the reads, or the first read that gets an answer, judges the series
 * again, see {@see \App\MediaServer\Sync\RenamedSeriesEnds}.
 */
class EpisodeGuard
{
    /**
     * Specials Shown as Another Episode: while it is on, a special whose match is sure is judged as a
     * regular episode is, and while it is off no special is marked and a special's mark goes.
     */
    public const string SPECIALS_SETTING = 'episode_guard.specials';

    public function __construct(
        private readonly ShownEpisodeRepository $repository,
        private readonly Config $config,
        private readonly RenamedFileReads $renamedReads,
    ) {}

    /**
     * @param list<int> $titleIds
     * @param ChangedRows|null $changes Takes the entry of each mark set, changed, or taken off.
     * @return Result<int> The marks set, changed, or taken off.
     */
    public function check(array $titleIds, ?ChangedRows $changes = null): Result
    {
        $changed = 0;
        $specials = $this->config->settingBool(self::SPECIALS_SETTING);
        foreach (array_chunk($titleIds, SettingsRegistry::EPISODE_MAP_TITLE_CHUNK) as $chunk) {
            $shown = $this->repository->suspects(array_values($chunk), $specials);
            if ($shown->isFailure()) {
                return Result::databaseFailure($shown->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $marks = [];
            $markedEntries = [];
            $awaited = $this->renamedSince($shown->getValue());
            foreach ($shown->getValue() as $episode) {
                $since = $awaited[$episode->titleId][$episode->connectionId] ?? '';
                $kind = match (true) {
                    $since === ''                => $episode->kind(),
                    $episode->markedAt < $since  => $episode->stored,
                    default                      => null,
                };
                if ($kind !== $episode->stored) {
                    $marks[$episode->rowId] = ['from' => $episode->stored, 'to' => $kind];
                    $markedEntries[] = $episode->entryId;
                }
            }
            $saved = $this->repository->mark($marks);
            if ($saved->isFailure()) {
                return $saved;
            }
            $changed += $saved->getValue();
            foreach ($markedEntries as $entryId) {
                $changes?->entry($entryId);
            }
        }

        return Result::successWithInt($changed, sprintf('%s changed.', CountFormatter::withNoun($changed, 'media server episode mark', 'media server episode marks')), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Since when each media server is awaited to list renamed files of a series, one that gave no
     * answer included, by series and connection. It is asked only of a series with a mark or a file that would get one, so a merge
     * of series every server shows right pays nothing. A failed read is no reason to mark a file, so the caller judges as it always did and
     * the next check puts a mark right.
     *
     * @param list<ShownEpisode> $shown
     * @return array<int, array<int, string>>
     */
    private function renamedSince(array $shown): array
    {
        $titleIds = [];
        foreach ($shown as $episode) {
            if ($episode->stored !== null || $episode->kind() !== null) {
                $titleIds[$episode->titleId] = true;
            }
        }
        $since = [];
        foreach ([$this->renamedReads->awaited(array_keys($titleIds)), $this->renamedReads->unanswered(array_keys($titleIds))] as $read) {
            foreach ($read->isSuccess() ? $read->getValue() : [] as $row) {
                $known = $since[$row['titleId']][$row['connectionId']] ?? $row['since'];
                $since[$row['titleId']][$row['connectionId']] = min($known, $row['since']);
            }
        }

        return $since;
    }
}
