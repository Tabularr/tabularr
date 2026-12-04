<?php

declare(strict_types=1);

namespace App\MetadataProvider\NextEpisode;

/** How the number a series' next episode will have on disk stands in the provider's order. */
enum NextEpisodeFit: string
{
    case Same = 'same';
    case Other = 'other';
    case Missing = 'missing';

    public function label(): string
    {
        return match ($this) {
            self::Same    => 'Same Number',
            self::Other   => 'Another Number',
            self::Missing => 'Not in the Order',
        };
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return array_column(array_map(static fn(self $fit): array => [$fit->value, $fit->label()], self::cases()), 1, 0);
    }
}
