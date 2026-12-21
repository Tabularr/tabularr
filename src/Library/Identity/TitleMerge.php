<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Database\WriteLockTurns;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleEventAction;
use App\Library\TitleHistory\TitleHistory;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagChanges;
use App\Library\TitleTags\State\TitleTagSource;

/**
 * Merges a title whose files moved into the title that holds them now, and splits such a merge
 * apart again. See docs/MEDIA_IDENTITY.md "A title whose folder moved merges by itself".
 *
 * The title that holds the files is kept, and the other is marked merged into it, so nothing is
 * deleted and `media_titles.title_path` stays unique. In one transaction the merged title's file
 * rows move onto the kept title's items for the same episode, track, part, or extra, so each
 * item's history runs from the original to the copy, the subtitle checks a person marked and
 * the task states of those files are copied to the copies, a person's choices are copied to the
 * kept title where it holds none, and the media manager and media server rows move to it. The
 * merged title keeps its own choices, so Split Apart only takes back what the kept title was
 * given and nobody changed since, which the merge's row of the Title History records.
 */
class TitleMerge
{
    /** The evidence of a title without a file that joins the title a change of media location moves to its folder. */
    public const string EVIDENCE_LOCATION = 'location';

    public function __construct(
        private readonly MediaWriteTransaction   $transaction,
        private readonly TitleMergeRepository    $merges,
        private readonly TitleFoldRepository     $folds,
        private readonly MediaIdentityRepository $identity,
        private readonly TitleTagChanges         $tagChanges,
        private readonly TitleHistory            $history,
        private readonly LoggerInterface         $logger,
        private readonly WriteLockTurns          $turns,
    ) {}

    /**
     * Merges `$mergedId` into `$keptId`, and returns the id of the merge's row on the kept title.
     * It reads both titles again inside the transaction, and merges nothing when the first holds a
     * live file again, when either is merged already, or when the kept title holds no live file.
     *
     * @param string $evidence What showed the move: `files`, `away`, `manager`, or {@see self::EVIDENCE_LOCATION}, which the dialog names.
     * @return Result<int>
     */
    public function merge(int $mergedId, int $keptId, TitleChangeCause $cause, string $evidence, string $now): Result
    {
        $merged = $this->transaction->run(fn(): Result => $this->mergeInTransaction($mergedId, $keptId, $cause, $evidence, $now));
        if (!$merged instanceof Result) {
            return Result::databaseFailure('The merge of title ' . $mergedId . ' into title ' . $keptId . ' did not commit.')->withCategory(LogCategory::forClass(self::class));
        }
        if ($merged->isSuccess()) {
            $this->logMerged($mergedId, $keptId, $evidence);
        }

        return $merged;
    }

    /**
     * Merges each pair of `$pairs` as {@see merge()} merges it, many to a transaction, and lets other
     * writers take the write lock between two transactions, so a library scan that merges thousands of
     * titles keeps no page, task, or background run from writing.
     *
     * A transaction takes the next pairs until it has held the lock for {@see WriteLockTurns::HOLD_SECONDS},
     * and each pair is a savepoint of it, so a pair that cannot merge rolls back only itself. A process
     * that ends during a transaction leaves each of its titles as it was, and the titles of every
     * transaction before it merged, so the next scan, which finds the titles that emptied again, merges
     * the rest. The answer holds a result for each pair, in the order of the pairs, and only the pairs
     * a committed transaction merged succeed.
     *
     * @param list<array{0: int, 1: int, 2: string}> $pairs Each title to merge, the title to keep, and the evidence.
     * @return list<Result<int>>
     */
    public function mergeAll(array $pairs, TitleChangeCause $cause, string $now): array
    {
        $results = [];
        $next = 0;
        while ($next < count($pairs)) {
            if ($next > 0) {
                $this->turns->letOthersIn();
            }
            $first = $next;
            /** @var array<int, Result<int>> $batch */
            $batch = [];
            $committed = $this->transaction->run(function () use ($pairs, $cause, $now, $first, &$next, &$batch): bool {
                // A transaction that is tried again starts again from its first pair.
                $batch = [];
                $index = $first;
                $since = $this->turns->begin();
                do {
                    [$mergedId, $keptId, $evidence] = $pairs[$index];
                    $batch[$index] = $this->transaction->savepoint(fn(): Result => $this->mergeInTransaction($mergedId, $keptId, $cause, $evidence, $now));
                    $index++;
                } while ($index < count($pairs) && !$this->turns->held($since));
                $next = $index;

                return true;
            });
            if ($committed !== true) {
                // The batch rolled back whole, so none of its titles merged, and the next scan tries them again.
                for ($index = $first; $index < count($pairs); $index++) {
                    $results[] = Result::databaseFailure('The merge of title ' . $pairs[$index][0] . ' into title ' . $pairs[$index][1] . ' did not commit.')->withCategory(LogCategory::forClass(self::class));
                }

                return $results;
            }
            // The batch holds its pairs in order from the first, so each result follows the ones before.
            foreach ($batch as $index => $merged) {
                if ($merged->isSuccess()) {
                    $this->logMerged($pairs[$index][0], $pairs[$index][1], $pairs[$index][2]);
                }
                $results[] = $merged;
            }
        }

        return $results;
    }

    private function logMerged(int $mergedId, int $keptId, string $evidence): void
    {
        $this->logger->info(sprintf(
            $evidence === self::EVIDENCE_LOCATION
                ? 'Title %d, which held no files, merged into title %d, because the media location of its library moved to its folder (%s).'
                : 'Title %d merged into title %d, because its files moved there (%s).',
            $mergedId,
            $keptId,
            $evidence,
        ), LogCategory::forClass(self::class));
    }

    /**
     * Merges `$otherId` into `$keptId` again after a person split them, and lets Tabularr merge them
     * by itself from then on. It refuses a pair whose newest merge or split is not a person's Split
     * Apart, because the request can name any two titles, and a refusal leaves the pair kept apart.
     *
     * @return Result<int>
     */
    public function mergeAgain(int $otherId, int $keptId, string $now): Result
    {
        $merged = $this->transaction->run(function () use ($otherId, $keptId, $now): Result {
            $split = $this->merges->splitByPerson($keptId, $otherId);
            if ($split->isFailure()) {
                return $split;
            }
            if (!$split->getValue()) {
                return Result::invalidArgumentFailure('These two titles were not split apart, so there is nothing to merge again.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $forgot = $this->merges->forgetKeptApart($keptId, $otherId);

            return $forgot->isFailure() ? $forgot : $this->mergeInTransaction($otherId, $keptId, TitleChangeCause::person(), 'person', $now);
        });
        if (!$merged instanceof Result) {
            return Result::databaseFailure('Title ' . $otherId . ' was not merged into title ' . $keptId . ' again.')->withCategory(LogCategory::forClass(self::class));
        }
        if ($merged->isSuccess()) {
            $this->logger->info(sprintf('Title %d merged into title %d again, because a person asked for it.', $otherId, $keptId), LogCategory::forClass(self::class));
        }

        return $merged;
    }

    /**
     * Splits `$mergedId` apart from the title it is merged into, and returns the id of the split's
     * row on the kept title. A person's split keeps the two apart, so Tabularr never merges them
     * again, and removes the items, episodes, and seasons the merge made on the kept title that are
     * still empty. Tabularr's own split runs inside a scan, which deletes no identity, so it leaves
     * them.
     *
     * @param bool $keepApart Whether a person split them.
     * @return Result<int>
     */
    public function split(int $mergedId, TitleChangeCause $cause, bool $keepApart, string $now): Result
    {
        $split = $this->transaction->run(fn(): Result => $this->splitInTransaction($mergedId, $cause, $keepApart, $now));
        if (!$split instanceof Result) {
            return Result::databaseFailure('Title ' . $mergedId . ' was not split apart.')->withCategory(LogCategory::forClass(self::class));
        }
        if ($split->isSuccess()) {
            $this->logger->info(sprintf('Title %d was split apart from the title it was merged into.', $mergedId), LogCategory::forClass(self::class));
        }

        return $split;
    }

    /** @return Result<int> */
    private function mergeInTransaction(int $mergedId, int $keptId, TitleChangeCause $cause, string $evidence, string $now): Result
    {
        $facts = $this->merges->findFacts([$mergedId, $keptId]);
        if ($facts->isFailure()) {
            return $facts;
        }
        $from = $facts->getValue()[$mergedId] ?? null;
        $to = $facts->getValue()[$keptId] ?? null;
        if ($mergedId === $keptId || $from === null || $to === null || $from['live'] || !$to['live'] || $from['merged_into'] !== null || $to['merged_into'] !== null) {
            return Result::invalidArgumentFailure('These titles cannot be merged now, because a file came back or one of them is merged already.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $before = $this->history->lastEventId();
        if ($before->isFailure()) {
            return $before;
        }
        $choicesBefore = $this->merges->snapshotChoices($keptId);
        if ($choicesBefore->isFailure()) {
            return $choicesBefore;
        }
        $tagsBefore = $this->merges->personTags($keptId);
        if ($tagsBefore->isFailure()) {
            return $tagsBefore;
        }
        $marked = $this->merges->setMergedInto($mergedId, $keptId);
        if ($marked->isFailure()) {
            return $marked;
        }
        $mergeRow = $this->merges->findEvent($keptId, TitleEventAction::Merged, $mergedId, $before->getValue());
        if ($mergeRow->isFailure()) {
            return $mergeRow;
        }
        $mergeRowId = $mergeRow->getValue();
        $marks = $this->merges->identityMarks();
        if ($marks->isFailure()) {
            return $marks;
        }

        $moves = $this->moveFiles($mergedId, $keptId, $now);
        if ($moves->isFailure()) {
            return $moves;
        }
        $checks = [];
        $movedFileIds = [];
        foreach ($moves->getValue() as [$fromItem, $toItem, $fileIds]) {
            $copied = $this->merges->copySubtitleChecks($fromItem, $toItem);
            if ($copied->isFailure()) {
                return $copied;
            }
            $checks = [...$checks, ...$copied->getValue()];
            $movedFileIds = [...$movedFileIds, ...$fileIds];
        }
        $taskStates = $this->merges->copyTaskStates($movedFileIds, $keptId);
        if ($taskStates->isFailure()) {
            return $taskStates;
        }
        $carried = $this->carryChoices($mergedId, $keptId, $now);
        if ($carried->isFailure()) {
            return $carried;
        }
        $sources = $this->merges->moveSourceRows($mergedId, $keptId);
        if ($sources->isFailure()) {
            return $sources;
        }

        $choicesAfter = $this->merges->snapshotChoices($keptId);
        if ($choicesAfter->isFailure()) {
            return $choicesAfter;
        }
        $tagsAfter = $this->merges->personTags($keptId);
        if ($tagsAfter->isFailure()) {
            return $tagsAfter;
        }
        $made = $this->merges->identityMadeAfter($keptId, $marks->getValue());
        if ($made->isFailure()) {
            return $made;
        }
        $named = $this->history->name($cause->partOf($mergeRowId), $before->getValue());
        if ($named->isFailure()) {
            return $named;
        }
        $value = Json::encodeStored([
            'evidence'      => $evidence,
            'moves'         => $moves->getValue(),
            'made'          => $made->getValue(),
            'checks'        => $checks,
            'task_states'   => $taskStates->getValue(),
            'choices_before' => $choicesBefore->getValue(),
            'choices_after' => $choicesAfter->getValue(),
            'tags_before'   => $tagsBefore->getValue(),
            'tags_after'    => $tagsAfter->getValue(),
        ]);
        if ($value === null || $mergeRowId < 1) {
            return Result::databaseFailure('The merge of title ' . $mergedId . ' could not record what it did.')->withCategory(LogCategory::forClass(self::class));
        }
        $written = $this->merges->setEventValue($mergeRowId, $value);

        return $written->isFailure() ? $written : Result::successWithInt($mergeRowId, 'Titles merged.', LogLevel::Debug);
    }

    /**
     * Moves every file row of the merged title onto the kept title's item for what its item holds.
     *
     * @return Result<list<array{0: int, 1: int, 2: list<int>}>> Each item the rows left, the item they went to, and the rows.
     */
    private function moveFiles(int $mergedId, int $keptId, string $now): Result
    {
        $items = $this->folds->findItemsWithFiles($mergedId);
        if ($items->isFailure()) {
            return $items;
        }
        $moves = [];
        $targets = [];
        foreach ($items->getValue() as $item) {
            $target = $this->counterpart($keptId, $item, $now, $targets);
            if ($target->isFailure()) {
                return $target;
            }
            $fileIds = $this->merges->fileIdsOfItem($item['id']);
            if ($fileIds->isFailure()) {
                return $fileIds;
            }
            $moved = $this->folds->moveFiles($item['id'], $target->getValue());
            if ($moved->isFailure()) {
                return $moved;
            }
            $moves[] = [$item['id'], $target->getValue(), $fileIds->getValue()];
            $targets[$item['id']] = $target->getValue();
        }

        return Result::successWithArray($moves);
    }

    /**
     * Copies what a person set on the merged title to the kept title where it holds none: the
     * hidden tag links, the rule tags taken off, the kept folder name, the metadata choices, the
     * tags a person or Tabularr turned on with the sends they owe, the provider choices, and the
     * episode matches made by hand. A tag a connection's sync put on is read again by that sync.
     *
     * @return Result<int>
     */
    private function carryChoices(int $mergedId, int $keptId, string $now): Result
    {
        foreach ([
            fn(): Result => $this->folds->carryHiddenLinks($mergedId, $keptId),
            fn(): Result => $this->folds->carryRuleExclusions($mergedId, $keptId),
            fn(): Result => $this->folds->carryFolderChoice($mergedId, $keptId),
            fn(): Result => $this->folds->carryMetadataChoices($mergedId, $keptId),
        ] as $carry) {
            $carried = $carry();
            if ($carried->isFailure()) {
                return $carried;
            }
        }
        $tags = $this->folds->tagsToCarry($mergedId, $keptId);
        if ($tags->isFailure()) {
            return $tags;
        }
        if ($tags->getValue() !== []) {
            $added = $this->tagChanges->applyInTransaction(array_map(
                static fn(int $tagId): TitleTagChange => TitleTagChange::add($keptId, $tagId, TitleTagSource::tabularr()),
                $tags->getValue(),
            ));
            if ($added->isFailure()) {
                return $added;
            }
        }
        $choices = $this->folds->carryProviderChoices($mergedId, $keptId);
        if ($choices->isFailure()) {
            return $choices;
        }

        return $this->folds->carryEpisodeMatches($mergedId, $keptId, $now);
    }

    /** @return Result<int> */
    private function splitInTransaction(int $mergedId, TitleChangeCause $cause, bool $keepApart, string $now): Result
    {
        $facts = $this->merges->findFacts([$mergedId]);
        if ($facts->isFailure()) {
            return $facts;
        }
        $keptId = ($facts->getValue()[$mergedId] ?? [])['merged_into'] ?? null;
        if ($keptId === null) {
            return Result::invalidArgumentFailure('This title is not merged into another title.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $keptFacts = $this->merges->findFacts([$keptId]);
        if ($keptFacts->isFailure()) {
            return $keptFacts;
        }
        $mergeRow = $this->merges->findEvent($keptId, TitleEventAction::Merged, $mergedId);
        if ($mergeRow->isFailure()) {
            return $mergeRow;
        }
        $before = $this->history->lastEventId();
        if ($before->isFailure()) {
            return $before;
        }
        $value = $this->merges->eventValue($mergeRow->getValue());
        if ($value->isFailure()) {
            return $value;
        }
        $merge = Json::decodeArrayOrEmpty($value->getValue());

        $unmarked = $this->merges->setMergedInto($mergedId, null);
        if ($unmarked->isFailure()) {
            return $unmarked;
        }
        $splitRow = $this->merges->findEvent($keptId, TitleEventAction::Split, $mergedId, $before->getValue());
        if ($splitRow->isFailure()) {
            return $splitRow;
        }

        foreach (is_array($merge['moves'] ?? null) ? $merge['moves'] : [] as $move) {
            if (!is_array($move) || count($move) !== 3 || !is_array($move[2])) {
                continue;
            }
            $back = $this->merges->moveFilesBack(array_values(array_map(RowCast::int(...), $move[2])), RowCast::int($move[0]), $keptId);
            if ($back->isFailure()) {
                return $back;
            }
        }
        $copies = $this->merges->deleteCopies(
            array_values(array_map(RowCast::int(...), is_array($merge['checks'] ?? null) ? $merge['checks'] : [])),
            self::taskStates($merge['task_states'] ?? null),
        );
        if ($copies->isFailure()) {
            return $copies;
        }
        $restored = $this->merges->restoreChoices($keptId, self::snapshot($merge['choices_before'] ?? null), self::snapshot($merge['choices_after'] ?? null));
        if ($restored->isFailure()) {
            return $restored;
        }
        $tags = $this->takeBackTags($keptId, $merge);
        if ($tags->isFailure()) {
            return $tags;
        }
        // A kept title merged on into a third one keeps its items, because that merge's row names
        // them as the ones its own Split Apart gives the files back to.
        if ($keepApart && ($keptFacts->getValue()[$keptId]['merged_into'] ?? null) === null) {
            $removed = $this->merges->deleteMadeIdentity($keptId, self::idsByTable($merge['made'] ?? null));
            if ($removed->isFailure()) {
                return $removed;
            }
        }
        if ($keepApart) {
            $kept = $this->merges->keepApart($mergedId, $keptId, $now);
            if ($kept->isFailure()) {
                return $kept;
            }
        }
        $named = $this->history->name($cause->partOf($splitRow->getValue()), $before->getValue());

        return $named->isFailure() ? $named : Result::successWithInt($splitRow->getValue(), 'Titles split apart.', LogLevel::Debug);
    }

    /**
     * Turns off each tag the merge turned on for the kept title that nobody changed since.
     *
     * @param array<array-key, mixed> $merge
     * @return Result<int>
     */
    private function takeBackTags(int $keptId, array $merge): Result
    {
        $before = is_array($merge['tags_before'] ?? null) ? $merge['tags_before'] : [];
        $after = is_array($merge['tags_after'] ?? null) ? $merge['tags_after'] : [];
        $now = $this->merges->personTags($keptId);
        if ($now->isFailure()) {
            return $now;
        }
        $changes = [];
        foreach ($after as $tagId => $given) {
            $current = $now->getValue()[(int) $tagId] ?? null;
            if (isset($before[$tagId]) || $current === null || !is_array($given)
                || $current['source'] !== RowCast::string($given['source'] ?? null) || $current['changed_at'] !== RowCast::string($given['changed_at'] ?? null)) {
                continue;
            }
            $changes[] = TitleTagChange::remove($keptId, (int) $tagId, TitleTagSource::tabularr());
        }
        if ($changes === []) {
            return Result::successWithInt(0);
        }
        $removed = $this->tagChanges->applyInTransaction($changes);

        return $removed->isFailure() ? $removed : Result::successWithInt(count($changes));
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private static function snapshot(mixed $value): array
    {
        $snapshot = [];
        foreach (is_array($value) ? $value : [] as $table => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $key => $row) {
                if (is_array($row)) {
                    /** @var array<string, mixed> $row */
                    $snapshot[(string) $table][(string) $key] = $row;
                }
            }
        }

        return $snapshot;
    }

    /** @return array<string, list<int>> */
    private static function idsByTable(mixed $value): array
    {
        $ids = [];
        foreach (is_array($value) ? $value : [] as $table => $rows) {
            $ids[(string) $table] = array_values(array_map(RowCast::int(...), is_array($rows) ? $rows : []));
        }

        return $ids;
    }

    /** @return list<array{0: string, 1: int}> */
    private static function taskStates(mixed $value): array
    {
        $states = [];
        foreach (is_array($value) ? $value : [] as $state) {
            if (is_array($state) && count($state) === 2) {
                $states[] = [RowCast::string($state[0] ?? null), RowCast::int($state[1] ?? null)];
            }
        }

        return $states;
    }

    /**
     * The kept title's line for what a line of the merged title holds, at the same episodes, part, or
     * extra of the kept title, as {@see MediaIdentityRepository::lineForMergedVersions()} says. A side
     * file's line names the kept title's line of its video, which the videos, read first, already have
     * in `$targets`, or else links what its line linked.
     *
     * A move that a library scan found took its lines to the kept title by itself, so what a merge finds
     * are files that were copied and then deleted, and files that were gone before the move.
     *
     * @param array{id: int, kind: string, part: int, extraKey: ?string, video: ?int, film: bool, entries: list<array{volume: ?int, edition: string, entry: int}>} $item
     * @param array<int, int> $targets The kept title's line of each line of the merged title moved so far.
     * @return Result<int>
     */
    private function counterpart(int $titleId, array $item, string $now, array $targets): Result
    {
        $entryIds = [];
        foreach ($item['entries'] as $entry) {
            $volumeId = $this->identity->findOrCreateMediaVolume($titleId, $entry['volume'], $now, $entry['edition']);
            $entryId = $volumeId < 1 ? null : $this->identity->findOrCreateMediaEntry($titleId, $volumeId, $entry['entry'], $now);
            if ($entryId === null || $entryId < 1) {
                return Result::databaseFailure('Could not find or create entry ' . $entry['entry'] . ' on title ' . $titleId . '.')->withCategory(LogCategory::forClass(self::class));
            }
            $entryIds[] = $entryId;
        }
        $place = match (true) {
            $item['kind'] === MediaItemKind::COMPANION => null,
            $item['kind'] === MediaItemKind::EXTRA && $item['extraKey'] !== null => FilePlace::extra($titleId, $item['extraKey']),
            $entryIds !== [] => FilePlace::entries($titleId, $entryIds, $item['part']),
            $item['film'] => FilePlace::film($titleId, $item['part']),
            default => FilePlace::unidentified($titleId, $item['part']),
        };
        if ($place === null) {
            $video = $item['video'] === null ? null : ($targets[$item['video']] ?? null);
            $extra = $video === null && $item['extraKey'] !== null ? $this->identity->findExtraForCompanion($titleId, $item['extraKey']) : Result::successWithNullableInt(null);
            if ($extra->isFailure()) {
                return $extra;
            }
            $place = $video === null ? FilePlace::sideFile($titleId, $entryIds, $item['part'], $extra->getValue()) : FilePlace::besideVideo($titleId, $video);
        }

        return $this->identity->lineForMergedVersions($place, $item['id'], $now);
    }
}
