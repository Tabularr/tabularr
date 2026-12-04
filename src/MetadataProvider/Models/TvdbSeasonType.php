<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * TheTVDB's season types by the id it numbers them with, which `defaultSeasonType` names for the
 * order TheTVDB treats as a series' main one. It is stored as that number in
 * `metadataprovider_titles.default_order_kind` and named in the builders by {@see label()}.
 *
 * The ids and names are those `/seasons/types` answered on 2026-11-29, as TheTVDB writes them. An
 * id TheTVDB adds later is no case here, so a series that names it keeps no default order until a
 * case is added.
 */
enum TvdbSeasonType: int
{
    case Aired = 1;
    case Dvd = 2;
    case Absolute = 3;
    case Alternate = 4;
    case Regional = 5;
    case AlternateDvd = 6;
    case AlternateTwo = 7;

    public function label(): string
    {
        return match ($this) {
            self::Aired        => 'Aired Order',
            self::Dvd          => 'DVD Order',
            self::Absolute     => 'Absolute Order',
            self::Alternate    => 'Alternate Order',
            self::Regional     => 'Regional Order',
            self::AlternateDvd => 'Alternate DVD Order',
            self::AlternateTwo => 'Alternate Order 2',
        };
    }

    /**
     * The name of each type, keyed by its stored number, which the builders and the cells read
     * as the code a row stores.
     *
     * @return array<int, string>
     */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::cases() as $case) {
            $labels[$case->value] = $case->label();
        }

        return $labels;
    }
}
