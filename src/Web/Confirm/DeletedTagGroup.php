<?php

declare(strict_types=1);

namespace App\Web\Confirm;

/** What Delete Group takes on the Title Tags page, as its dialog lists it. */
enum DeletedTagGroup implements Consequence
{
    case Group;
    case Membership;

    public function text(): string
    {
        return match ($this) {
            self::Group => 'The group, with its color, its icon, and the filters that add new tags to it',
            self::Membership => 'Which tags are in it, and which of them follow its color or icon',
        };
    }

    public function writes(): array
    {
        return match ($this) {
            self::Group => ['tag_groups'],
            self::Membership => ['tags.group_id', 'tags.follow_group_color', 'tags.follow_group_icon'],
        };
    }
}
