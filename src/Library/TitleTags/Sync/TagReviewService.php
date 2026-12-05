<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagService;

/** Handles the review choices and the remembered skips of app tags. */
final readonly class TagReviewService
{
    private const string CATEGORY = self::class;

    public function __construct(
        private TagSyncSettingsService $settings,
        private TagSyncEngine $engine,
        private TagSkipRepository $skips,
        private TitleTagIntegrationService $integration,
        private TitleTagRepository $tags,
        private TitleTagService $tagService,
        private TagGroupRepository $groups,
        private MediaWriteTransaction $transaction,
        private TitleTagPushDrainer $drainer,
        private TitleTagOwedPushRepository $owedPushes,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Lists the Review rows the sync planner currently derives, with their full resolution.
     *
     * A connection whose plan fails is listed with its reason, and the others still load.
     *
     * @return Result<TagReviewList>
     */
    public function review(?int $connectionId = null): Result
    {
        $connections = $this->settings->connections();
        if ($connections->isFailure()) {
            return $connections;
        }
        $rows = [];
        $failures = [];
        foreach ($connections->getValue() as $connection) {
            if ($connectionId !== null && $connection->connectionId !== $connectionId) {
                continue;
            }
            if ($connection->settings->mode !== TagSyncMode::Review) {
                continue;
            }
            $plan = $this->engine->preview($connection->connectionId)->log($this->resultHandler, __METHOD__);
            if ($plan->isFailure()) {
                $failures[] = ['connection' => $connection, 'message' => ReaderMessage::of($plan)];
                continue;
            }
            foreach ($plan->getValue()->rowsOf(TagSyncRowKind::Review) as $row) {
                $rows[] = ['connection' => $connection, 'row' => $row];
            }
        }

        return Result::successWithObject(new TagReviewList($rows, $failures), 'Tags for review loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Imports chosen Review rows, or links each to the chosen tag here.
     *
     * @param list<array{connection_id: int, remote_key: string}> $selection
     * @return Result<array{imported: int, added: int, removed: int, landings: list<TagReviewLanding>}>
     */
    public function import(array $selection, ?int $linkToTagId = null): Result
    {
        return $this->applySelection($selection, $linkToTagId, false);
    }

    /**
     * Remembers chosen Review rows, so the next sync leaves them out.
     *
     * @param list<array{connection_id: int, remote_key: string}> $selection
     * @return Result<int>
     */
    public function skip(array $selection): Result
    {
        $outcome = $this->transaction->run(function () use ($selection): Result {
            $rows = $this->selectedReviewRows($selection);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $item) {
                $saved = $this->skips->markSkipped($item['connection']->connectionId, $item['row']->remoteKey);
                if ($saved->isFailure()) {
                    return $saved;
                }
            }

            return Result::successWithInt(count($rows->getValue()), 'Connection tags skipped.');
        });

        return $outcome instanceof Result
            ? $outcome->withCategory(LogCategory::forClass(self::CATEGORY))
            : Result::databaseFailure('The tag review transaction could not be completed.')->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Removes a saved skip and imports that app tag in the same request.
     *
     * A filtered tag can also be imported explicitly. Automatic and All are used only for
     * this plan, so the connection's saved mode and filters stay as they were.
     *
     * @return Result<array{imported: int, added: int, removed: int, landings: list<TagReviewLanding>}>
     */
    public function restore(int $connectionId, string $remoteKey, ?int $linkToTagId = null): Result
    {
        return $this->applySelection([['connection_id' => $connectionId, 'remote_key' => $remoteKey]], $linkToTagId, true);
    }

    /**
     * Removes a saved block so the connection's next sync handles the app tag by its mode.
     *
     * @return Result<int>
     */
    public function unblock(int $connectionId, string $remoteKey): Result
    {
        if (trim($remoteKey) === '') {
            return Result::invalidArgumentFailure('Choose a connection tag to unblock.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $connection = $this->settings->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }
        $removed = $this->skips->removeUnlinked($connectionId, $remoteKey);
        if ($removed->isFailure()) {
            return $removed;
        }
        if ($removed->getValue() === 0) {
            return Result::invalidArgumentFailure('This connection tag is no longer unlinked.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::successWithInt($removed->getValue(), 'Connection tag unblocked.')->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Removes a link and its pulled assignments, and remembers the app tag as unlinked.
     *
     * An explicit remote clear drains before the link is removed. A failed delivery keeps the
     * link and its queued removals for retry.
     *
     * @return Result<int>
     */
    public function unlink(int $connectionId, string $remoteKey, bool $clearRemote = false): Result
    {
        $connection = $this->settings->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }
        $remoteKey = trim($remoteKey);
        if ($remoteKey === '') {
            return Result::invalidArgumentFailure('Choose a connection tag to unlink.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $mapping = $this->integration->mappingIdFor($connectionId, $remoteKey);
        if ($mapping->isFailure()) {
            return $mapping;
        }
        $mappingId = $mapping->getValue();
        if ($mappingId === 0) {
            return Result::invalidArgumentFailure('This connection tag is not linked.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($clearRemote) {
            $mayClear = $this->skips->linkCanClearRemote($mappingId);
            if ($mayClear->isFailure()) {
                return $mayClear;
            }
            if (!$mayClear->getValue()) {
                return Result::invalidArgumentFailure('Only a link that pushes to the linked connection can clear its remote tags.')
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $queued = $this->integration->queueRemoteClear($mappingId);
            if ($queued->isFailure()) {
                return $queued;
            }
            $drained = $this->drainer->drainAll();
            if ($drained->isFailure()) {
                return $drained;
            }
            $pending = $this->owedPushes->pendingForMapping($mappingId);
            if ($pending->isFailure()) {
                return $pending;
            }
            if ($pending->getValue() > 0) {
                return Result::invalidArgumentFailure(
                    sprintf('%s tag removal(s) did not reach the linked connection. The link was kept for retry.', CountFormatter::format($pending->getValue())),
                    LogLevel::Error,
                )->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        $outcome = $this->transaction->run(function () use ($connectionId, $remoteKey, $mappingId): Result {
            $current = $this->integration->mappingIdFor($connectionId, $remoteKey);
            if ($current->isFailure()) {
                return $current;
            }
            if ($current->getValue() !== $mappingId) {
                return Result::invalidArgumentFailure('This connection tag link changed. Open it again before unlinking.');
            }
            $saved = $this->skips->markUnlinked($connectionId, $remoteKey);
            if ($saved->isFailure()) {
                return $saved;
            }
            $deleted = $this->integration->deleteLinkRows($mappingId);
            if ($deleted->isFailure()) {
                return $deleted;
            }

            return Result::successWithInt($deleted->getValue(), 'Connection tag unlinked.');
        });

        return $outcome instanceof Result
            ? $outcome->withCategory(LogCategory::forClass(self::CATEGORY))
            : Result::databaseFailure('The tag unlink transaction could not be completed.')->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Applies only the chosen rows of a fresh plan inside one write transaction.
     *
     * @param list<array{connection_id: int, remote_key: string}> $selection
     * @return Result<array{imported: int, added: int, removed: int, landings: list<TagReviewLanding>}>
     */
    private function applySelection(array $selection, ?int $linkToTagId, bool $restore): Result
    {
        $linkIds = [];
        $landings = [];
        $outcome = $this->transaction->run(function () use ($selection, $linkToTagId, $restore, &$linkIds, &$landings): Result {
            $chosenLabel = '';
            if ($linkToTagId !== null) {
                $tag = $this->tags->findById($linkToTagId);
                if ($tag->isFailure()) {
                    return $tag;
                }
                if ($tag->getValue() === null || $tag->getValue()->isArchived) {
                    return Result::invalidArgumentFailure('Choose a tag here that is not archived.');
                }
                $chosenLabel = $tag->getValue()->label;
            }
            $normalized = self::normalizeSelection($selection);
            if ($normalized->isFailure()) {
                return $normalized;
            }
            $grouped = [];
            $imported = 0;
            foreach ($normalized->getValue() as $connectionId => $keys) {
                $choice = array_map(
                    static fn(string $key): array => ['connection_id' => $connectionId, 'remote_key' => $key],
                    $keys,
                );
                $rows = $restore ? $this->restoredRows($choice) : $this->selectedReviewRows($choice);
                if ($rows->isFailure()) {
                    return $rows;
                }
                foreach ($rows->getValue() as $item) {
                    $row = $item['row'];
                    $connection = $item['connection'];
                    $tagId = $linkToTagId;
                    if ($tagId === null) {
                        $landing = $this->landingTag($row, $grouped, $connection->connectionId);
                        if ($landing->isFailure()) {
                            return $landing;
                        }
                        $tagId = $landing->getValue();
                    }
                    $direction = $connection->settings->direction === TagSyncDirection::Both ? 'bidirectional' : 'inbound';
                    $linked = $this->integration->insertLink(
                        $connection->connectionId,
                        $row->remoteKey,
                        $row->remoteName,
                        $tagId,
                        $direction,
                    );
                    if ($linked->isFailure()) {
                        return $linked;
                    }
                    $linkIds[] = $linked->getValue();
                    $landings[] = $linkToTagId === null
                        ? TagReviewLanding::planned($connection->name, $row, $tagId)
                        : TagReviewLanding::chosen($connection->name, $row->remoteName, $tagId, $chosenLabel);
                    $imported++;
                }
            }
            foreach ($grouped as $groupId => $tagIds) {
                $assigned = $this->groups->assignTags($tagIds, $groupId);
                if ($assigned->isFailure()) {
                    return $assigned;
                }
            }

            return Result::successWithInt($imported, 'Connection tags imported.');
        });
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The tag review transaction could not be completed.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($outcome->isFailure()) {
            return $outcome->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $added = 0;
        $removed = 0;
        if ($linkIds !== []) {
            $pulled = $this->integration->syncInbound(null, $linkIds);
            if ($pulled->isFailure()) {
                return $pulled;
            }
            $added = $pulled->getValue()['added'];
            $removed = $pulled->getValue()['removed'];
        }

        return Result::successWithArray(
            ['imported' => $outcome->getValue(), 'added' => $added, 'removed' => $removed, 'landings' => $landings],
            'Connection tags imported.',
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Resolves selected Review rows from plans built against the current database state.
     *
     * @param list<array{connection_id: int, remote_key: string}> $selection
     * @return Result<list<array{connection: TagSyncConnection, row: TagSyncPlanRow}>>
     */
    private function selectedReviewRows(array $selection): Result
    {
        $normalized = self::normalizeSelection($selection);
        if ($normalized->isFailure()) {
            return $normalized;
        }
        $rows = [];
        foreach ($normalized->getValue() as $connectionId => $keys) {
            $connection = $this->settings->connection($connectionId);
            if ($connection->isFailure()) {
                return $connection;
            }
            if ($connection->getValue()->settings->mode !== TagSyncMode::Review) {
                return Result::invalidArgumentFailure('The connection is not on Review.');
            }
            $plan = $this->engine->preview($connectionId);
            if ($plan->isFailure()) {
                return $plan;
            }
            $byKey = [];
            foreach ($plan->getValue()->rowsOf(TagSyncRowKind::Review) as $row) {
                $byKey[UnicodeLower::lower($row->remoteKey)] = $row;
            }
            foreach ($keys as $key) {
                if (!isset($byKey[UnicodeLower::lower($key)])) {
                    return Result::invalidArgumentFailure(sprintf('The connection tag "%s" is no longer waiting for review.', $key));
                }
                $rows[] = ['connection' => $connection->getValue(), 'row' => $byKey[UnicodeLower::lower($key)]];
            }
        }

        return Result::successWithArray($rows, 'Review rows selected.', LogLevel::Debug);
    }

    /**
     * Removes a saved skip and plans an explicit import, including a filtered app tag.
     *
     * @param list<array{connection_id: int, remote_key: string}> $selection
     * @return Result<list<array{connection: TagSyncConnection, row: TagSyncPlanRow}>>
     */
    private function restoredRows(array $selection): Result
    {
        $normalized = self::normalizeSelection($selection);
        if ($normalized->isFailure()) {
            return $normalized;
        }
        $rows = [];
        foreach ($normalized->getValue() as $connectionId => $keys) {
            $connection = $this->settings->connection($connectionId);
            if ($connection->isFailure()) {
                return $connection;
            }
            foreach ($keys as $key) {
                $mapping = $this->integration->mappingIdFor($connectionId, $key);
                if ($mapping->isFailure()) {
                    return $mapping;
                }
                if ($mapping->getValue() > 0) {
                    return Result::invalidArgumentFailure(sprintf('The connection tag "%s" is already linked.', $key));
                }
                $removed = $this->skips->remove($connectionId, $key);
                if ($removed->isFailure()) {
                    return $removed;
                }
            }
            $plan = $this->engine->preview($connectionId, ['mode' => 'automatic', 'scope' => 'all']);
            if ($plan->isFailure()) {
                return $plan;
            }
            $byKey = [];
            foreach ($plan->getValue()->rowsOf(TagSyncRowKind::Import) as $row) {
                $byKey[UnicodeLower::lower($row->remoteKey)] = $row;
            }
            foreach ($keys as $key) {
                if (!isset($byKey[UnicodeLower::lower($key)])) {
                    return Result::invalidArgumentFailure(sprintf('The connection tag "%s" cannot be imported. Check its skip reason.', $key));
                }
                $rows[] = ['connection' => $connection->getValue(), 'row' => $byKey[UnicodeLower::lower($key)]];
            }
        }

        return Result::successWithArray($rows, 'Connection tags restored.', LogLevel::Debug);
    }

    /**
     * Reuses the tag and appearance resolved in the preview, or creates the planned tag.
     *
     * @param array<int, list<int>> $grouped
     * @return Result<int>
     */
    private function landingTag(TagSyncPlanRow $row, array &$grouped, int $connectionId): Result
    {
        if ($row->tagId !== null) {
            if ($row->resolution?->restoresTag === true) {
                $restored = $this->tags->setArchived($row->tagId, false);
                if ($restored->isFailure()) {
                    return $restored;
                }
            }

            return Result::successWithInt($row->tagId, 'Landing tag found.', LogLevel::Debug);
        }
        $saved = $this->tagService->save(
            null,
            (string) $row->tagLabel,
            '',
            $row->color,
            $row->icon,
            createdBySyncConnectionId: $connectionId,
            followGroupColor: $row->followGroupColor,
            followGroupIcon: $row->followGroupIcon,
            showInMediaPanel: $row->showInMediaPanel,
        );
        if ($saved->isFailure()) {
            return $saved;
        }
        $tagId = $saved->getValue()->id;
        if ($row->groupId !== null) {
            $grouped[$row->groupId][] = $tagId;
        }

        return Result::successWithInt($tagId, 'Landing tag created.', LogLevel::Debug);
    }

    /**
     * Deduplicates remote keys without case and preserves the user's connection order.
     *
     * @param list<array{connection_id: int, remote_key: string}> $selection
     * @return Result<array<int, list<string>>>
     */
    private static function normalizeSelection(array $selection): Result
    {
        $keys = [];
        foreach ($selection as $item) {
            $connectionId = $item['connection_id'];
            $key = trim($item['remote_key']);
            if ($connectionId < 1 || $key === '') {
                return Result::invalidArgumentFailure('Choose a connection tag.');
            }
            $keys[$connectionId][UnicodeLower::lower($key)] ??= $key;
        }
        if ($keys === []) {
            return Result::invalidArgumentFailure('Choose at least one connection tag.');
        }

        return Result::successWithArray(
            array_map(static fn(array $set): array => array_values($set), $keys),
            'Connection tags selected.',
            LogLevel::Debug,
        );
    }
}
