<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Library\Files\DeleteReason;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\MockObject\Stub;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A library whose titles are made up from a seed, so a test compares a statement with a slow count
 * over shapes nobody thought of. Each title is a library of its own to every count that asks about
 * identities, because no identity spans two titles, so one database of a thousand titles is a
 * thousand made-up libraries. The same seed always gives the same library.
 *
 * A title is a series, an album, or a film. Its files hold no episode, one, two, or many, in any
 * order and with gaps between their positions. They stand in copies, in parts, and as extras whose
 * keys hold colons, commas, and equals signs. Side files name a video, one whose own episodes change
 * afterwards, or none. A line has no file, one, or several versions, some of them gone, and a few
 * files belong to no title. Titles and episodes have credits of every source a credit can have.
 */
final class MadeUpLibrary
{
    private const string NOW = '2026-01-01 00:00:00';

    /** Keys that would read as another identity where a key only joined its parts. */
    private const array EXTRA_KEYS = ['trailer', 'a:b', 'a,b', 'a=b', '1=2,3=4', ':', '=', '1:1=2:', 'item:1', 'Trailer', "it's"];

    private const array ROLES = ['actor', 'director', 'writer'];

    /** Every connection by its id: its type, whether it is turned on, and whether it is deleted. Two of TMDB are in use. */
    private const array CONNECTIONS = [
        1 => ['themoviedb', 1, false],
        2 => ['plex', 1, false],
        3 => ['themoviedb', 0, false],
        4 => ['plex', 1, true],
        5 => ['thetvdb', 1, false],
        6 => ['jellyfin', 1, false],
        7 => ['emby', 0, false],
        8 => ['themoviedb', 1, false],
        9 => ['thetvdb', 1, true],
    ];

    /** The connections a provider's credit can name, the last of which is not there. */
    private const array PROVIDERS = [1, 3, 5, 8, 9, 99];

    /** The connections a media server's credit can name, the last of which is not there. */
    private const array SERVERS = [2, 4, 6, 7, 99];

    /** The Metadata Priority a library is saved with, or null for a library that never saved one. */
    private const array PRIORITIES = [null, ['servarr', 'nfo', 'plex', 'themoviedb', 'thetvdb', 'mediainfo'], ['servarr', 'nfo', 'plex', 'thetvdb', 'themoviedb', 'mediainfo']];

    private int $id = 0;

    private function __construct(
        public readonly SqliteConnection $db,
        public readonly MainDatabase $database,
        private readonly Randomizer $random,
    ) {}

    /** @param Stub&LoggerInterface $logger */
    public static function of(int $seed, int $titles, LoggerInterface $logger): self
    {
        $db = new SqliteConnection(':memory:');
        $db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...));
        $main = new class ($db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $library = new self($db, $main, new Randomizer(new Mt19937($seed)));
        $library->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($db);
        $library->exec('BEGIN');
        foreach (self::CONNECTIONS as $id => [$type, $enabled, $deleted]) {
            $library->insert('connections', ['id' => $id, 'config_key' => "c{$id}", 'name' => "C{$id}", 'type' => $type, 'enabled' => $enabled, 'deleted_at' => $deleted ? self::NOW : null]);
        }
        $priority = self::PRIORITIES[$seed % count(self::PRIORITIES)];
        $library->exec($priority === null
            ? "DELETE FROM app_settings WHERE setting_key = 'metadata.source_precedence'"
            : "UPDATE app_settings SET setting_value = '" . json_encode($priority) . "' WHERE setting_key = 'metadata.source_precedence'");
        for ($person = 1; $person <= 9; $person++) {
            $library->row('people', ['id' => $person, 'name' => "P{$person}"]);
        }
        $library->id = 100;
        for ($title = 0; $title < $titles; $title++) {
            $library->title($title);
        }
        for ($loose = 0; $loose < 3; $loose++) {
            $library->version(null, "/m/loose {$loose}.mkv", false);
        }
        $library->exec('COMMIT');

        return $library;
    }

    public function exec(string $sql): void
    {
        Assert::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . ' in ' . $sql);
    }

    private function title(int $number): void
    {
        $kind = $this->pick(['series', 'series', 'movie', 'album']);
        $folder = "/m/T{$number}";
        $title = $this->row('media_titles', ['kind' => $kind, 'title' => "T{$number}", 'title_path' => $folder]);
        $this->titleCredits($title);
        $entries = [];
        for ($volume = $kind === 'movie' ? 0 : $this->random->getInt(0, 3); $volume > 0; $volume--) {
            $volumeId = $this->row('media_volumes', ['media_title_id' => $title, 'number' => $volume - 1]);
            for ($entry = $this->random->getInt(0, 4); $entry > 0; $entry--) {
                $entries[] = $entryId = $this->row('media_entries', ['media_volume_id' => $volumeId, 'media_title_id' => $title, 'number' => $entry]);
                $this->entryCredits($entryId);
            }
        }
        $extras = [];
        foreach ($this->some(self::EXTRA_KEYS, 3) as $key) {
            $extras[] = [$key, $this->row('media_title_extras', ['media_title_id' => $title, 'extra_key' => $key])];
        }
        $videos = [];
        for ($line = $this->random->getInt(0, 9); $line > 0; $line--) {
            $videos[] = $video = $this->row('media_items', ['media_title_id' => $title, 'kind' => 'media', 'part_number' => $this->pick([1, 1, 1, 2, 3])]);
            $this->link($title, $video, $this->episodes($entries));
            $this->versions($video, $folder, 'mkv');
        }
        for ($line = $this->random->getInt(0, 4); $line > 0 && $extras !== []; $line--) {
            [$key, $extraId] = $this->pick($extras);
            $videos[] = $extra = $this->row('media_items', ['media_title_id' => $title, 'kind' => 'extra', 'extra_key' => $key, 'media_title_extra_id' => $extraId, 'part_number' => $this->pick([1, 1, 2])]);
            $this->link($title, $extra, $this->pick([[], [], $this->episodes($entries)]));
            $this->versions($extra, $folder, 'mkv');
        }
        for ($line = $this->random->getInt(0, 5); $line > 0; $line--) {
            $video = $videos === [] || $this->random->getInt(0, 2) === 0 ? null : $this->pick($videos);
            $side = $this->row('media_items', ['media_title_id' => $title, 'kind' => 'companion', 'video_item_id' => $video, 'part_number' => $this->pick([1, 1, 2])]);
            if ($video === null) {
                $this->link($title, $side, $this->episodes($entries));
            }
            $this->versions($side, $folder, $this->pick(['srt', 'nfo', 'jpg']));
        }
        $this->changeAVideo($title, $videos, $entries);
    }

    /**
     * Puts a video on other episodes, or another part, after its side files came, as a rename or an
     * answer of Sonarr does, or takes its side files off it, so the side files' lines follow.
     *
     * @param list<int> $videos
     * @param list<int> $entries
     */
    private function changeAVideo(int $title, array $videos, array $entries): void
    {
        if ($videos === []) {
            return;
        }
        $video = $this->pick($videos);
        switch ($this->random->getInt(0, 3)) {
            case 0:
                $this->exec("DELETE FROM media_entry_items WHERE media_item_id = {$video}");
                $this->link($title, $video, $this->episodes($entries));
                break;
            case 1:
                $this->exec("UPDATE media_items SET part_number = 3 WHERE id = {$video}");
                break;
            case 2:
                $this->exec("UPDATE media_items SET video_item_id = NULL WHERE video_item_id = {$video}");
                break;
            default:
        }
    }

    /**
     * Some episodes in any order: none, one as most files hold, two, or many.
     *
     * @param list<int> $entries
     * @return list<int>
     */
    private function episodes(array $entries): array
    {
        return $this->some($entries, $this->pick([0, 1, 1, 1, 2, 2, 3, 12]));
    }

    /** @param list<int> $entries Linked in this order, at positions that may have a gap after the first. */
    private function link(int $title, int $line, array $entries): void
    {
        $position = 1;
        foreach ($entries as $entry) {
            $this->insert('media_entry_items', ['media_entry_id' => $entry, 'media_item_id' => $line, 'media_title_id' => $title, 'position' => $position, 'created_at' => self::NOW]);
            $position += $this->pick([1, 1, 1, 2]);
        }
    }

    /** Gives a line up to four versions, of which any number are gone, and some hold the bytes of another. */
    private function versions(int $line, string $folder, string $extension): void
    {
        for ($version = $this->pick([0, 1, 1, 1, 2, 4]); $version > 0; $version--) {
            $path = $folder . $this->pick(['', '/Season 1', '/season 1']) . '/' . $this->id . '.' . $this->pick([$extension, $extension, strtoupper($extension), 'mp4', '']);
            $this->version($line, rtrim($path, '.'), $this->random->getInt(0, 2) === 0);
        }
    }

    private function version(?int $line, string $path, bool $gone): void
    {
        $file = $this->id + 1;
        $this->row('media_files', [
            'media_item_id' => $line, 'file_path' => $path, 'filename' => basename($path), 'file_extension' => pathinfo($path, PATHINFO_EXTENSION),
            'file_size' => $this->pick([100, 200, 300]), 'edge_hash' => $this->pick(['h1', 'h2', 'h3', null]), 'file_mtime' => $this->random->getInt(1, 5),
            // Two files can leave in one second, so the later row is the last version.
            'deleted_at' => $gone ? $this->pick(['2026-02-01 00:00:00', '2026-02-02 00:00:00']) : null, 'deleted_reason' => $gone ? $this->pick([DeleteReason::MISSING, DeleteReason::TRASHED]) : null,
        ]);
        if ($this->random->getInt(0, 4) > 0) {
            $this->insert('mediainfo_general_tracks', ['media_file_id' => $file, 'source_mtime' => 1, 'source_size' => 1, 'duration' => $this->pick([null, 10.0, 20.0, 30.0]), 'overall_bit_rate' => $this->pick([null, 1000, 3000])]);
        }
        for ($track = $this->random->getInt(0, 2); $track > 0; $track--) {
            $this->insert('mediainfo_video_tracks', ['media_file_id' => $file, 'stream_order' => $track, 'stream_kind_order' => $track, 'format' => 'HEVC', 'height' => $this->pick([null, 720, 1080])]);
            $this->insert('mediainfo_audio_tracks', ['media_file_id' => $file, 'stream_order' => $track, 'stream_kind_order' => $track, 'language_normalized' => $this->pick([null, 'en', 'de', 'ja'])]);
        }
    }

    /**
     * Credits people of the title by several sources at once: a tag or a server that is not known, the
     * NFO file, whose credits name connection 0, the media servers, and the providers, each with a
     * cast of its own, and at times a source a person put first for the title.
     */
    private function titleCredits(int $title): void
    {
        foreach ($this->some([[null, null], [0, null], ...array_map(static fn(int $server): array => [null, $server], self::SERVERS), ...array_map(static fn(int $provider): array => [$provider, null], self::PROVIDERS)], $this->pick([0, 1, 2, 3, 5])) as [$provider, $server]) {
            for ($credit = $this->random->getInt(1, 4); $credit > 0; $credit--) {
                $this->exec('INSERT OR IGNORE INTO media_title_people (media_title_id, person_id, role_kind, provider_connection_id, server_connection_id, created_at, updated_at) VALUES ('
                    . $title . ', ' . $this->random->getInt(1, 9) . ", '" . $this->pick(self::ROLES) . "', " . ($provider ?? 'NULL') . ', ' . ($server ?? 'NULL') . ", '" . self::NOW . "', '" . self::NOW . "')");
            }
        }
        $first = $this->pick([null, null, 'themoviedb', 'thetvdb', 'plex', 'nfo']);
        if ($first !== null) {
            $this->insert('media_title_metadata_choices', ['media_title_id' => $title, 'first_source' => $first, 'chosen_at' => self::NOW]);
        }
    }

    /** Credits people of an episode or a track with one role or several, whoever wrote the credit. */
    private function entryCredits(int $entry): void
    {
        for ($credit = $this->pick([0, 0, 1, 3, 6]); $credit > 0; $credit--) {
            $source = $this->pick([null, null, 0, ...self::PROVIDERS]);
            $this->exec('INSERT OR IGNORE INTO media_entry_people (media_entry_id, person_id, role_kind, provider_connection_id, created_at, updated_at) VALUES (' . $entry . ', '
                . $this->random->getInt(1, 9) . ", '" . $this->pick(self::ROLES) . "', " . ($source ?? 'NULL') . ", '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    /**
     * @template T
     * @param non-empty-list<T> $values
     * @return T
     */
    private function pick(array $values): mixed
    {
        return $values[$this->random->getInt(0, count($values) - 1)];
    }

    /**
     * Up to `$count` of the values, in any order.
     *
     * @template T
     * @param list<T> $values
     * @return list<T>
     */
    private function some(array $values, int $count): array
    {
        return array_slice($this->random->shuffleArray($values), 0, $count);
    }

    /** @param array<string, int|float|string|null> $values */
    private function row(string $table, array $values): int
    {
        $id = (int) ($values['id'] ?? ++$this->id);
        $this->insert($table, $values + ['id' => $id, 'created_at' => self::NOW] + ($table === 'media_files' ? [] : ['updated_at' => self::NOW]));

        return $id;
    }

    /** @param array<string, int|float|string|null> $values */
    private function insert(string $table, array $values): void
    {
        $this->exec("INSERT INTO {$table} (" . implode(', ', array_keys($values)) . ') VALUES ('
            . implode(', ', array_map(static fn(int|float|string|null $value): string => match (true) {
                $value === null => 'NULL',
                is_string($value) => "'" . str_replace("'", "''", $value) . "'",
                default => (string) $value,
            }, $values)) . ')');
    }
}
