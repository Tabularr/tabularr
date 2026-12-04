<?php

declare(strict_types=1);

namespace App\Config\Model;

use App\Config\ServiceIconCatalog;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\CountFormatter;

/**
 * The rankable metadata sources, and the vocabulary of `metadata.source_precedence`.
 *
 * The sources are `servarr`, the media manager family as one source, then `nfo`, then one per media
 * server type and one per metadata provider type in {@see ConnectionTypes} order with the type as
 * its value, then `mediainfo`. There is one interned instance per value, so `===` and `in_array()`
 * compare two sources. The instances hold only their value and read the catalog when asked, so they
 * carry no state between worker requests.
 *
 * The settings page renders its list from here server-side, and the JavaScript reorders opaque
 * DOM rows, so a source cannot reach the merge while being invisible to the control.
 * {@see \App\Library\Merge\MetadataSourcePrecedence} reconciles a stored list with
 * {@see cases()}.
 */
final class MetadataSource
{
    /** The media manager family, Sonarr, Radarr and Lidarr, which never hold the same title. */
    public const string SERVARR = 'servarr';

    /** The NFO files under the library paths that read them, which need no connection. */
    public const string NFO = 'nfo';

    /** The tags of the files themselves, which need no connection. */
    public const string MEDIAINFO = 'mediainfo';

    /** @var array<string, self> */
    private static array $instances = [];

    private function __construct(public readonly string $value) {}

    /**
     * The source of a stored value. Any other string throws, as an enum's `from()` does, and a
     * value read from storage goes through {@see tryFrom()}.
     */
    public static function from(string $value): self
    {
        return self::tryFrom($value) ?? throw new \ValueError('"' . $value . '" is not a metadata source.');
    }

    /** The source of a stored value, or null for a string that names none. */
    public static function tryFrom(string $value): ?self
    {
        $role = ConnectionTypes::find($value)?->role;
        $known = $value === self::SERVARR
            || $value === self::NFO
            || $value === self::MEDIAINFO
            || $role === ConnectionRole::MediaServer
            || $role === ConnectionRole::MetadataProvider;

        if (!$known) {
            return null;
        }

        return self::$instances[$value] ??= new self($value);
    }

    /**
     * Every source in shipped order: `servarr`, `nfo`, the media servers in catalog order, the
     * metadata providers in catalog order, then `mediainfo`.
     *
     * @return list<self>
     */
    public static function cases(): array
    {
        return array_map(self::from(...), [
            self::SERVARR,
            self::NFO,
            ...ConnectionRole::MediaServer->types(),
            ...ConnectionRole::MetadataProvider->types(),
            self::MEDIAINFO,
        ]);
    }

    /** Whether the source may give a canonical title field. One that never does is in no order of it. */
    public function mayGive(string $field): bool
    {
        return !in_array($field, ConnectionTypes::find($this->value)->fieldsNotGiven ?? [], true);
    }

    /** Whether a collection of the source is often a list a person or a tool made. */
    public function collectionsAreLists(): bool
    {
        return ConnectionTypes::find($this->value)->collectionsAreLists ?? false;
    }

    /** Whether the source is a metadata provider, such as TMDB. */
    public function isMetadataProvider(): bool
    {
        return ConnectionTypes::find($this->value)?->role === ConnectionRole::MetadataProvider;
    }

    /** Display name, as it appears in the priority list and on a connection card. */
    public function label(): string
    {
        return match ($this->value) {
            self::SERVARR   => 'Sonarr, Radarr, Lidarr',
            self::NFO       => 'NFO Files',
            self::MEDIAINFO => 'MediaInfo',
            default         => ConnectionTypes::find($this->value)->label ?? $this->value,
        };
    }

    /**
     * One line describing what the source contributes, shown under its row in the priority
     * list. It names fields, because the rule that the first source with a value wins is only
     * actionable when the user knows which fields each source has. A media server's or metadata
     * provider's line is its descriptor's `metadataDescription`, or the fields every media
     * server fills.
     */
    public function description(): string
    {
        return match ($this->value) {
            self::SERVARR   => 'Release dates, status, certification, genres, studio, ratings, original titles, summaries, and external IDs come from Sonarr, Radarr, and Lidarr.',
            self::NFO       => 'Titles, summaries, dates, genres, ratings, people, and external IDs come from the NFO files beside the videos and in title folders. A file Tabularr wrote gives none.',
            self::MEDIAINFO => 'Tags come from the files themselves. MediaInfo gives MusicBrainz release IDs and provides the most accurate track durations.',
            default         => ConnectionTypes::find($this->value)->metadataDescription
                ?? 'Titles, release dates, content ratings, genres, studio, original titles, taglines, and summaries come from ' . $this->label() . '.',
        };
    }

    /** {@see description()} with how many library paths read their NFO files, for that source. */
    public function descriptionFor(int $nfoPaths, int $paths): string
    {
        return $this->value === self::NFO
            ? 'Titles, summaries, dates, genres, ratings, people, and external IDs come from the NFO files beside the videos and in title folders, under '
                . CountFormatter::format($nfoPaths) . ' of ' . CountFormatter::withNoun($paths, 'library path', 'library paths') . '. A file Tabularr wrote gives none.'
            : $this->description();
    }

    /** Font Awesome classes for the source's row icon. */
    public function iconClasses(): string
    {
        return match (true) {
            $this->value === self::SERVARR   => 'fa-solid fa-tv',
            $this->value === self::NFO       => 'fa-solid fa-file-code',
            $this->value === self::MEDIAINFO => 'fa-solid fa-file-lines',
            $this->isMetadataProvider()      => 'fa-solid fa-database',
            default                          => 'fa-solid fa-server',
        };
    }

    /**
     * The source's logo key, the same logo the combobox menus use, so the priority list and the
     * Force library actions show one logo per source.
     *
     * The JavaScript side reads the generated service icon catalog, and
     * {@see \Tests\Unit\Config\Model\MetadataSourceIconTest} gates the two against each
     * other, because a copied vocabulary drifts.
     */
    public function logo(): string
    {
        return ServiceIconCatalog::logo($this->value);
    }

    /**
     * The `connections.type` values that feed this source, so a connection card can show its
     * own rank and the priority list can say that no connection is configured.
     *
     * Servarr is one family, because Sonarr, Radarr and Lidarr never hold the same title. Each
     * media server and each metadata provider is its own source, because Plex and Jellyfin
     * routinely hold the same title. NFO files and MediaInfo have no connection, because the app
     * reads them from the files.
     *
     * @return list<string>
     */
    public function connectionTypes(): array
    {
        return match ($this->value) {
            self::SERVARR              => ConnectionRole::MediaManager->types(),
            self::NFO, self::MEDIAINFO => [],
            default                    => [$this->value],
        };
    }

    /** Whether the source draws on a configured connection, which NFO files and mediainfo do not. */
    public function needsConnection(): bool
    {
        return $this->connectionTypes() !== [];
    }

    /**
     * The sources of an order that Metadata Priority lists, which a connection's rank counts in:
     * each one with a usable connection, NFO files once a library path reads them, and MediaInfo.
     *
     * @param list<self> $order
     * @param array<string, int> $counts usable connections per source value, and library paths for `nfo`
     * @return list<self>
     */
    public static function listed(array $order, array $counts): array
    {
        return array_values(array_filter(
            $order,
            static fn(self $source): bool => $source->value === self::MEDIAINFO || ($counts[$source->value] ?? 0) > 0,
        ));
    }

    /**
     * The source a connection of the given type contributes to, or null when the type feeds
     * no metadata. Tdarr is a transcoder rather than a metadata provider.
     */
    public static function forConnectionType(string $type): ?self
    {
        foreach (self::cases() as $source) {
            if (in_array($type, $source->connectionTypes(), true)) {
                return $source;
            }
        }

        return null;
    }

    /**
     * Filters a raw stored list to known sources, dropping unknown values and duplicates.
     *
     * @param array<mixed> $raw
     * @return list<self>
     */
    public static function fromValues(array $raw): array
    {
        $sources = [];
        foreach ($raw as $value) {
            $source = is_string($value) ? self::tryFrom($value) : null;
            if ($source !== null && !in_array($source, $sources, true)) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /**
     * @param list<self> $sources
     * @return list<string>
     */
    public static function toValues(array $sources): array
    {
        return array_map(static fn(self $source): string => $source->value, $sources);
    }
}
