<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\Config\Config;
use App\MediaServer\Support\MediaServerColumnGroups;

/** How a media server shows a file wrong, as `mediaserver_entries.shown_episode` stores it. */
enum ShownEpisodeKind: string
{
    /** It shows another episode than the file holds. */
    case Another = 'another';

    /** It matched the file to no episode. */
    case Unmatched = 'unmatched';

    public function label(): string
    {
        return MediaServerColumnGroups::shownEpisodeLabels()[$this->value] ?? $this->value;
    }

    /** The setting that shows this kind on Metadata Matches, the Order tab, and in notifications. */
    public function setting(): string
    {
        return match ($this) {
            self::Another   => 'episode_guard.another_episode',
            self::Unmatched => 'episode_guard.not_matched',
        };
    }

    /**
     * The kinds a person has turned on.
     *
     * @return list<self>
     */
    public static function enabled(Config $config): array
    {
        return array_values(array_filter(self::cases(), static fn(self $kind): bool => $config->settingBool($kind->setting())));
    }
}
