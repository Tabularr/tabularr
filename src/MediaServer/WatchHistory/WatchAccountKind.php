<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/** Whose account it is. */
enum WatchAccountKind: string
{
    case Owner = 'owner';
    case HomeUser = 'home_user';
    case Friend = 'friend';
    case User = 'user';

    public function label(): string
    {
        return match ($this) {
            self::Owner    => 'Owner',
            self::HomeUser => 'Home user',
            self::Friend   => 'Friend',
            self::User     => 'User',
        };
    }
}
