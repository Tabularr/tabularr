<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

/**
 * The files of a plan that trade names, where each takes the name of the next and the last takes the
 * name of the first, with the files of the plan that belong to one of them. A subtitle the plan renames
 * itself goes in the same step as its video, so no stop leaves it beside another video.
 */
final readonly class RenameRing
{
    /**
     * @param non-empty-list<string> $members
     * @param array<string, string> $along The member each file that belongs to one goes with, by its path.
     */
    public function __construct(
        public array $members,
        public array $along = [],
    ) {}

    /** @return non-empty-list<string> Every file of the plan the ring holds. */
    public function paths(): array
    {
        return [...$this->members, ...array_map(strval(...), array_keys($this->along))];
    }
}
