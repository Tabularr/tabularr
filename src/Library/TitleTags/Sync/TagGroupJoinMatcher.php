<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Library\TitleTags\Models\TagGroup;

/**
 * Chooses the group a new tag joins: the first group, in group order, with a join filter
 * that matches the tag. A group with no join filters takes no new tags.
 */
final readonly class TagGroupJoinMatcher
{
    /** @param list<array{group: TagGroup, filters: TagFilterSet}> $groups */
    private function __construct(private array $groups) {}

    /**
     * Parses each group's stored join filters, and fails naming the first group that holds an
     * invalid one.
     *
     * @param list<TagGroup> $groups In group order.
     * @return Result<self>
     */
    public static function fromGroups(array $groups): Result
    {
        $parsed = [];
        foreach ($groups as $group) {
            $filters = TagFilterSet::fromJson($group->joinFiltersJson);
            if ($filters->isFailure()) {
                return Result::invalidArgumentFailure(sprintf(
                    'The group %s has an invalid join filter. %s',
                    LogText::name($group->name),
                    ReaderMessage::of($filters),
                ), LogLevel::Error)->withCause($filters);
            }
            $parsed[] = ['group' => $group, 'filters' => $filters->getValue()];
        }

        return Result::successWithObject(new self($parsed));
    }

    /**
     * Returns the group a new tag with this name and title count joins, or null for none.
     *
     * @return Result<TagGroup|null>
     */
    public function groupFor(string $name, int $titles): Result
    {
        foreach ($this->groups as $entry) {
            $match = $entry['filters']->firstMatch($name, $titles);
            if ($match->isFailure()) {
                return $match;
            }
            if ($match->getValue() !== null) {
                return Result::successWithNullableObject($entry['group'], TagGroup::class);
            }
        }

        return Result::successWithNullableObject(null, TagGroup::class);
    }
}
