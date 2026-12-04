<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * What a file in a film's folder is to the film, as {@see FilmFileRoleParser} reads it from the
 * path.
 *
 * Each extra case's value is the suffix Plex reads for that type, so the suffix rule and the
 * stored value are one spelling. Two features on one part are versions of the film.
 */
enum FilmFileRole: string
{
    case Feature = 'feature';
    case DiscMember = 'disc';
    case Trailer = 'trailer';
    case BehindTheScenes = 'behindthescenes';
    case DeletedScene = 'deleted';
    case Featurette = 'featurette';
    case Interview = 'interview';
    case Scene = 'scene';
    case Short = 'short';
    case OtherExtra = 'other';

    /** True for every extra type, false for the feature and a disc member. */
    public function isExtra(): bool
    {
        return $this !== self::Feature && $this !== self::DiscMember;
    }

    /** The role's name as the web UI shows it, with Plex's `Other` read as Extra. */
    public function label(): string
    {
        return match ($this) {
            self::Feature => 'Feature',
            self::DiscMember => 'Disc',
            self::Trailer => 'Trailer',
            self::BehindTheScenes => 'Behind The Scenes',
            self::DeletedScene => 'Deleted Scene',
            self::Featurette => 'Featurette',
            self::Interview => 'Interview',
            self::Scene => 'Scene',
            self::Short => 'Short',
            self::OtherExtra => 'Extra',
        };
    }
}
