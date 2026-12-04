<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * The orders a series' episodes are numbered in, in the app's own vocabulary. See
 * docs/METADATA_PROVIDERS.md "Episode orders".
 *
 * Every source names its orders in its own words, and each maps onto these four. Sonarr's
 * `seasonType` is `official`, `dvd` or `alternate`, TheTVDB's season types add `absolute` and
 * three more alternates, a Plex show's own order names a provider and an order, TMDB offers its own
 * seasons and community episode groups, and an NFO file's groups are `AIRED`, `DVD`, `ABSOLUTE`, and
 * `ALTERNATE`. An alternate order is told apart from another by its name.
 */
enum EpisodeOrder: string
{
    case Aired = 'aired';
    case Dvd = 'dvd';
    case Absolute = 'absolute';
    case Alternate = 'alternate';

    public function label(): string
    {
        return match ($this) {
            self::Aired     => 'Aired',
            self::Dvd       => 'DVD',
            self::Absolute  => 'Absolute',
            self::Alternate => 'Alternate',
        };
    }

    /** Whether a library may choose this order, which an alternate may not, because it needs a name. */
    public function isLibraryChoice(): bool
    {
        return $this !== self::Alternate;
    }

    /** The order an NFO file's active group names, or null for one of no order's kind. */
    public static function fromNfoGroup(string $group): ?self
    {
        return self::tryFrom(strtolower(trim($group)));
    }

    /**
     * The order a media manager's stored `episode_order` names, which is Sonarr 5's `seasonType`,
     * or null for none.
     */
    public static function fromMediaManager(?string $seasonType): ?self
    {
        return match (strtolower(trim((string) $seasonType))) {
            'official'  => self::Aired,
            'dvd'       => self::Dvd,
            'absolute'  => self::Absolute,
            'alternate' => self::Alternate,
            default     => null,
        };
    }
}
