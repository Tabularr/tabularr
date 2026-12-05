<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Cast;
use App\Library\Merge\MetadataSourceCounts;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\Release\ReleaseFactsParser;
use App\MediaInfo\Display\ServiceKind;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\SeriesType;
use App\MetadataProvider\Models\TvdbSeasonType;
use App\MetadataProvider\NextEpisode\NextEpisodeFit;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Nfo\Source\NfoColumnGroups;

/**
 * The name a person reads for each code of a field whose column stores one of a fixed set.
 *
 * {@see MediaTableMetadata} puts the names on the field as `value_labels`, which the filter and
 * style builders list, {@see nameOf()} gives them to the cells, the detail panel, and the
 * exports, and {@see sortSql()} gives them to a sort, so a column sorts in the order of what it
 * shows. Rules, styles, and the API keep the code. A code with no name here is its own name.
 * Languages, countries, and MediaInfo's own words are not named here.
 */
final class FieldValueNames
{
    /** The kinds of `media_titles.kind`. */
    private const array KINDS = ['movie' => 'Movie', 'series' => 'Series', 'album' => 'Album'];

    /** The one vocabulary the media managers and the metadata providers report a status in. */
    private const array STATUSES = [
        'announced'  => 'Announced',
        'inCinemas'  => 'In Cinemas',
        'released'   => 'Released',
        'continuing' => 'Continuing',
        'ended'      => 'Ended',
        'upcoming'   => 'Upcoming',
        'deleted'    => 'Deleted',
        'tba'        => 'TBA',
    ];

    /** The quality sources Sonarr and Radarr answer, each in its own spelling. */
    private const array QUALITY_SOURCES = [
        'unknown'       => 'Unknown',
        'television'    => 'Television',
        'televisionRaw' => 'Raw-HD',
        'tv'            => 'TV',
        'web'           => 'Web',
        'webdl'         => 'WEBDL',
        'webRip'        => 'WEBRip',
        'webrip'        => 'WEBRip',
        'dvd'           => 'DVD',
        'bluray'        => 'Bluray',
        'blurayRaw'     => 'Bluray Remux',
        'cam'           => 'CAM',
        'telesync'      => 'Telesync',
        'telecine'      => 'Telecine',
        'workprint'     => 'Workprint',
    ];

    /** Where a media server found an episode's chapters. */
    private const array CHAPTER_SOURCES = ['media' => 'Media', 'agent' => 'Agent', 'mixed' => 'Mixed'];

    /** MusicBrainz's release statuses, which Picard writes in lower case. */
    private const array RELEASE_STATUSES = [
        'official'       => 'Official',
        'promotion'      => 'Promotion',
        'bootleg'        => 'Bootleg',
        'pseudo-release' => 'Pseudo-Release',
        'withdrawn'      => 'Withdrawn',
        'expunged'       => 'Expunged',
    ];

    private function __construct() {}

    /**
     * The names of `$source.$field`'s codes, keyed by code, or empty for a field that stores none.
     * A code that is a number is keyed by that number.
     *
     * @return array<array-key, string>
     */
    public static function of(string $source, string $field): array
    {
        if (MediaServerColumnGroups::parse($source) !== null) {
            // Plex's show ordering is stored as Tabularr's own episode order, as a provider's is.
            return match ($field) {
                'chapter_source' => self::CHAPTER_SOURCES,
                'episode_order' => self::episodeOrders(),
                default => [],
            };
        }
        $provider = MetadataProviderColumnGroups::parse($source);
        if ($provider !== null) {
            return match ($provider['grain'] . '.' . $field) {
                'title.match_method'  => MetadataProviderColumnGroups::matchMethodLabels(),
                'title.match_state'   => MetadataProviderColumnGroups::matchStateLabels(),
                'title.match_source'  => self::matchSources(),
                'title.status'        => self::STATUSES,
                'title.episode_order' => self::episodeOrders(),
                'title.series_kind'   => SeriesType::labels(),
                'title.default_order_kind' => TvdbSeasonType::labels(),
                'entry.finale_kind'   => FinaleType::labels(),
                'match.state'         => MetadataProviderColumnGroups::episodeMatchStateLabels(),
                default               => [],
            };
        }

        return match ($source . '.' . $field) {
            'title.kind'                       => self::KINDS,
            'title.first_source'               => self::metadataSources(),
            'title.metadata_choices'           => MetadataChoicePart::labels(),
            'title.metadata_sources'           => MetadataSourceCounts::names(),
            'nfo_file.state'                   => NfoColumnGroups::stateLabels(),
            'title.next_episode_fit'           => NextEpisodeFit::labels(),
            'title.status',
            'mediamanager_title.status'        => self::STATUSES,
            'mediamanager_title.episode_order' => ['official' => EpisodeOrder::Aired->label()] + self::episodeOrders(),
            'mediamanager_file.quality_source' => self::QUALITY_SOURCES,
            'release.source'                   => ReleaseFactsParser::SOURCE_NAMES,
            'release.streaming_service'        => SettingsRegistry::RELEASE_STREAMING_SERVICE_NAMES,
            'music.release_status'             => self::RELEASE_STATUSES,
            'audio.service_kind',
            'text.service_kind'                => ServiceKind::MAP,
            default                            => [],
        };
    }

    /** @return array<string, string> */
    private static function metadataSources(): array
    {
        $names = [];
        foreach (MetadataSource::cases() as $source) {
            $names[$source->value] = $source->label();
        }

        return $names;
    }

    /**
     * The name of a stored value of the catalog field `$key`, such as `title.status`, or the
     * value itself when the field or the code has none.
     */
    public static function nameOf(string $key, string $value): string
    {
        $names = MediaTableMetadata::filterFields()[$key]['value_labels'] ?? null;

        return is_array($names) && $value !== '' ? self::name($names, $value) : $value;
    }

    /**
     * The SQL that turns the stored code `$text`, a text expression, into the name a person reads
     * for the catalog field `$key`, so a sort orders the names a column shows rather than its
     * codes, or null for a field whose codes have no names. A code with no name, and a value that
     * holds several codes, sort as their own text. The codes and names are the catalog's own
     * words, so they go into the SQL as literals, and a pair holding a quote mark, which no
     * catalog name holds, is left out and sorts as its code.
     */
    public static function sortSql(string $key, string $text): ?string
    {
        $names = MediaTableMetadata::filterFields()[$key]['value_labels'] ?? null;
        if (!is_array($names) || $names === []) {
            return null;
        }
        $sql = 'CASE ' . $text;
        foreach ($names as $code => $name) {
            $code = (string) $code;
            $name = Cast::toString($name);
            if (str_contains($code . $name, "'")) {
                continue;
            }
            $sql .= " WHEN '" . $code . "' THEN '" . $name . "'";
        }

        return $sql . ' ELSE ' . $text . ' END';
    }

    /**
     * The name of a value among a field's `value_labels`. MediaInfo writes several service kinds
     * as one value, such as `CM HI`, which is named code by code.
     *
     * @param array<array-key, mixed> $names
     */
    public static function name(array $names, string $value): string
    {
        if (isset($names[$value])) {
            return Cast::toString($names[$value]);
        }
        if (!str_contains($value, ' ')) {
            return $value;
        }
        $named = [];
        foreach (explode(' ', $value) as $part) {
            if (!isset($names[$part])) {
                return $value;
            }
            $named[] = Cast::toString($names[$part]);
        }

        return implode(', ', $named);
    }

    /** @return array<string, string> */
    private static function episodeOrders(): array
    {
        $names = [];
        foreach (EpisodeOrder::cases() as $order) {
            $names[$order->value] = $order->label();
        }

        return $names;
    }

    /**
     * What held the id a provider match came from: the media manager, a media server, another
     * provider, the title's NFO file, or its folder name.
     *
     * @return array<string, string>
     */
    private static function matchSources(): array
    {
        $names = [MetadataSource::SERVARR => 'Media Manager', MetadataSource::NFO => MetadataSource::from(MetadataSource::NFO)->label()];
        foreach (MetadataSource::cases() as $source) {
            $type = ConnectionTypes::find($source->value);
            if ($type !== null) {
                $names[$source->value] = $type->label;
            }
        }

        return $names + [MetadataProviderAnchor::FOLDER_SOURCE => 'Folder Name'];
    }
}
