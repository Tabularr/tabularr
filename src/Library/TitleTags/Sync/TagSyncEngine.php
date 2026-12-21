<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagReferenceStore;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagService;
use Closure;

/**
 * Previews and applies one connection's tag sync.
 *
 * The preview is the plan with nothing written. The apply builds the same plan inside one
 * `MediaWriteTransaction` and writes its rows: links for imported remote tags with the tags
 * they create, new remote names, and the links whose remote tag the app deleted. The pull of
 * the new links' assignments runs after the commit, scoped to those links.
 */
final class TagSyncEngine
{
    private const string CATEGORY = self::class;

    /** The refusal of a confirm whose plan changed since its preview. */
    public const string CHANGED_SINCE_PREVIEW = 'The connection changed since the preview. Check the rows again before you confirm.';

    public function __construct(
        private readonly TagSyncSettingsService $settingsService,
        private readonly TagSyncRepository $repository,
        private readonly TagSyncPlanner $planner,
        private readonly TagGroupService $groupService,
        private readonly TagGroupRepository $groupRepository,
        private readonly TitleTagService $titleTagService,
        private readonly TitleTagRepository $titleTagRepository,
        private readonly TitleTagReferenceStore $referenceStore,
        private readonly TitleTagIntegrationService $integration,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TagSkipRepository $skips,
        private readonly \App\Library\TitleTags\TitleTagInboundSync $reads,
    ) {}

    /**
     * The plan a sync of this connection would apply now, writing nothing.
     *
     * With `$input` the plan uses the settings a save of it would store, so the settings dialog
     * previews before Save and the first switch from Off previews its target mode.
     * `$choices` are the rows the user changed in the preview.
     *
     * @param array<string, mixed>|null $input
     * @return Result<TagSyncPlan>
     */
    public function preview(int $connectionId, ?array $input = null, ?TagSyncChoices $choices = null): Result
    {
        $connection = $this->settingsService->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }
        $settings = $input === null
            ? Result::successWithObject($connection->getValue()->settings)
            : $this->settingsService->candidate($connectionId, $input);
        if ($settings->isFailure()) {
            return $settings;
        }

        return $this->plan($connection->getValue(), $settings->getValue(), $choices);
    }

    /**
     * Applies this connection's plan under its saved settings, then pulls the assignments of
     * the links it created.
     *
     * @return Result<TagSyncApplied>
     */
    public function apply(int $connectionId): Result
    {
        $connection = $this->settingsService->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }

        return $this->applyPlanned(
            $connection->getValue(),
            fn(): Result => $this->plan($connection->getValue(), $connection->getValue()->settings, null),
        );
    }

    /**
     * Applies the plan a preview showed, as TITLE_TAG_SYNC.md "Preview and application" says: the
     * settings of `$input` with the preview's choices, saved and written in one transaction.
     *
     * A plan whose fingerprint differs from `$fingerprint` writes nothing, not even the
     * settings, and answers with an unexpected value failure the caller shows as a changed
     * connection.
     *
     * @param array<string, mixed> $input
     * @return Result<TagSyncApplied>
     */
    public function applyPreviewed(int $connectionId, array $input, TagSyncChoices $choices, string $fingerprint): Result
    {
        $connection = $this->settingsService->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }

        return $this->applyPlanned($connection->getValue(), function () use ($connection, $connectionId, $input, $choices, $fingerprint): Result {
            $settings = $this->settingsService->candidate($connectionId, $input);
            if ($settings->isFailure()) {
                return $settings;
            }
            $plan = $this->plan($connection->getValue(), $settings->getValue(), $choices);
            if ($plan->isFailure()) {
                return $plan;
            }
            if (!hash_equals($plan->getValue()->fingerprint(), $fingerprint)) {
                return Result::unexpectedValueFailure(self::CHANGED_SINCE_PREVIEW, LogLevel::Notice)->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $saved = $this->settingsService->save($connectionId, $input);
            if ($saved->isFailure()) {
                return $saved;
            }

            return $plan;
        });
    }

    /**
     * Builds a plan inside one write transaction and writes it, then pulls the assignments of
     * the links it created.
     *
     * @param Closure(): Result<TagSyncPlan> $planned
     * @return Result<TagSyncApplied>
     */
    private function applyPlanned(TagSyncConnection $connection, Closure $planned): Result
    {
        /** @var list<int> $linkIds */
        $linkIds = [];
        $outcome = $this->mediaWriteTransaction->run(function () use ($planned, &$linkIds): Result {
            $plan = $planned();
            if ($plan->isFailure()) {
                return $plan;
            }
            $written = $this->write($plan->getValue());
            if ($written->isFailure()) {
                return $written;
            }
            $linkIds = $written->getValue();

            return $plan;
        });
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The tag sync transaction could not be completed.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($outcome->isFailure()) {
            return $outcome;
        }
        /** @var TagSyncPlan $plan */
        $plan = $outcome->getValue();

        $added = 0;
        $removed = 0;
        if ($linkIds !== []) {
            $pulled = $this->reads->readTags(null, $linkIds);
            if ($pulled->isFailure()) {
                return $pulled;
            }
            $added = $pulled->getValue()['added'];
            $removed = $pulled->getValue()['removed'];
        }

        $counts = $plan->counts();

        return Result::successWithObject(
            TagSyncApplied::of($plan, $linkIds, $added, $removed),
            sprintf(
                'Synced tags of %s: %s created, %s linked by name, %s for review, %s skipped, %s renamed, %s deleted there%s; +%s.',
                LogText::name($connection->name),
                CountFormatter::format($counts['created']),
                CountFormatter::format($counts['linked']),
                CountFormatter::format($counts['review']),
                CountFormatter::format($counts['skipped']),
                CountFormatter::format($counts['renamed']),
                CountFormatter::format($counts['remote_deleted']),
                $counts['archived_in_use'] > 0 ? ', ' . TagSyncPlan::archivedInUseClause($counts['archived_in_use']) : '',
                CountFormatter::withNoun($added, 'assignment', 'assignments'),
            ),
            array_sum($counts) === 0 && $added === 0 && $removed === 0 ? LogLevel::Debug : LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<TagSyncPlan> */
    private function plan(TagSyncConnection $connection, TagSyncSettings $settings, ?TagSyncChoices $choices): Result
    {
        $groups = $this->groupService->joinMatcher();
        if ($groups->isFailure()) {
            return $groups;
        }
        $snapshot = $this->repository->loadSnapshot($connection);
        if ($snapshot->isFailure()) {
            return $snapshot;
        }

        return $this->planner->plan(
            $connection,
            $settings,
            $snapshot->getValue(),
            $groups->getValue(),
            fn(int $tagId, array $mappingIds): Result => $this->tagUsedBeyondLinks($tagId, $mappingIds),
            $choices,
        );
    }

    /**
     * Writes a plan's rows inside the caller's transaction. Links whose remote tag was deleted
     * go before their tags change, and before new links, so a tag they free or archive is
     * what the new rows were resolved against.
     *
     * @return Result<list<int>> the links created
     */
    private function write(TagSyncPlan $plan): Result
    {
        $connectionId = $plan->connection->connectionId;
        $deleted = $plan->rowsOf(TagSyncRowKind::RemoteDeleted);
        foreach ($deleted as $row) {
            $removed = $this->integration->deleteLinkRows((int) $row->mappingId);
            if ($removed->isFailure()) {
                return $removed;
            }
        }
        foreach ($deleted as $row) {
            $changed = match ($row->deleteOutcome) {
                TagRemoteDeleteOutcome::Archive, TagRemoteDeleteOutcome::ArchiveInsteadOfDelete
                    => $this->titleTagRepository->archiveAsRemoteDeleted((int) $row->tagId, $connectionId),
                TagRemoteDeleteOutcome::Delete => $this->titleTagRepository->delete((int) $row->tagId),
                default => null,
            };
            if ($changed !== null && $changed->isFailure()) {
                return $changed;
            }
        }

        foreach ($plan->rowsOf(TagSyncRowKind::Rename) as $row) {
            $renamed = $this->repository->renameLink((int) $row->mappingId, $row->remoteName);
            if ($renamed->isFailure()) {
                return $renamed;
            }
        }

        $direction = $plan->settings->direction === TagSyncDirection::Both ? 'bidirectional' : 'inbound';
        $grouped = [];
        $linkIds = [];
        foreach ($plan->rowsOf(TagSyncRowKind::Import) as $row) {
            $tagId = $this->landingTag($row, $grouped, $connectionId);
            if ($tagId->isFailure()) {
                return $tagId;
            }
            $link = $this->integration->insertLink($connectionId, $row->remoteKey, $row->remoteName, $tagId->getValue(), $direction);
            if ($link->isFailure()) {
                return $link;
            }
            $linkIds[] = $link->getValue();
        }
        if ($linkIds !== []) {
            $cleared = $this->skips->removeLinked($connectionId);
            if ($cleared->isFailure()) {
                return $cleared;
            }
        }
        foreach ($grouped as $groupId => $tagIds) {
            $assigned = $this->groupRepository->assignTags($tagIds, $groupId);
            if ($assigned->isFailure()) {
                return $assigned;
            }
        }

        return Result::successWithArray($linkIds, 'Tag sync plan written.', LogLevel::Debug);
    }

    /**
     * The tag an Import row lands on: the existing tag, restored when its app had deleted it,
     * or a new tag.
     *
     * @param array<int, list<int>> $grouped by reference, group id to new tag ids
     * @return Result<int>
     */
    private function landingTag(TagSyncPlanRow $row, array &$grouped, int $connectionId): Result
    {
        $tagId = $row->tagId;
        if ($tagId !== null) {
            if ($row->resolution?->restoresTag === true) {
                $restored = $this->titleTagRepository->setArchived($tagId, false);
                if ($restored->isFailure()) {
                    return $restored;
                }
            }

            return Result::successWithInt($tagId, 'Landing tag found.', LogLevel::Debug);
        }

        $tag = $this->titleTagService->save(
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
        if ($tag->isFailure()) {
            return $tag;
        }
        $tagId = $tag->getValue()->id;
        if ($row->groupId !== null) {
            $grouped[$row->groupId][] = $tagId;
        }

        return Result::successWithInt($tagId, 'Landing tag created.', LogLevel::Debug);
    }

    /**
     * Whether a tag has a use besides the given links, which keeps Delete the Tag from
     * deleting it: another link, an assignment those links did not pull, a rule or
     * policy, or a saved filter, style or preset.
     *
     * @param list<int> $mappingIds
     * @return Result<bool>
     */
    private function tagUsedBeyondLinks(int $tagId, array $mappingIds): Result
    {
        $used = $this->repository->tagUsedBeyondLinks($tagId, $mappingIds);
        if ($used->isFailure() || $used->getValue()) {
            return $used;
        }
        $tag = $this->titleTagRepository->findById($tagId);
        if ($tag->isFailure()) {
            return $tag;
        }
        if ($tag->getValue() === null) {
            return Result::successWithBool(false, 'The tag is gone.', LogLevel::Debug);
        }
        $references = $this->referenceStore->countTitleTagReferences($tag->getValue()->tagKey);
        if ($references->isFailure()) {
            return $references;
        }

        return Result::successWithBool($references->getValue() > 0, 'Tag references counted.', LogLevel::Debug);
    }
}
