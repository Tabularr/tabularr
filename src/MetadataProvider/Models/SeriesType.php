<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * The kind of show TMDB files a series under, stored as a small number in
 * `metadataprovider_titles.series_kind` and named in the builders by {@see label()}.
 *
 * TMDB answers the kind as a word in `type`, and {@see fromTmdb()} reads it. A word TMDB adds
 * later is no case here, so its series keeps no kind until a case is added for it.
 */
enum SeriesType: int
{
    case Scripted = 1;
    case Documentary = 2;
    case Reality = 3;
    case Miniseries = 4;
    case TalkShow = 5;
    case News = 6;
    case Video = 7;

    public function label(): string
    {
        return match ($this) {
            self::Scripted    => 'Scripted',
            self::Documentary => 'Documentary',
            self::Reality     => 'Reality',
            self::Miniseries  => 'Miniseries',
            self::TalkShow    => 'Talk Show',
            self::News        => 'News',
            self::Video       => 'Video',
        };
    }

    /** The kind TMDB's `type` word names, or null for a word that is none of them. */
    public static function fromTmdb(string $word): ?self
    {
        $word = strtolower(trim($word));
        foreach (self::cases() as $case) {
            if (strtolower($case->label()) === $word) {
                return $case;
            }
        }

        return null;
    }

    /**
     * The name of each kind, keyed by its stored number, which the builders and the cells read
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
