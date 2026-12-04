<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Models\TagGroupCounts;
use App\Library\TitleTags\Sync\TagFilterSet;
use App\Library\TitleTags\Sync\TagGroupJoinMatcher;

/**
 * Validates and applies changes to tag groups and to the group of each tag.
 *
 * A tag belongs to one group or none. Set Group by hand always wins over the join filters,
 * which the sync applies once, when it creates a tag.
 */
final class TagGroupService
{
    public function __construct(
        private readonly TagGroupRepository $repository,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
    ) {}

    /** @return Result<array<int|string, mixed>> The stored join filters, or the empty fallback with its diagnostic. */
    public static function joinFilters(TagGroup $group): Result
    {
        $json = $group->joinFiltersJson;
        $filters = trim($json) === '' ? [] : Json::decodeValue($json, $jsonError);
        $problem = '';
        if (!is_array($filters)) {
            $problem = StoredJsonProblem::row('tag_groups', 'join_filters_json', $group->id, $jsonError ?? 'Expected an array or object.', 'no join filters');
            $filters = [];
        }
        return Result::successWithArray($filters, $problem, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<TagGroup>> Every group in group order. */
    public function listGroups(): Result
    {
        return $this->repository->listGroups();
    }

    /** @return Result<TagGroup|null> */
    public function findById(int $id): Result
    {
        return $this->repository->findById($id);
    }

    /**
     * Creates a group after the existing ones when the id is null, or renames, recolors and
     * refilters an existing one.
     *
     * @param array<int|string, mixed> $joinFilters Filter rows of field, operator and value.
     * @return Result<TagGroup>
     */
    public function save(?int $id, string $name, ?string $color, array $joinFilters, ?string $icon = null): Result
    {
        $id = $id !== null && $id > 0 ? $id : null;
        $name = trim($name);
        if ($name === '') {
            return Result::invalidArgumentFailure('Group name is required.');
        }
        if (InvalidUtf8::isIn($name)) {
            return Result::invalidArgumentFailure('Group names must be valid UTF-8 text.');
        }
        if (mb_strlen($name) > SettingsRegistry::TITLE_TAG_GROUP_NAME_MAX_LENGTH) {
            return Result::invalidArgumentFailure(sprintf(
                'Group names must be %s characters or fewer.',
                CountFormatter::format(SettingsRegistry::TITLE_TAG_GROUP_NAME_MAX_LENGTH),
            ));
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return Result::invalidArgumentFailure('Group names cannot contain control characters.');
        }

        $color = trim((string) $color);
        $color = $color === '' ? null : $color;
        if ($color !== null && !TitleTagService::isValidColor($color)) {
            return Result::invalidArgumentFailure('Group color must be a palette color, CSS color name, or six-digit hex.');
        }
        $icon = trim((string) $icon);
        $icon = $icon === '' ? null : $icon;
        $iconError = TitleTagService::iconValidationError($icon);
        if ($iconError !== null) {
            return Result::invalidArgumentFailure($iconError);
        }

        $filters = TagFilterSet::fromArray($joinFilters);
        if ($filters->isFailure()) {
            return $filters;
        }
        $joinFiltersJson = Json::encodeValue($filters->getValue()->toArray());
        if ($joinFiltersJson === null) {
            return Result::invalidJsonFailure('Could not encode tag_groups.join_filters_json as JSON: ' . json_last_error_msg());
        }

        $normalized = TitleTagService::normalizeLabel($name);
        $taken = $this->repository->nameTaken($normalized, $id);
        if ($taken->isFailure()) {
            return $taken;
        }
        if ($taken->getValue()) {
            return Result::invalidArgumentFailure('A group with that name already exists.');
        }

        if ($id === null) {
            $created = $this->repository->create($name, $normalized, $color, $joinFiltersJson, $icon);
            if ($created->isFailure()) {
                return $created;
            }

            return $this->reload($created->getValue(), 'Group created.');
        }

        $updated = $this->repository->update($id, $name, $normalized, $color, $joinFiltersJson, $icon);
        if ($updated->isFailure()) {
            return $updated;
        }
        if ($updated->getValue() === 0) {
            return Result::invalidArgumentFailure('The group no longer exists.');
        }

        return $this->reload($id, 'Group saved.');
    }

    /**
     * Puts the groups in the given order, which names every group once.
     *
     * @param list<int> $groupIds
     * @return Result<int> Groups whose position changed.
     */
    public function reorder(array $groupIds): Result
    {
        $groups = $this->repository->listGroups();
        if ($groups->isFailure()) {
            return $groups;
        }
        $existing = array_map(static fn(TagGroup $group): int => $group->id, $groups->getValue());
        $requested = array_values(array_unique($groupIds));
        $sortedExisting = $existing;
        $sortedRequested = $requested;
        sort($sortedExisting);
        sort($sortedRequested);
        if (count($requested) !== count($groupIds) || $sortedRequested !== $sortedExisting) {
            return Result::invalidArgumentFailure('The order must name every group once. Reload the page and try again.');
        }

        $outcome = $this->mediaWriteTransaction->run(function () use ($requested): Result {
            $changed = 0;
            foreach ($requested as $position => $groupId) {
                $moved = $this->repository->setSortOrder($groupId, $position);
                if ($moved->isFailure()) {
                    return $moved;
                }
                $changed += $moved->getValue();
            }

            return Result::successWithInt($changed, 'Groups reordered.', $changed === 0 ? LogLevel::Debug : LogLevel::Info);
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The group reorder transaction could not be completed.');
    }

    /**
     * Deletes a group and leaves its tags ungrouped. Nothing else names a group.
     *
     * @return Result<int> Tags ungrouped.
     */
    public function delete(int $id): Result
    {
        if ($id <= 0) {
            return Result::invalidArgumentFailure('Choose a group.');
        }

        $outcome = $this->mediaWriteTransaction->run(function () use ($id): Result {
            $ungrouped = $this->repository->ungroupTags($id);
            if ($ungrouped->isFailure()) {
                return $ungrouped;
            }
            $deleted = $this->repository->delete($id);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            if ($deleted->getValue() === 0) {
                return Result::invalidArgumentFailure('The group no longer exists.');
            }

            return Result::successWithInt(
                $ungrouped->getValue(),
                sprintf('Group deleted. %s now ungrouped.', self::tagCountPhrase($ungrouped->getValue())),
            );
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The group delete transaction could not be completed.');
    }

    /**
     * Sets the group of many tags, or clears it when the group id is null.
     *
     * @param list<int> $tagIds
     * @return Result<int> Tags whose group changed.
     */
    public function setGroup(array $tagIds, ?int $groupId): Result
    {
        $tagIds = array_values(array_unique(array_filter($tagIds, static fn(int $id): bool => $id > 0)));
        if ($tagIds === []) {
            return Result::invalidArgumentFailure('Choose at least one tag.');
        }
        if ($groupId !== null) {
            $group = $this->repository->findById($groupId);
            if ($group->isFailure()) {
                return $group;
            }
            if ($group->getValue() === null) {
                return Result::invalidArgumentFailure('The group no longer exists.');
            }
        }

        $outcome = $this->mediaWriteTransaction->run(
            fn(): Result => $this->repository->assignTags($tagIds, $groupId),
        );
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The set group transaction could not be completed.');
        }
        if ($outcome->isFailure()) {
            return $outcome;
        }

        $changed = $outcome->getValue();
        $message = $groupId === null
            ? sprintf('%s moved to Ungrouped.', self::tagCountPhrase($changed))
            : sprintf('%s moved to the group.', self::tagCountPhrase($changed));

        return Result::successWithInt($changed, $message, $changed === 0 ? LogLevel::Debug : LogLevel::Info);
    }

    /**
     * The left nav's counts: each group in group order, and the ungrouped tags.
     *
     * @return Result<TagGroupCounts>
     */
    public function counts(): Result
    {
        return $this->repository->countTags();
    }

    /**
     * Loads every group's join filters once, for a sync that creates many tags.
     *
     * @return Result<TagGroupJoinMatcher>
     */
    public function joinMatcher(): Result
    {
        $groups = $this->repository->listGroups();
        if ($groups->isFailure()) {
            return $groups;
        }

        return TagGroupJoinMatcher::fromGroups($groups->getValue());
    }

    /** @return Result<TagGroup> */
    private function reload(int $id, string $message): Result
    {
        $group = $this->repository->findById($id);
        if ($group->isFailure()) {
            return $group;
        }
        if ($group->getValue() === null) {
            return Result::databaseFailure('The saved group could not be reloaded.')->withFailureReason(MessageAudience::Reader);
        }

        return Result::successWithObject($group->getValue(), $message);
    }

    private static function tagCountPhrase(int $count): string
    {
        return CountFormatter::withNoun($count, 'tag', 'tags');
    }
}
