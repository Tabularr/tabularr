<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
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
    public function __construct(
        private readonly MediaWriteTransaction   $transaction,
        private readonly TitleMergeRepository    $merges,
        private readonly TitleFoldRepository     $folds,
        private readonly MediaIdentityRepository $identity,
        private readonly TitleTagChanges         $tagChanges,
        private readonly TitleHistory            $history,
        private readonly LoggerInterface         $logger,
    ) {}

    /**
     * Merges `$mergedId` into `$keptId`, and returns the id of the merge's row on the kept title.
     * It reads both titles again inside the transaction, and merges nothing when the first holds a
     * live file again, when either is merged already, or when the kept title holds no live file.
     *
     * @param string $evidence What showed the move: `files`, `away`, or `manager`, which the dialog names.
     * @return Result<int>
     */
    public function merge(int $mergedId, int $keptId, TitleChangeCause $cause, string $evidence, string $now): Result
    {
        $merged = $this->transaction->run(fn(): Result => $this->mergeInTransaction($mergedId, $keptId, $cause, $evidence, $now));
        if (!$merged instanceof Result) {
            return Result::databaseFailure('The merge of title ' . $mergedId . ' into title ' . $keptId . ' did not commit.')->withCategory(LogCategory::forClass(self::class));
        }
        if ($merged->isSuccess()) {
            $this->logger->info(sprintf('Title %d merged into title %d, because its files moved there (%s).', $mergedId, $keptId, $evidence), LogCategory::forClass(self::class));
        }

        return $merged;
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
     * The kept title's item for what an item of the merged title holds. A line of a film or of
     * episodes is one file's versions, so it gets a new line on the kept title, linked to the kept
     * title's episodes, and joins a line of the kept title only where that line holds the same file
     * moved there, by its bytes, as a renamed title folder that a scan read as a new title does. A
     * line of an extra gets a new line of the kept title's extra of the same key, which it joins the
     * same way, and an unidentified file keeps the rules a scan resolves a file with. A side file's
     * line gets a new side file's line that names the kept title's line of its video, which the
     * videos, read first, already have in `$targets`, or else links what its line linked.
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
        if ($item['kind'] === MediaItemKind::COMPANION) {
            $video = $item['video'] === null ? null : ($targets[$item['video']] ?? null);
            $extra = $video === null && $item['extraKey'] !== null ? $this->identity->findExtraForCompanion($titleId, $item['extraKey']) : Result::successWithNullableInt(null);
            if ($extra->isFailure()) {
                return $extra;
            }

            return $this->identity->lineForSideFile($titleId, $item['part'], $video, $video === null ? $entryIds : [], $extra->getValue(), $now);
        }
        if ($item['kind'] === MediaItemKind::EXTRA && $item['extraKey'] !== null) {
            return $this->identity->newLineForExtra($titleId, $item['extraKey'], $now, $item['id']);
        }
        if ($entryIds !== []) {
            return $this->identity->newLineForEntries($titleId, $entryIds, $item['part'], $now, $item['id']);
        }
        if ($item['film']) {
            return $this->identity->newLineForTitle($titleId, $item['part'], $now, $item['id']);
        }

        $created = $this->identity->createMediaItem($titleId, null, $now, $item['part']);

        return $created > 0
            ? Result::successWithInt($created)
            : Result::databaseFailure('Could not create an item on title ' . $titleId . ' for ' . LogText::name((string) $item['id']) . '.')->withCategory(LogCategory::forClass(self::class));
    }
}
