<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\VideoBitrate;
use RuntimeException;

/**
 * Writes the invented library of `presets/library.php` into a database of the app's schema.
 *
 * It fills what a scan or a service would: the identity rows, the track counts, and the rows each
 * service keeps of a title, an episode, and a file. Any key of the data that has no meaning of its
 * own is a column of its row's table.
 */
final class LibrarySeeder
{
    private const string ROOT = '/media';

    /** @var array<string, int> Each service's connection id. */
    private const array CONNECTIONS = ['radarr' => 1, 'sonarr' => 2, 'lidarr' => 3, 'plex' => 4, 'jellyfin' => 5, 'emby' => 6, 'themoviedb' => 7, 'thetvdb' => 8];

    private const array MANAGERS = ['radarr', 'sonarr', 'lidarr'];

    private const array SERVERS = ['plex', 'jellyfin', 'emby'];

    private const array PROVIDERS = ['themoviedb', 'thetvdb'];

    /** @var array<string, array{0: int, 1: string}> Each kind's library id and folder. */
    private const array LIBRARIES = ['movie' => [1, 'Movies'], 'series' => [2, 'TV'], 'album' => [3, 'Music']];

    private const array CONTAINERS = ['mkv' => 'Matroska', 'mp4' => 'MPEG-4', 'mov' => 'MPEG-4', 'avi' => 'AVI', 'webm' => 'WebM', 'ts' => 'MPEG-TS', 'VOB' => 'MPEG-PS'];

    private readonly string $now;

    private readonly LanguageUtils $languages;

    /** @var array<string, int> Each title's id by its key. */
    private array $titles = [];

    /** @var array<string, array{folder: string, data: array<string, mixed>}> */
    private array $places = [];

    /** @var array<string, int> Each title's main item, by title key. */
    private array $items = [];

    /** @var array<string, array{item: int, entry: int}> Each episode's or song's item and entry, by title, volume, and number. */
    private array $entries = [];

    /** @var array<string, int> Each custom format's id, by service and name. */
    private array $customFormats = [];

    /** @var array<string, int> Each title tag's id, by label. */
    private array $titleTags = [];

    /** @var array<string, int> Each tag's remote id, by service and name. */
    private array $tags = [];

    /** @var list<array<string, mixed>> */
    private array $files = [];

    /** @var array<string, list<string>> Each table's columns. */
    private array $columns = [];

    /**
     * @param int $builtAt The time the ages of the data count back from.
     */
    public function __construct(
        private readonly SqliteConnection $db,
        private readonly int $builtAt,
    ) {
        $this->now       = gmdate('Y-m-d H:i:s', $builtAt);
        $this->languages = new LanguageUtils();
    }

    /**
     * @param array{titles: array<string, array<string, mixed>>, files: list<array<string, mixed>>} $library
     */
    public function seed(array $library): void
    {
        $this->files = $library['files'];
        $this->dateTheSchemasSettings();
        foreach (self::CONNECTIONS as $service => $id) {
            $this->insert('connections', ['id' => $id, 'config_key' => $service, 'name' => ucfirst($service), 'type' => $service]);
        }
        foreach (self::LIBRARIES as [$id, $name]) {
            $this->insert('libraries', ['id' => $id, 'config_key' => strtolower($name), 'name' => $name, 'description' => '', 'kind' => 'library']);
            $this->insert('library_paths', ['library_id' => $id, 'path' => self::ROOT . '/' . $name, 'media_type' => 'unknown']);
        }
        foreach ($library['titles'] as $key => $title) {
            $this->title($key, $title);
        }
        foreach ($library['files'] as $file) {
            $this->file($file);
        }
    }

    /**
     * The app's schema writes its default settings with the database's own clock, so they take the time the
     * library counts back from, as every other row does, and two builds of one commit write the same bytes.
     */
    private function dateTheSchemasSettings(): void
    {
        $update = $this->db->prepare('UPDATE app_settings SET created_at = :now, updated_at = :now');
        if ($update === false) {
            throw new RuntimeException('app_settings: ' . $this->db->lastErrorMsg());
        }
        $update->bindValue(':now', $this->now, SQLITE3_TEXT);
        if ($update->execute() === false) {
            throw new RuntimeException('app_settings: ' . $this->db->lastErrorMsg());
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function title(string $key, array $data): void
    {
        $kind   = $this->text($data, 'kind');
        $name   = $this->text($data, 'title');
        $artist = $data['artist'] ?? null;
        $folder = self::ROOT . '/' . self::LIBRARIES[$kind][1] . '/' . match (true) {
            is_string($artist) => $artist . '/' . $name . ' (' . $this->text($data, 'release_year') . ')',
            default            => $name . (isset($data['release_year']) ? ' (' . $this->text($data, 'release_year') . ')' : ''),
        };
        if (isset($data['loose'])) {
            $folder = self::ROOT . '/' . $this->text($data, 'loose');
        }
        // A title can live in a folder of its own under the root, as an anime series often does.
        if (isset($data['folder'])) {
            $folder = self::ROOT . '/' . $this->text($data, 'folder');
        }
        $added = $this->int($data, 'added');
        // A title the scan could not tell the kind of, as a file under an Other path, has none.
        $other = isset($data['other']) ? ['kind' => null] : [];
        $id    = $this->insert('media_titles', $other + [
            'title' => $name, 'title_normalized' => strtolower($name), 'title_path' => $folder, 'added_at' => $this->builtAt - $added * 86_400, 'created_at' => $this->ago($added), 'updated_at' => $this->now,
        ] + $this->except($data, ['details', 'people', 'volumes', 'title_tags', 'loose', 'folder', 'added', 'other', ...array_keys(self::CONNECTIONS)]));
        $this->titles[$key] = $id;
        $this->places[$key] = ['folder' => $folder, 'data' => $data];
        $details            = $this->map($data, 'details');
        if ($details !== []) {
            $summary = isset($details['summary']) ? ['summary_id' => $this->overview(Cast::toString($details['summary']))] : [];
            $this->insert('media_title_details', ['media_title_id' => $id, 'genres_json' => $this->list($details, 'genres')] + $summary + $this->except($details, ['genres', 'summary']));
        }
        foreach ($this->map($data, 'people') as $role => $person) {
            $this->insert('media_title_people', ['media_title_id' => $id, 'person_id' => $this->person(Cast::toString($person)), 'role_kind' => $role]);
        }
        foreach (Cast::toStringList($data['title_tags'] ?? []) as $label) {
            $this->insert('media_title_tags', ['media_title_id' => $id, 'tag_id' => $this->titleTag($label), 'source_kind' => 'person', 'source_key' => '', 'changed_at' => $this->now]);
        }
        $this->items[$key] = $this->insert('media_items', ['media_title_id' => $id, 'kind' => 'media']);

        foreach (self::MANAGERS as $service) {
            $row = $this->map($data, $service);
            if ($row === []) {
                continue;
            }
            $tags = array_map(fn(mixed $tag): string => (string) $this->tag($service, Cast::toString($tag)), is_array($row['tags'] ?? null) ? $row['tags'] : []);
            $this->insert('mediamanager_titles', [
                'media_title_id'  => $id, 'connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'remote_id' => (string) $id,
                'title'           => $name, 'tags_json' => json_encode(array_map(intval(...), $tags)), 'remote_added_at' => $this->ago($this->int($row, 'added')),
                'genres_json'     => $this->list($this->map($data, 'details'), 'genres'),
            ] + $this->except($row, ['tags', 'added']) + ['tmdb_id' => $data['tmdb_id'] ?? null, 'tvdb_id' => $data['tvdb_id'] ?? null, 'imdb_id' => $data['imdb_id'] ?? null]);
        }
        foreach (self::SERVERS as $service) {
            $row = $this->map($data, $service);
            if ($row === []) {
                continue;
            }
            $library = $this->text($row, 'library');
            $this->serverLibrary($service, $library);
            $this->insert('mediaserver_titles', [
                'media_title_id' => $id, 'connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'remote_library_id' => $library, 'library_type' => $kind === 'album' ? 'artist' : ($kind === 'series' ? 'show' : 'movie'),
                'remote_id'      => 'r' . $id, 'genres_json' => $this->list($row, 'genres'), 'labels_json' => $this->list($row, 'labels'), 'collections_json' => $this->list($row, 'collections'),
                'remote_added_at' => $this->ago($this->int($row, 'added')),
            ] + $this->except($row, ['library', 'genres', 'labels', 'collections', 'added']) + ['title' => $name, 'year' => $data['release_year'] ?? null]);
        }
        foreach (self::PROVIDERS as $service) {
            $row = $this->map($data, $service);
            if ($row === []) {
                continue;
            }
            $this->insert('metadataprovider_titles', [
                'media_title_id'        => $id, 'connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'provider_id' => Cast::toString($data['tmdb_id'] ?? $id), 'fetched_at' => $this->now, 'episodes_fetched_at' => $kind === 'series' ? $this->now : null,
                'origin_countries_json' => $this->list($row, 'origin_countries'), 'spoken_languages_json' => $this->list($row, 'spoken_languages'), 'genres_json' => $this->list($row, 'genres'),
            ] + $this->except($row, ['origin_countries', 'spoken_languages', 'genres', 'id_conflict']) + ['match_kind' => 'source_id', 'match_source' => 'radarr', 'title' => $name, 'year' => $data['release_year'] ?? null]);
            // A provider whose IDs conflict with the title's other sources has a row of its own there.
            if ($this->int($row, 'id_conflict') === 1) {
                $this->insert('media_title_id_conflicts', ['media_title_id' => $id, 'connection_id' => self::CONNECTIONS[$service]]);
            }
        }
        $this->volumes($key, $id, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function volumes(string $key, int $titleId, array $data): void
    {
        $manager = $this->text($data, 'kind') === 'series' ? 'sonarr' : 'lidarr';
        $released = $this->text($this->map($data, 'details'), 'release_date');
        $absolute = 0;
        foreach (is_array($data['volumes'] ?? null) ? $data['volumes'] : [] as $number => $volume) {
            $volume   = is_array($volume) ? $volume : [];
            $volumeId = $this->insert('media_volumes', ['media_title_id' => $titleId, 'number' => (int) $number]);
            if (isset($data[$manager])) {
                $this->insert('mediamanager_volumes', ['media_volume_id' => $volumeId, 'connection_id' => self::CONNECTIONS[$manager], 'service' => $manager, 'monitored' => $volume['monitored'] ?? 1]);
            }
            foreach (is_array($volume['entries'] ?? null) ? $volume['entries'] : [] as $entryNumber => $entryName) {
                $absolute++;
                $date    = $released === '' ? null : gmdate('Y-m-d', (int) strtotime($released . ' UTC') + ($this->text($data, 'kind') === 'series' ? ($absolute - 1) * 604_800 : 0));
                $entryId = $this->insert('media_entries', ['media_volume_id' => $volumeId, 'media_title_id' => $titleId, 'number' => $entryNumber, 'absolute_number' => $manager === 'sonarr' ? $absolute : null, 'name' => $entryName, 'release_date' => $date, 'musicbrainz_recording_id' => $this->entryFact($key, (int) $number, (int) $entryNumber, 'recording')]);
                $itemId  = $this->insert('media_items', ['media_title_id' => $titleId, 'kind' => 'media']);
                $this->insert('media_entry_items', ['media_entry_id' => $entryId, 'media_item_id' => $itemId, 'media_title_id' => $titleId, 'position' => 1]);
                $this->entries[$key . '.' . $number . '.' . $entryNumber] = ['item' => $itemId, 'entry' => $entryId];
                if (isset($data[$manager])) {
                    $this->insert('mediamanager_entries', ['media_entry_id' => $entryId, 'connection_id' => self::CONNECTIONS[$manager], 'service' => $manager, 'remote_id' => (string) $entryId, 'title' => $entryName, 'release_date' => $date, 'monitored' => $this->entryFact($key, (int) $number, (int) $entryNumber, 'entry_monitored') ?? 1, 'explicit' => $manager === 'lidarr' ? $this->entryFact($key, (int) $number, (int) $entryNumber, 'explicit') ?? 0 : null]);
                }
                foreach (self::PROVIDERS as $service) {
                    if (isset($data[$service])) {
                        $this->insert('metadataprovider_entries', ['media_title_id' => $titleId, 'connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'season_number' => (int) $number, 'episode_number' => $entryNumber, 'name' => $entryName, 'air_date' => $date, 'provider_id' => 'e' . $entryId, 'fetched_at' => $this->now]);
                        $this->insert('metadataprovider_entry_matches', ['media_entry_id' => $entryId, 'service' => $service, 'state' => 'sure', 'provider_id' => 'e' . $entryId, 'joined' => 1]);
                    }
                }
            }
        }
    }

    /**
     * What a file's row says of its episode or song, which the manager keeps on the entry.
     */
    private function entryFact(string $title, int $volume, int $number, string $fact): mixed
    {
        foreach ($this->files as $file) {
            if (($file['title'] ?? null) === $title && ($file['entry'] ?? null) === [$volume, $number] && array_key_exists($fact, $file)) {
                return $file[$fact];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function file(array $data): void
    {
        $key     = $this->text($data, 'title');
        $titleId = $this->titles[$key];
        $place   = $this->places[$key];
        $kind    = $this->text($place['data'], 'kind');
        $name    = $this->text($data, 'name');
        $entry   = is_array($data['entry'] ?? null) ? $this->entries[$key . '.' . implode('.', Cast::toStringList($data['entry']))] : null;
        $item    = match (true) {
            $entry !== null          => $entry['item'],
            isset($data['extra'])    => $this->insert('media_items', ['media_title_id' => $titleId, 'kind' => 'extra', 'extra_key' => $data['extra'],
                'media_title_extra_id' => $this->insert('media_title_extras', ['media_title_id' => $titleId, 'extra_key' => $data['extra']])]),
            isset($data['unparsed']) => $this->insert('media_items', ['media_title_id' => $titleId, 'kind' => 'media']),
            // A side file has a line of its own that names its video's.
            isset($data['companion']) => $this->insert('media_items', ['media_title_id' => $titleId, 'kind' => 'companion', 'video_item_id' => $this->items[$key]]),
            default                  => $this->items[$key],
        };
        $loose  = isset($place['data']['loose']);
        $folder = $loose ? dirname($place['folder']) : $place['folder'] . (is_array($data['entry'] ?? null) && $kind === 'series' ? sprintf('/Season %02d', Cast::toInt($data['entry'][0] ?? 0)) : '');
        $path   = $folder . '/' . $name;
        $days   = $this->int($data, 'days');
        $mtime  = $this->builtAt - $days * 86_400 - 3_600;
        $size   = (int) round((float) Cast::toString($data['gb'] ?? '0') * 1024 ** 3);
        $ext    = pathinfo($name, PATHINFO_EXTENSION);
        $id     = $this->insert('media_files', [
            'media_item_id'  => $item, 'library_id' => self::LIBRARIES[$kind][0], 'file_path' => $path, 'filename' => basename($name), 'file_extension' => strtolower($ext),
            'file_size'      => $size, 'edge_hash' => substr(hash('sha256', $this->text($data, 'hash') . (isset($data['hash']) ? '' : $path), true), 0, 16), 'file_mtime' => $mtime, 'created_at' => $this->ago($days),
        ]);

        $release = $this->map($data, 'release');
        if ($release !== []) {
            $this->insert('media_file_releases', ['media_file_id' => $id, 'parsed_from' => 'filename', 'parser_version' => 1] + $release);
        }
        if (!isset($data['unread'])) {
            $this->tracks($id, $data, $mtime, $size, $ext);
        }
        $nfo = $this->map($data, 'nfo');
        if ($nfo !== []) {
            $this->insert('nfo_files', $nfo + [
                'file_path' => substr($path, 0, -strlen($ext)) . 'nfo', 'role_kind' => $kind === 'series' ? 'episode' : 'movie', 'media_title_id' => $titleId,
                'file_size' => 2_048, 'file_mtime' => $mtime, 'read_owed' => 0, 'read_at' => $this->ago($days),
            ]);
        }
        $this->services($id, $key, $entry, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function tracks(int $id, array $data, int $mtime, int $size, string $ext): void
    {
        $seconds = $this->int($data, 'min') * 60;
        $general = $this->map($data, 'general');
        $streams = [];
        foreach (['video', 'audio', 'text'] as $grain) {
            $streams[$grain] = array_values(array_filter(is_array($data[$grain] ?? null) ? $data[$grain] : [], is_array(...)));
        }
        $this->insert('mediainfo_general_tracks', $this->except($general, ['extra', 'misc', 'file_size_wrong']) + [
            'media_file_id' => $id, 'source_mtime' => $mtime, 'source_size' => $size, 'file_size' => isset($general['file_size_wrong']) ? intdiv($size, 2) : $size,
            'video_count'   => count($streams['video']), 'audio_count' => count($streams['audio']), 'text_count' => count($streams['text']),
            'image_count'   => 0, 'menu_count' => 0, 'other_count' => 0,
            'format'        => self::CONTAINERS[$ext] ?? strtoupper($ext), 'file_extension' => $ext, 'duration' => $seconds === 0 ? null : (float) $seconds, 'overall_bit_rate' => $seconds === 0 ? null : intdiv($size * 8, $seconds),
            'stream_size'   => intdiv($size, 100), 'extra_json' => isset($general['extra']) ? json_encode($general['extra']) : null, 'misc_json' => isset($general['misc']) ? json_encode($general['misc']) : null,
            // The seeder writes the values the present rules work out, the language codes and the
            // bitrate figures below, so no value waits for the background runner.
            'derivation_version' => MediaInfoDerivation::VERSION, 'given_json' => '{}',
        ]);
        $order = 0;
        foreach ($streams as $grain => $tracks) {
            foreach ($tracks as $position => $track) {
                /** @var array<string, mixed> $track */
                // MediaInfo numbers a Matroska track from 1 in the file's order, which is its ID.
                $row = ['media_file_id' => $id, 'stream_order' => $order, 'track_id' => $order + 1, 'stream_kind_order' => $position] + $this->except($track, ['settings']);
                $order++;
                if (is_string($row['language'] ?? null)) {
                    $row['language_normalized'] = strtoupper((string) $this->languages->normalizeToIso2($row["language"]));
                }
                if ($grain === 'video') {
                    $row += ['frame_rate_mode' => 'CFR', 'scan_type' => 'Progressive', 'chroma_subsampling' => '4:2:0', 'color_space' => 'YUV', 'display_aspect_ratio' => 1.778];
                    if (isset($track['settings'])) {
                        $row['encoded_library_settings_id'] = $this->sharedString(Cast::toString($track['settings']));
                    }
                }
                $this->insert('mediainfo_' . $grain . '_tracks', $row);
            }
        }
        $this->storeVideoBitrates($id);
        /* sql-identifier: MediaInfoTrackFigures::writeSql() builds the statement from its own constants, and the ID is an integer */
        if ($this->db->exec(MediaInfoTrackFigures::writeSql('g.media_file_id = ' . $id)) === false) {
            throw new RuntimeException(MediaInfoTrackFigures::TABLE . ': ' . $this->db->lastErrorMsg());
        }
        $music = $this->map($data, 'music');
        if ($music !== []) {
            $place = $this->places[$this->text($data, 'title')]['data'];
            $entry = is_array($data['entry'] ?? null) ? $data['entry'] : [1, 1];
            $this->insert('mediainfo_music_tags', $music + [
                'media_file_id'          => $id, 'album' => $place['title'], 'album_performer' => $place['artist'] ?? null, 'performer' => $place['artist'] ?? null, 'part_position' => $entry[0],
                'track_title'            => substr(pathinfo($this->text($data, 'name'), PATHINFO_FILENAME), 5), 'genre' => implode(' / ', Cast::toStringList($this->map($place, 'details')['genres'] ?? [])), 'label' => 'Lowtide Records',
                'musicbrainz_release_id' => $place['musicbrainz_release_id'] ?? null, 'barcode' => isset($place['musicbrainz_release_id']) ? '0000000000017' : null, 'catalog_number' => isset($place['musicbrainz_release_id']) ? 'LTR-016' : null,
            ]);
        }
    }

    /**
     * Stores each video track's bitrate as a MediaInfo read stores it, from the file's rows read back
     * through the models, so the Bitrate column and its filters read what they read in the app.
     */
    private function storeVideoBitrates(int $id): void
    {
        $rows = [];
        foreach (['mediainfo_general_tracks', 'mediainfo_video_tracks', 'mediainfo_audio_tracks'] as $table) {
            $result = $this->db->query('SELECT * FROM ' . SqlIdentifier::quote($table) . ' WHERE media_file_id = ' . $id . ' ORDER BY id');
            while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $rows[$table][] = $row;
            }
        }
        $general = $rows['mediainfo_general_tracks'][0] ?? null;
        $videos = array_map(static fn(array $row): MediaInfoVideo => MediaInfoVideo::fromRow($row)->getValue(), $rows['mediainfo_video_tracks'] ?? []);
        $record = new MediaInfoRecord(
            general: $general === null ? null : MediaInfoGeneral::fromRow($general)->getValue(),
            videoTracks: $videos,
            audioTracks: array_map(static fn(array $row): MediaInfoAudio => MediaInfoAudio::fromRow($row)->getValue(), $rows['mediainfo_audio_tracks'] ?? []),
        );
        foreach ($videos as $video) {
            $figure = VideoBitrate::of($video, $record);
            $update = $this->db->prepare('UPDATE mediainfo_video_tracks SET bit_rate_figure = :figure, bit_rate_figure_source = :source WHERE id = :id');
            if ($update === false) {
                throw new RuntimeException('mediainfo_video_tracks: ' . $this->db->lastErrorMsg());
            }
            $update->bindValue(':figure', $figure->stored(), $figure->stored() === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $update->bindValue(':source', $figure->source?->value, $figure->source === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $update->bindValue(':id', $video->id, SQLITE3_INTEGER);
            if ($update->execute() === false) {
                throw new RuntimeException('mediainfo_video_tracks: ' . $this->db->lastErrorMsg());
            }
        }
    }

    /**
     * @param array{item: int, entry: int}|null $entry
     * @param array<string, mixed> $data
     */
    private function services(int $id, string $key, ?array $entry, array $data): void
    {
        $title = $this->places[$key]['data'];
        $row   = $this->map($data, 'manager');
        foreach (self::MANAGERS as $service) {
            if ($row === [] || !isset($title[$service])) {
                continue;
            }
            $fileId = $this->insert('mediamanager_files', [
                'media_file_id'  => $id, 'connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'remote_file_id' => (string) $id,
                'languages_json' => $this->list($row, 'languages'), 'remote_added_at' => $this->ago($this->int($row, 'added')),
            ] + $this->except($row, ['languages', 'added', 'formats']));
            foreach (is_array($row['formats'] ?? null) ? array_values($row['formats']) : [] as $position => $format) {
                $this->insert('mediamanager_file_custom_formats', ['mediamanager_file_id' => $fileId, 'mediamanager_custom_format_id' => $this->customFormat($service, Cast::toString($format)), 'position' => $position]);
            }
        }
        foreach (self::SERVERS as $service) {
            $server = $this->map($data, $service);
            if ($server === []) {
                continue;
            }
            $library = $this->text($this->map($title, $service), 'library');
            $this->insert('mediaserver_files', ['media_file_id' => $id, 'connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'remote_library_id' => $library, 'remote_id' => 'f' . $id, 'remote_media_id' => 'm' . $id, 'remote_file_id' => 'p' . $id, 'remote_added_at' => $this->ago($this->int($data, 'days'))] + $this->except($server, ['entry']));
            $marks = $this->map($server, 'entry');
            if ($entry !== null) {
                $this->insert('mediaserver_entries', ['media_entry_id' => $entry['entry'], 'connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'remote_library_id' => $library, 'remote_id' => 'e' . $id, 'title' => is_array($data['entry'] ?? null) ? $this->entryName($key, $data['entry']) : null] + $marks);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $place The volume and the number.
     */
    private function entryName(string $key, array $place): string
    {
        $volumes = $this->places[$key]['data']['volumes'] ?? [];
        $volume = is_array($volumes) ? $volumes[Cast::toInt($place[0] ?? 0)] ?? [] : [];
        $names  = is_array($volume) && is_array($volume['entries'] ?? null) ? $volume['entries'] : [];

        return Cast::toString($names[Cast::toInt($place[1] ?? 0)] ?? '');
    }

    private function person(string $name): int
    {
        $row = $this->db->querySingle("SELECT id FROM people WHERE name = '" . SqliteConnection::escapeString($name) . "'");

        return is_int($row) ? $row : $this->insert('people', ['name' => $name]);
    }

    private function tag(string $service, string $name): int
    {
        $known = $this->tags[$service . $name] ?? null;
        if ($known !== null) {
            return $known;
        }
        $remote = count($this->tags) + 1;
        $this->insert('mediamanager_tags', ['connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'remote_tag_id' => (string) $remote, 'name' => $name]);

        return $this->tags[$service . $name] = $remote;
    }

    private function titleTag(string $label): int
    {
        return $this->titleTags[$label] ??= $this->insert('tags', ['tag_key' => strtolower($label), 'label' => $label, 'label_normalized' => strtolower($label)]);
    }

    private function customFormat(string $service, string $name): int
    {
        return $this->customFormats[$service . $name] ??= $this->insert('mediamanager_custom_formats', ['connection_id' => self::CONNECTIONS[$service], 'remote_id' => count($this->customFormats) + 1, 'name' => $name]);
    }

    private function serverLibrary(string $service, string $name): void
    {
        $this->insert('mediaserver_libraries', ['connection_id' => self::CONNECTIONS[$service], 'service' => $service, 'remote_library_id' => $name, 'title' => $name, 'last_walked_at' => $this->now], 'OR IGNORE ');
    }

    private function sharedString(string $value): int
    {
        return $this->insert(SharedStrings::TABLE, ['kind' => SharedStrings::KIND_ENCODER_SETTINGS, 'hash' => SharedStrings::hash($value), 'value' => $value]);
    }

    /** The id of a summary in the shared texts, which a `summary_id` column holds. */
    private function overview(string $value): int
    {
        return $this->insert(SharedStrings::TABLE, ['kind' => SharedStrings::KIND_OVERVIEW, 'hash' => SharedStrings::hash($value), 'value' => $value]);
    }

    private function ago(int $days): string
    {
        return gmdate('Y-m-d H:i:s', $this->builtAt - $days * 86_400 - 3_600);
    }

    /**
     * Inserts one row with the time columns its table has, and returns its id.
     *
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row, string $conflict = ''): int
    {
        $columns = $this->columns[$table] ??= $this->columnsOf($table);
        foreach (['created_at', 'updated_at'] as $stamp) {
            if (in_array($stamp, $columns, true)) {
                $row += [$stamp => $this->now];
            }
        }
        $unknown = array_diff(array_keys($row), $columns);
        if ($unknown !== []) {
            throw new RuntimeException(sprintf('%s has no column %s.', $table, implode(', ', $unknown)));
        }
        $names = implode(', ', array_map(static fn(string $name): string => (string) SqlIdentifier::quote($name), array_keys($row)));
        $marks = implode(', ', array_map(static fn(string $name): string => ':' . $name, array_keys($row)));
        $insert = $this->db->prepare('INSERT ' . $conflict . 'INTO ' . SqlIdentifier::quote($table) . " ({$names}) VALUES ({$marks})");
        if ($insert === false) {
            throw new RuntimeException($table . ': ' . $this->db->lastErrorMsg());
        }
        foreach ($row as $name => $value) {
            $insert->bindValue(':' . $name, $value, match (true) {
                $value === null       => SQLITE3_NULL,
                is_int($value)        => SQLITE3_INTEGER,
                is_float($value)      => SQLITE3_FLOAT,
                $name === 'edge_hash' => SQLITE3_BLOB,
                default               => SQLITE3_TEXT,
            });
        }
        if ($insert->execute() === false) {
            throw new RuntimeException($table . ': ' . $this->db->lastErrorMsg());
        }

        return $this->db->lastInsertRowID();
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        $result = $this->db->query('SELECT name FROM pragma_table_info(' . "'" . SqliteConnection::escapeString($table) . "')");
        $names = [];
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $names[] = Cast::toString($row['name'] ?? '');
        }

        return $names;
    }

    /** @param array<string, mixed> $data */
    private function text(array $data, string $key): string
    {
        return Cast::toString($data[$key] ?? '');
    }

    /** @param array<string, mixed> $data */
    private function int(array $data, string $key): int
    {
        return Cast::toInt($data[$key] ?? 0);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function map(array $data, string $key): array
    {
        $map = $data[$key] ?? null;

        return is_array($map) ? Cast::toStringKeyedArray($map) : [];
    }

    /**
     * A list of names as the JSON the app stores, or null for none.
     *
     * @param array<string, mixed> $data
     */
    private function list(array $data, string $key): ?string
    {
        return is_array($data[$key] ?? null) ? json_encode($data[$key], JSON_THROW_ON_ERROR) : null;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private function except(array $data, array $keys): array
    {
        return array_diff_key($data, array_flip($keys));
    }
}
