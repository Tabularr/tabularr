<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\CssNamedColor;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;

/**
 * Validates and coordinates title-tag catalog and assignment mutations.
 *
 * All multi-statement operations run through the shared library
 * transaction so provenance is never partially moved or replaced.
 *
 * An assignment change enqueues its remote pushes inside that transaction and sends
 * them once it has committed. The send is best effort: what it cannot deliver stays
 * as owed pushes for Sync Title Tags.
 */
final class TitleTagService
{
    /** The most characters of a tag's description, here and in a tag set. */
    public const int DESCRIPTION_MAX_LENGTH = 500;

    public function __construct(
        private readonly TitleTagRepository $titleTagRepository,
        private readonly TitleTagAssignmentRepository $assignmentRepository,
        private readonly TitleTagReferenceStore $referenceStore,
        private readonly TitleTagPinStore $pinStore,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitleTagPushEnqueuer $pushEnqueuer,
        private readonly TitleTagPushDrainer $pushDrainer,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<TitleTag> */
    public function save(
        ?int $id,
        string $label,
        string $description = '',
        ?string $color = null,
        ?string $icon = null,
        int $sortOrder = 0,
        ?int $createdBySyncConnectionId = null,
        ?bool $followGroupColor = null,
        ?bool $followGroupIcon = null,
        ?bool $showInMediaPanel = null,
    ): Result {
        $label = trim($label);
        if ($label === '') {
            return Result::invalidArgumentFailure('Title tag label is required.');
        }
        if (InvalidUtf8::isIn($label)) {
            return Result::invalidArgumentFailure('Title tag labels must be valid UTF-8 text.');
        }
        if (mb_strlen($label) > SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH) {
            return Result::invalidArgumentFailure(sprintf(
                'Title tag labels must be %s characters or fewer.',
                CountFormatter::format(SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH),
            ));
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $label) === 1) {
            return Result::invalidArgumentFailure('Title tag labels cannot contain control characters.');
        }

        $description = trim($description);
        if (mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
            return Result::invalidArgumentFailure(sprintf('Title tag descriptions must be %d characters or fewer.', self::DESCRIPTION_MAX_LENGTH));
        }

        $color = self::emptyToNull($color);
        if ($color !== null && !self::isValidColor($color)) {
            return Result::invalidArgumentFailure(
                'Title tag color must be a palette color, CSS color name, or six-digit hex.',
            );
        }

        $icon = self::emptyToNull($icon);
        $iconError = self::iconValidationError($icon);
        if ($iconError !== null) {
            return Result::invalidArgumentFailure($iconError);
        }

        $normalized = self::normalizeLabel($label);
        if ($id === null || $id <= 0) {
            return $this->titleTagRepository->create(
                $label,
                $normalized,
                $description,
                $color,
                $icon,
                $createdBySyncConnectionId,
                $followGroupColor ?? false,
                $followGroupIcon ?? false,
                $showInMediaPanel ?? true,
            );
        }

        return $this->titleTagRepository->update(
            $id,
            $label,
            $normalized,
            $description,
            $color,
            $icon,
            $sortOrder,
            $followGroupColor,
            $followGroupIcon,
            $showInMediaPanel,
        );
    }

    /**
     * Applies color, icon and media panel choices to selected active tags in one transaction.
     *
     * @param list<int> $ids
     * @return Result<int> Tags the action reached.
     */
    public function setAppearanceMany(array $ids, string $colorAction, ?string $color, string $iconAction, ?string $icon, string $panelAction = 'keep'): Result
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::invalidArgumentFailure('Choose at least one tag.');
        }
        if (!in_array($colorAction, ['keep', 'set', 'group', 'clear'], true)
            || !in_array($iconAction, ['keep', 'set', 'group', 'clear'], true)
            || !in_array($panelAction, ['keep', 'shown', 'hidden'], true)
            || ($colorAction === 'keep' && $iconAction === 'keep' && $panelAction === 'keep')) {
            return Result::invalidArgumentFailure('Choose a color, icon, or Media Panel change.');
        }
        if ($colorAction === 'set' && ($color === null || !self::isValidColor($color))) {
            return Result::invalidArgumentFailure('Choose a valid color.');
        }
        if ($iconAction === 'set' && ($icon === null || self::iconValidationError($icon) !== null)) {
            return Result::invalidArgumentFailure('Choose a valid icon.');
        }

        $outcome = $this->mediaWriteTransaction->run(
            fn(): Result => $this->titleTagRepository->setAppearanceMany($ids, $colorAction, $color, $iconAction, $icon, $panelAction === 'keep' ? null : $panelAction === 'shown'),
        );

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The tag appearance change could not be completed.');
    }

    /**
     * Changes panel visibility for selected active tags in one transaction.
     * @param list<int> $ids
     * @return Result<int>
     */
    public function setPanelVisibilityMany(array $ids, bool $shown): Result
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::invalidArgumentFailure('Choose at least one tag.');
        }

        $outcome = $this->mediaWriteTransaction->run(
            fn(): Result => $this->titleTagRepository->setPanelVisibilityMany($ids, $shown),
        );

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The tag visibility change could not be completed.');
    }

    /** @return Result<int> */
    public function setArchived(int $id, bool $archived): Result
    {
        if ($id <= 0) {
            return Result::invalidArgumentFailure('Choose a title tag.');
        }

        // A restore also queues the rules that give the tag. A starter's save restores its tag
        // inside the rule's own transaction, so this opens none of its own.
        $result = $this->titleTagRepository->setArchived($id, $archived);
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithInt(
            $result->getValue(),
            $archived ? 'Title tag archived.' : 'Title tag restored.',
        );
    }

    /**
     * Archives or restores a selection of tags in one transaction.
     *
     * @param list<int> $ids
     * @return Result<int> Tags whose state changed.
     */
    public function setArchivedMany(array $ids, bool $archived): Result
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return Result::invalidArgumentFailure('Choose at least one title tag.');
        }

        $outcome = $this->mediaWriteTransaction->run(
            fn(): Result => $this->titleTagRepository->setArchivedMany($ids, $archived),
        );
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The archive transaction could not be completed.');
        }
        if ($outcome->isFailure()) {
            return $outcome;
        }

        $changed = $outcome->getValue();
        if ($changed === 0) {
            return Result::successWithInt(0, $archived ? 'The selected tags were already archived.' : 'The selected tags were not archived.', LogLevel::Debug);
        }
        $tags = CountFormatter::withNoun($changed, 'tag', 'tags');

        return Result::successWithInt($changed, $archived ? $tags . ' archived.' : $tags . ' restored.');
    }

    /** @return Result<int> */
    public function merge(int $sourceTagId, int $targetTagId): Result
    {
        if ($sourceTagId <= 0 || $targetTagId <= 0 || $sourceTagId === $targetTagId) {
            return Result::invalidArgumentFailure('Choose two different title tags to merge.');
        }

        $source = $this->titleTagRepository->findById($sourceTagId);
        if ($source->isFailure()) {
            return $source;
        }
        if ($source->getValue() === null) {
            return Result::invalidArgumentFailure('The source title tag no longer exists.');
        }
        $target = $this->titleTagRepository->findById($targetTagId);
        if ($target->isFailure()) {
            return $target;
        }
        if ($target->getValue() === null) {
            return Result::invalidArgumentFailure('The target title tag no longer exists.');
        }

        $sourceTagKey = $source->getValue()->tagKey;
        $targetTagKey = $target->getValue()->tagKey;
        $outcome = $this->mediaWriteTransaction->run(function () use (
            $sourceTagId,
            $targetTagId,
            $sourceTagKey,
            $targetTagKey,
        ): Result {
            $moved = $this->assignmentRepository->moveAssignments($sourceTagId, $targetTagId);
            if ($moved->isFailure()) {
                return $moved;
            }

            $rewritten = $this->referenceStore->replaceTitleTagReferences($sourceTagKey, $targetTagKey);
            if ($rewritten->isFailure()) {
                return $rewritten;
            }

            // A path-nav pin names a tag by the stable key a saved preset uses, so it moves
            // with the merge rather than being dropped. Otherwise merging one tag into another
            // unpins the tag the user cared about.
            $repinned = $this->pinStore->replacePinnedTitleTag($sourceTagKey, $targetTagKey);
            if ($repinned->isFailure()) {
                return $repinned;
            }

            $automation = $this->titleTagRepository->moveAutomationDependencies(
                $sourceTagId,
                $targetTagId,
                $sourceTagKey,
                $targetTagKey,
            );
            if ($automation->isFailure()) {
                return $automation;
            }

            $deleted = $this->titleTagRepository->delete($sourceTagId);
            if ($deleted->isFailure()) {
                return $deleted;
            }

            return Result::successWithInt(
                $moved->getValue(),
                sprintf(
                    'Title tags merged; %s saved preset reference(s) updated.',
                    CountFormatter::format($rewritten->getValue()),
                ),
            );
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The title tag merge transaction could not be completed.');
    }

    /**
     * Replaces manual assignments for one title. Non-manual owners remain.
     *
     * Only the links of the tags whose manual assignment changed are asked what they owe. A link
     * of another tag would read a tag a person gave the title in the app, which no pull has read
     * yet, as one nobody wants there, and take it off.
     *
     * @param list<int> $tagIds
     * @return Result<int>
     */
    public function saveManualForTitle(int $mediaTitleId, array $tagIds, ?int $userId = null): Result
    {
        if ($mediaTitleId <= 0) {
            return Result::invalidArgumentFailure('Choose a media title.');
        }

        // The enqueue shares the transaction with the assignment change, because a request
        // that returned having changed a tag whose push was never queued would leave the remote
        // application wrong until someone ran the reconcile by hand.
        $outcome = $this->mediaWriteTransaction->run(function () use ($mediaTitleId, $tagIds, $userId): Result {
            $before = $this->assignmentRepository->manualTagIds($mediaTitleId);
            if ($before->isFailure()) {
                return $before;
            }
            $applied = $this->assignmentRepository->applyManualOperation(
                [$mediaTitleId],
                $tagIds,
                'replace',
                $userId,
            );
            if ($applied->isFailure()) {
                return $applied;
            }
            $after = $this->assignmentRepository->manualTagIds($mediaTitleId);
            if ($after->isFailure()) {
                return $after;
            }
            $changed = array_values(array_unique([
                ...array_diff($before->getValue(), $after->getValue()),
                ...array_diff($after->getValue(), $before->getValue()),
            ]));
            if ($changed === []) {
                return $applied;
            }
            $queued = $this->pushEnqueuer->enqueueForTitles([$mediaTitleId], $changed);

            return $queued->isFailure() ? $queued : $applied;
        });
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The title tag assignment transaction could not be completed.');
        }
        if ($outcome->isSuccess()) {
            $this->drainInline();
        }

        return $outcome;
    }

    public static function normalizeLabel(string $label): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($label)) ?? trim($label);
        return UnicodeLower::lower($collapsed);
    }

    /** Whether a tag or group color is one the shared picker offers: a palette token, hex or CSS name. */
    public static function isValidColor(string $color): bool
    {
        return in_array($color, TitleTag::COLOR_TOKENS, true)
            || preg_match('/^#[0-9a-f]{6}$/i', $color) === 1
            || CssNamedColor::hex($color) !== null;
    }

    /** The shared save and import error for an invalid optional icon. */
    public static function iconValidationError(?string $icon): ?string
    {
        $normalized = trim((string) $icon);
        if ($normalized === '') {
            return null;
        }
        if (mb_strlen($normalized) > 64) {
            return 'Title tag icons must be 64 characters or fewer.';
        }
        if (preg_match('/^fa-[a-z0-9]+(?:-[a-z0-9]+)*$/D', $normalized) !== 1) {
            return 'Title tag icons must be Font Awesome solid classes such as fa-shield.';
        }

        return null;
    }

    private static function emptyToNull(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Sends what the committed change queued, bounded so a bulk edit does not hold the
     * request open for every remote write.
     *
     * The drain never changes the caller's outcome. The local change is already
     * committed, and a remote that is down keeps its rows for the reconcile task.
     */
    private function drainInline(): void
    {
        $this->pushDrainer->drain(SettingsRegistry::TITLE_TAG_PUSH_INLINE_LIMIT)
            ->log($this->resultHandler, __METHOD__);
    }
}
