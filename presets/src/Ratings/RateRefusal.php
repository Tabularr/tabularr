<?php

declare(strict_types=1);

namespace PresetSite\Ratings;

/**
 * Why a person's rating of a preset is not taken.
 */
enum RateRefusal
{
    case Gone;
    case Tabularr;
    case Own;
    case Young;
    case Blocked;
    case Voided;
    case NotDownloaded;
    case Today;

    public function sentence(): string
    {
        return match ($this) {
            self::Gone          => 'The preset is not public any more.',
            self::Tabularr      => 'Presets that come with Tabularr are part of it, so they are not rated.',
            self::Own           => 'You cannot rate your own preset.',
            self::Young         => 'Your GitHub account is younger than 30 days, so it cannot rate yet.',
            self::Blocked       => 'This account cannot rate presets. Your account page says why.',
            self::Voided        => 'Ratings of this account do not count. Your account page says more.',
            self::NotDownloaded => 'Copy or download it while you are signed in, or say that you use it in Tabularr, and then rate it.',
            self::Today         => 'You rated 60 presets today. Rate this one tomorrow, after midnight UTC.',
        };
    }
}
