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

/**
 * A library with a file of every kind an identity can take, each known by its name: files of several
 * episodes, copies, parts, extras, side files with and without a video, films, music, files nothing
 * identified, and lines of one and of several versions.
 *
 * {@see $files} gives the id of the file that is on the disk now, or of the last version of one that
 * is gone, by its name below the folder of its title.
 */
final class IdentityLibrary
{
    /** @var array<string, int> */
    public array $files = [];

    private int $id = 0;

    private function __construct(public readonly SqliteConnection $db, public readonly MainDatabase $database) {}

    /** @param Stub&LoggerInterface $logger */
    public static function build(LoggerInterface $logger): self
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
        $library = new self($db, $main);
        $library->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($db);
        $library->series();
        $library->films();
        $library->music();

        return $library;
    }

    private function series(): void
    {
        $show = $this->title('series', '/m/Show');
        $one = $this->row('media_volumes', ['media_title_id' => $show, 'number' => 1]);
        $two = $this->row('media_volumes', ['media_title_id' => $show, 'number' => 2]);
        $e = [];
        foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 24] as $number) {
            $e[$number] = $this->row('media_entries', ['media_volume_id' => $one, 'media_title_id' => $show, 'number' => $number]);
        }
        $e[201] = $this->row('media_entries', ['media_volume_id' => $two, 'media_title_id' => $show, 'number' => 1]);

        // An episode in two copies, one with a subtitle, an NFO file, and a subtitle no video is named in.
        $copy = $this->video($show, [$e[1]], '/m/Show/Show - S01E01 - 1080p.mkv');
        $this->sideFile($show, $copy, '/m/Show/Show - S01E01 - 1080p.en.srt');
        $this->sideFile($show, $copy, '/m/Show/Show - S01E01 - 1080p.nfo');
        $this->video($show, [$e[1]], '/m/Show/Show - S01E01 - 720p.mkv');
        $this->file($this->line($show, 'companion', [$e[1]]), '/m/Show/Show - S01E01.de.srt');

        // Two copies of a double episode, and a file of the same two in the other order.
        $double = $this->video($show, [$e[2], $e[3]], '/m/Show/Show - S01E02-E03 - 1080p.mkv');
        $this->sideFile($show, $double, '/m/Show/Show - S01E02-E03 - 1080p.en.srt');
        $this->video($show, [$e[2], $e[3]], '/m/Show/Show - S01E02-E03 - 720p.mkv');
        $this->video($show, [$e[3], $e[2]], '/m/Show/Show - S01E03-E02.mkv');
        $this->video($show, [$e[2]], '/m/Show/Show - S01E02.mkv');

        // Episodes that do not follow each other, and episodes of two seasons.
        $this->video($show, [$e[4], $e[6]], '/m/Show/Show - S01E04E06.mkv');
        $this->video($show, [$e[24], $e[201]], '/m/Show/Show - S01E24-S02E01.mkv');

        // An episode in two parts with a subtitle each, and a whole copy whose name is as long as a part's.
        $first = $this->video($show, [$e[7]], '/m/Show/Show - S01E07 - part1.mkv');
        $this->sideFile($show, $first, '/m/Show/Show - S01E07 - part1.en.srt');
        $second = $this->video($show, [$e[7]], '/m/Show/Show - S01E07 - part2.mkv', 2);
        $this->sideFile($show, $second, '/m/Show/Show - S01E07 - part2.en.srt');
        $this->video($show, [$e[7]], '/m/Show/Show - S01E07 - 1080p.mkv');

        // An episode whose only file is gone, with a subtitle that stayed.
        $gone = $this->line($show, 'media', [$e[8]]);
        $this->versions($gone, [['/m/Show/Show - S01E08.mkv', 'gone', DeleteReason::MISSING]]);
        $this->sideFile($show, $gone, '/m/Show/Show - S01E08.en.srt');

        // Videos no name identified, one with a subtitle, and a picture of the series.
        $unknown = $this->video($show, [], '/m/Show/unknown one.mkv');
        $this->sideFile($show, $unknown, '/m/Show/unknown one.en.srt');
        $this->video($show, [], '/m/Show/unknown two.mkv');
        $this->file($this->line($show, 'companion', []), '/m/Show/poster.jpg');
        $this->file(null, '/m/Show/new.mkv');
    }

    private function films(): void
    {
        // A film in two parts, with a subtitle of the first, beside a whole copy and two copies of a trailer.
        $film = $this->title('movie', '/m/Film');
        $first = $this->video($film, [], '/m/Film/Film cd1.mkv');
        $this->sideFile($film, $first, '/m/Film/Film cd1.en.srt');
        $this->video($film, [], '/m/Film/Film cd2.mkv', 2);
        $this->video($film, [], '/m/Film/Film all.mkv');
        $trailer = $this->row('media_title_extras', ['media_title_id' => $film, 'extra_key' => "'trailer'"]);
        foreach (['mkv', 'mp4'] as $extension) {
            $this->file($this->row('media_items', ['media_title_id' => $film, 'kind' => "'extra'", 'extra_key' => "'trailer'", 'media_title_extra_id' => $trailer]), "/m/Film/Film-trailer.{$extension}");
        }
        $this->file($this->line($film, 'companion', []), '/m/Film/poster.jpg');

        // A first part whose second part is gone from the disk, and a second part that is alone.
        $left = $this->title('movie', '/m/Left');
        $this->video($left, [], '/m/Left/Left cd1.mkv');
        $this->versions($this->line($left, 'media', [], 2), [['/m/Left/Left cd2.mkv', 'gone', DeleteReason::MISSING]]);
        $alone = $this->title('movie', '/m/Alone');
        $this->video($alone, [], '/m/Alone/Alone cd2.mkv', 2);

        // A film of one line per file, each line with its own past.
        $past = $this->title('movie', '/m/Past');
        foreach (self::pasts() as $name => [$versions]) {
            $this->files[$name] = $this->versions($this->line($past, 'media', []), $versions);
        }
        $followed = $this->line($past, 'media', []);
        $this->versions($followed, [['/m/Past/followed.mkv', 'a', DeleteReason::PROCESSED], ['/m/Past/followed.mkv', 'b', null]]);
        $this->versions($this->line($past, 'companion', [], 1, $followed), [
            ['/m/Past/followed.en.srt', 's1', DeleteReason::CHANGED], ['/m/Past/followed.en.srt', 's2', DeleteReason::CHANGED],
            ['/m/Past/followed.en.srt', 's3', DeleteReason::RENAMED], ['/m/Past/followed.sdh.en.srt', 's3', null],
        ]);
    }

    /**
     * The pasts of a file, each with how many versions a person counts in it. A row is the path, the
     * bytes, and why it ended, or null for the version on the disk.
     *
     * @return array<string, array{non-empty-list<array{string, string, string|null}>, int}>
     */
    public static function pasts(): array
    {
        $at = static fn(string $name): string => '/m/Past/' . $name . '.mkv';

        return [
            'never replaced' => [[[$at('never replaced'), 'a', null]], 1],
            'renamed' => [[[$at('old name'), 'a', DeleteReason::RENAMED], [$at('renamed'), 'a', null]], 1],
            'moved twice' => [[['/old/moved twice.mkv', 'a', DeleteReason::MOVED], ['/older/moved twice.mkv', 'a', DeleteReason::MOVED], [$at('moved twice'), 'a', null]], 1],
            'converted' => [[[$at('converted'), 'a', DeleteReason::PROCESSED], [$at('converted'), 'b', null]], 2],
            'converted and renamed' => [[[$at('before'), 'a', DeleteReason::PROCESSED], [$at('before'), 'b', DeleteReason::RENAMED], [$at('converted and renamed'), 'b', null]], 2],
            'converted and upgraded' => [[[$at('release A'), 'a', DeleteReason::PROCESSED], [$at('release A'), 'b', DeleteReason::MISSING], [$at('release B'), 'c', null]], 3],
            'left and came back' => [[[$at('left and came back'), 'a', DeleteReason::MISSING], [$at('left and came back'), 'a', null]], 1],
            'came back elsewhere' => [[[$at('was here'), 'a', DeleteReason::MISSING], [$at('came back elsewhere'), 'a', null]], 1],
            'changed on disk' => [[[$at('changed on disk'), 'a', DeleteReason::CHANGED], [$at('changed on disk'), 'b', null]], 2],
            'touched' => [[[$at('touched'), 'a', DeleteReason::CHANGED], [$at('touched'), 'a', null]], 1],
            'a second row of one path' => [[[$at('a second row of one path'), 'a', DeleteReason::DUPLICATE_LIVE_PATH], [$at('a second row of one path'), 'a', null]], 1],
            'restored' => [[[$at('restored'), 'a', DeleteReason::PROCESSED], [$at('restored'), 'b', DeleteReason::ROLLED_BACK], [$at('restored'), 'a', null]], 2],
        ];
    }

    private function music(): void
    {
        $album = $this->title('album', '/m/Album');
        $tracks = [];
        foreach ([1, 2] as $number) {
            $disc = $this->row('media_volumes', ['media_title_id' => $album, 'number' => $number]);
            foreach ([1, 2, 3] as $track) {
                $tracks[] = $this->row('media_entries', ['media_volume_id' => $disc, 'media_title_id' => $album, 'number' => $track]);
            }
        }
        // Single tracks, one in two formats, the whole album in one file, and its cover.
        $this->file($this->line($album, 'media', [$tracks[0]]), '/m/Album/1-01.flac');
        $this->file($this->line($album, 'media', [$tracks[0]]), '/m/Album/1-01.mp3');
        $this->file($this->line($album, 'media', [$tracks[1]]), '/m/Album/1-02.flac');
        $this->file($this->line($album, 'media', $tracks), '/m/Album/Album.flac');
        $this->file($this->line($album, 'companion', []), '/m/Album/cover.jpg');
    }

    private function title(string $kind, string $path): int
    {
        return $this->row('media_titles', ['kind' => "'{$kind}'", 'title' => "'" . basename($path) . "'", 'title_path' => "'{$path}'"]);
    }

    /** @param list<int> $entries */
    private function video(int $title, array $entries, string $path, int $part = 1): int
    {
        $line = $this->line($title, 'media', $entries, $part);
        $this->file($line, $path);

        return $line;
    }

    private function sideFile(int $title, int $video, string $path): void
    {
        $this->file($this->line($title, 'companion', [], 1, $video), $path);
    }

    /** @param list<int> $entries */
    private function line(int $title, string $kind, array $entries, int $part = 1, ?int $video = null): int
    {
        $line = $this->row('media_items', ['media_title_id' => $title, 'kind' => "'{$kind}'", 'part_number' => $part, 'video_item_id' => $video ?? 'NULL']);
        foreach ($entries as $index => $entry) {
            $this->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ('
                . "{$entry}, {$line}, {$title}, " . ($index + 1) . ", '2026-01-01 00:00:00')");
        }

        return $line;
    }

    private function file(?int $line, string $path): void
    {
        $this->versions($line, [[$path, $path, null]]);
    }

    /**
     * Writes the versions of a line, one a day, and returns the id of the last. The bytes of two lines
     * differ, whatever they are named.
     *
     * @param non-empty-list<array{string, string, string|null}> $versions
     */
    private function versions(?int $line, array $versions): int
    {
        $id = 0;
        foreach ($versions as $day => [$path, $bytes, $ended]) {
            $id = ++$this->id;
            $name = basename($path);
            $item = $line ?? 'NULL';
            $from = sprintf('2026-01-%02d 00:00:00', $day + 1);
            $until = $ended === null ? 'NULL, NULL' : sprintf("'2026-01-%02d 00:00:00', '%s'", $day + 2, $ended);
            $size = strlen($bytes) * 100;
            $hash = md5($line . $bytes);
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $this->exec('INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason)'
                . " VALUES ({$id}, {$item}, '{$path}', '{$name}', '{$extension}', {$size}, {$day}, '{$hash}', '{$from}', {$until})");
            $this->files[$name] = $id;
        }

        return $id;
    }

    /** @param array<string, int|string> $values Each value as the SQL that writes it. */
    private function row(string $table, array $values): int
    {
        $id = ++$this->id;
        $values = ['id' => $id] + $values + ['created_at' => "'2026-01-01 00:00:00'", 'updated_at' => "'2026-01-01 00:00:00'"];
        $this->exec("INSERT INTO {$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', $values) . ')');

        return $id;
    }

    private function exec(string $sql): void
    {
        Assert::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . ' in ' . $sql);
    }
}
