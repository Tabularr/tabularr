<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\NameMark;
use App\MediaManager\Models\MediaManagerTitleFieldKind;

/**
 * One field of a Sonarr series or a Radarr movie that Edit Title shows, keyed by the record key
 * it reads and writes.
 *
 * {@see ServarrTypeMeta::$titleEditFields} lists the fields each type has, in display order,
 * so Sonarr and Radarr differ by that list. See docs/MEDIA_MANAGER_TITLE_EDIT.md "The rows".
 */
enum ServarrTitleEditField: string
{
    case Monitored = 'monitored';
    case NewSeasons = 'monitorNewItems';
    case SeasonFolder = 'seasonFolder';
    case QualityProfile = 'qualityProfileId';
    case SeriesType = 'seriesType';
    case MinimumAvailability = 'minimumAvailability';
    case MetadataLanguage = 'language';
    case EpisodeOrder = 'seasonType';
    case Path = 'path';
    case Tags = 'tags';

    /**
     * The `GET /language` entries Sonarr's own Edit dialog leaves out, which a series can still
     * store and has no metadata for. See MEDIA_MANAGER_TITLE_EDIT.md "Why it works this way".
     *
     * @var list<string>
     */
    public const array HIDDEN_LANGUAGE_NAMES = ['Original', 'Unknown'];

    public function label(): string
    {
        return match ($this) {
            self::Monitored => 'Monitored',
            self::NewSeasons => 'New Seasons',
            self::SeasonFolder => 'Use Season Folders',
            self::QualityProfile => 'Quality Profile',
            self::SeriesType => 'Series Type',
            self::MinimumAvailability => 'Minimum Availability',
            self::MetadataLanguage => 'Metadata Language',
            self::EpisodeOrder => 'Episode Order',
            self::Path => 'Path',
            self::Tags => 'Tags',
        };
    }

    /** The row's description, naming the product, such as Sonarr, and its entity, such as series. */
    public function description(string $product, string $entity): string
    {
        return match ($this) {
            self::Monitored => sprintf('%s searches for this %s while it is monitored.', $product, $entity),
            self::NewSeasons => 'Seasons added later are monitored when this is All seasons.',
            self::SeasonFolder => 'Episodes are sorted into a folder per season.',
            self::QualityProfile => sprintf('%s downloads and upgrades this %s to the qualities in this profile.', $product, $entity),
            self::SeriesType => 'Sonarr numbers episodes by this type when it renames, parses, and searches.',
            self::MinimumAvailability => 'Radarr searches for the movie once it reaches this availability.',
            self::MetadataLanguage => 'Titles and episode titles come from the metadata in this language.',
            self::EpisodeOrder => 'Sonarr numbers seasons and episodes by this order.',
            self::Path => sprintf(NameMark::fromStars('%s keeps this %s in this folder. *Move Title* moves it.'), $product, $entity),
            self::Tags => sprintf(NameMark::fromStars('*Edit Title Tags* changes the tags %s keeps on this %s.'), $product, $entity),
        };
    }

    public function kind(): MediaManagerTitleFieldKind
    {
        return match ($this) {
            self::Monitored, self::SeasonFolder => MediaManagerTitleFieldKind::Toggle,
            self::Path => MediaManagerTitleFieldKind::Path,
            self::Tags => MediaManagerTitleFieldKind::Tags,
            default => MediaManagerTitleFieldKind::Choice,
        };
    }

    /**
     * The record key whose presence shows the row, or null for a row every record of the type
     * shows. Sonarr 5 adds `language` and `seasonTypes`, and the record decides rather than the
     * version. See MEDIA_MANAGER_TITLE_EDIT.md "The rows".
     */
    public function presenceKey(): ?string
    {
        return match ($this) {
            self::NewSeasons, self::MetadataLanguage => $this->value,
            self::EpisodeOrder => 'seasonTypes',
            default => null,
        };
    }

    /**
     * The options a choice field always offers, value => label. A choice whose options come from
     * the app answers an empty list.
     *
     * @return array<string, string>
     */
    public function fixedOptions(): array
    {
        return match ($this) {
            self::NewSeasons => ['all' => 'All seasons', 'none' => 'None'],
            self::SeriesType => ['standard' => 'Standard', 'daily' => 'Daily', 'anime' => 'Anime'],
            self::MinimumAvailability => ['announced' => 'Announced', 'inCinemas' => 'In cinemas', 'released' => 'Released'],
            default => [],
        };
    }

    /**
     * Whether a change makes Sonarr queue its own refresh of the series. Measured on Sonarr 4
     * and 5, see MEDIA_MANAGER_TITLE_EDIT.md "Save".
     */
    public function queuesRefresh(): bool
    {
        return $this === self::SeriesType || $this === self::MetadataLanguage || $this === self::EpisodeOrder;
    }
}
