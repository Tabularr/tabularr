<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Scanner\MediaPartParser;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Part Number reads a first part as {@see MediaPartParser} does, over folders of files whose names are
 * made up from part words, indexes, and the things a name can hold beside them: two indexes, an edition
 * tag, a number in the title, letters of either case, an emoji, a combining mark, and a name or a path
 * near its longest.
 *
 * Each file's line holds the part `MediaPartParser::stackPart()` gives it among its folder's videos, as
 * a scan stores it. A first part is one whose name stacks, alone, with that of a later part of the same
 * film or episode in the same folder.
 */
final class PartNumbersOfMadeUpFoldersTest extends TestCase
{
    private const int TITLES = 3000;

    private const array STEMS = ['Film', 'Film (2001)', 'Film Part 2 (2011)', 'Depart', "Cafe\u{301}", "\u{1F600} Film", 'Film 10', 'Film v1', 'LONG'];

    private const array WORDS = ['part', 'pt', 'cd', 'dvd', 'disc', 'disk', 'Part', 'CD', 'v', 'S01E0', ''];

    private const array INDEXES = ['1', '1', '2', '2', '3', '9', 'a', 'b', 'A', 'B', 'h', 'i', '0', '10', '12'];

    private SqliteConnection $db;

    private Randomizer $random;

    private int $id = 0;

    /** @var array<int, array{title: int, folder: string, name: string, entry: int|null, kind: MediaKind, part: int}> */
    private array $videos = [];

    /** @var array<int, int> The video of each subtitle, by their files. */
    private array $subtitles = [];

    public function testAPartNumberIsTheOneTheNamesSay(): void
    {
        $this->build();
        $expected = [];
        foreach ($this->videos as $id => $video) {
            $expected[$id] = $video['part'] > 1 ? $video['part'] : ($this->isAFirstPart($video) ? 1 : null);
        }
        foreach ($this->subtitles as $id => $video) {
            $expected[$id] = $expected[$video];
        }
        ksort($expected);
        $shown = array_count_values(array_map(static fn(?int $part): string => $part === null ? 'none' : (string) $part, $expected));
        self::assertGreaterThan(300, $shown['1'] ?? 0);
        self::assertGreaterThan(300, $shown['2'] ?? 0);
        self::assertGreaterThan(300, $shown['none'] ?? 0);

        $library = $this->parts(CalculatedFieldCatalog::derivedJoins(['file_part']), []);
        $page = CalculatedFieldCatalog::pageJoins(['file_part'], 'SELECT id FROM media_files WHERE deleted_at IS NULL');

        self::assertSame([], $this->wrong($expected, $library), 'The library form.');
        self::assertSame([], $this->wrong($expected, $this->parts($page['joins'], $page['with'])), 'The form of a page.');
    }

    /**
     * @param array<int, int|null> $expected
     * @param array<int, int|null> $found
     * @return array<string, array{int|null, int|null}> The expected and the found part of each file told wrong, by path.
     */
    private function wrong(array $expected, array $found): array
    {
        self::assertSame(array_keys($expected), array_keys($found));
        $wrong = [];
        foreach ($expected as $id => $part) {
            if ($part !== $found[$id]) {
                $video = $this->videos[$this->subtitles[$id] ?? $id];
                $wrong[$video['folder'] . '/' . $video['name'] . ' ' . $id] = [$part, $found[$id]];
            }
        }

        return array_slice($wrong, 0, 20);
    }

    /** @param array{title: int, folder: string, name: string, entry: int|null, kind: MediaKind, part: int} $video */
    private function isAFirstPart(array $video): bool
    {
        $parser = new MediaPartParser();

        return array_any($this->videos, static fn(array $other): bool => $other['title'] === $video['title'] && $other['folder'] === $video['folder']
            && $other['entry'] === $video['entry'] && $other['part'] > 1
            && $parser->stackPart($other['name'], [$video['name']], $other['kind']) > 1
            && $parser->stackPart($video['name'], [$other['name']], $video['kind']) === 1);
    }

    /**
     * @param list<string> $joins
     * @param list<string> $with
     * @return array<int, int|null>
     */
    private function parts(array $joins, array $with): array
    {
        $read = $this->db->query(($with === [] ? '' : 'WITH ' . implode(', ', $with) . ' ') . 'SELECT mf.id, cfp.part_number FROM media_files mf ' . implode(' ', $joins) . ' WHERE mf.deleted_at IS NULL ORDER BY mf.id');
        self::assertNotFalse($read, $this->db->lastErrorMsg());
        $parts = [];
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $parts[RowCast::int($row[0])] = RowCast::nullableInt($row[1]);
        }

        return $parts;
    }

    private function build(): void
    {
        $this->random = new Randomizer(new Mt19937(831));
        $this->db = new SqliteConnection(':memory:');
        $this->db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...));
        $main = new class ($this->db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        $this->exec('BEGIN');
        for ($title = 0; $title < self::TITLES; $title++) {
            $this->title($title);
        }
        $this->exec('COMMIT');
    }

    private function title(int $number): void
    {
        $kind = $this->pick([MediaKind::Movie, MediaKind::Series, MediaKind::Series, MediaKind::Music]);
        $path = $this->pick(['/m/T' . $number, '/m/T' . $number . '/' . str_repeat('folder/', 40) . 'end']);
        $title = $this->row('media_titles', ['kind' => $kind->titleKind(), 'title' => 'T', 'title_path' => '/m/T' . $number]);
        $entries = [null];
        if ($kind !== MediaKind::Movie) {
            $volume = $this->row('media_volumes', ['media_title_id' => $title, 'number' => 1]);
            $entries = [$this->row('media_entries', ['media_title_id' => $title, 'media_volume_id' => $volume, 'number' => 1]), $this->row('media_entries', ['media_title_id' => $title, 'media_volume_id' => $volume, 'number' => 2])];
        }
        $stem = str_replace('LONG', str_repeat('Long ', 40), $this->pick(self::STEMS)) . $this->pick([' - ', '.', ' ', '']);
        // MediaPartParser takes the d of "Depart disk 1" for the index of "part", so no word follows that stem.
        $words = str_starts_with($stem, 'Depart') ? ['', ''] : [$this->pick(self::WORDS), $this->pick(self::WORDS)];
        $spaces = $this->pick(['', '', ' ', '  ', '0', ' 0']);
        $tails = $this->pick([[''], [''], [' {edition-Part 1}', ' {edition-Part 2}'], [' pt1', ' pt2'], [' CD1', ' CD2', ' CDB'], [" \u{1F600}"], [' 1080p']]);
        $videos = [];
        for ($file = $this->random->getInt(2, 6); $file > 0; $file--) {
            $name = $stem . $this->pick([$words[0], $words[0], $words[0], $words[1]]) . $spaces . $this->pick(self::INDEXES) . $this->pick($tails) . '.mkv';
            $folder = $this->pick([$path, $path, $path, $path . '/other']);
            $videos[$folder . '/' . $name] = ['title' => $title, 'folder' => $folder, 'name' => $name, 'entry' => $this->pick([$entries[0], $entries[0], $entries[1] ?? null]), 'kind' => $kind, 'part' => 1];
        }
        $gone = $this->random->getInt(0, 4) === 0 ? array_rand($videos) : null;
        foreach ($videos as $file => $video) {
            $siblings = array_column(array_filter($videos, static fn(array $other): bool => $other['folder'] === $video['folder'] && $other['name'] !== $video['name']), 'name');
            $video['part'] = (new MediaPartParser())->stackPart($video['name'], $siblings, $kind);
            $line = $this->row('media_items', ['media_title_id' => $title, 'kind' => 'media', 'part_number' => $video['part']]);
            if ($video['entry'] !== null) {
                $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$video['entry']}, {$line}, {$title}, 1, '2026')");
            }
            // A later part that left after the others were read, so nothing tells the first part any more.
            $id = $this->file($line, (string) $file, $file === $gone);
            if ($file === $gone) {
                continue;
            }
            $this->videos[$id] = $video;
            if ($this->random->getInt(0, 2) === 0) {
                $side = $this->row('media_items', ['media_title_id' => $title, 'kind' => 'companion', 'video_item_id' => $line, 'part_number' => $video['part']]);
                $this->subtitles[$this->file($side, substr((string) $file, 0, -4) . '.en.srt', false)] = $id;
            }
        }
    }

    private function file(int $line, string $path, bool $gone): int
    {
        return $this->row('media_files', ['media_item_id' => $line, 'file_path' => $path, 'filename' => basename($path), 'file_extension' => pathinfo($path, PATHINFO_EXTENSION), 'file_size' => 1, 'file_mtime' => 1, 'deleted_at' => $gone ? '2026-02-01 00:00:00' : null]);
    }

    /** @param array<string, int|string|null> $values */
    private function row(string $table, array $values): int
    {
        $values = ['id' => ++$this->id, 'created_at' => '2026-01-01 00:00:00'] + $values + ($table === 'media_files' ? [] : ['updated_at' => '2026-01-01 00:00:00']);
        $this->exec("INSERT INTO {$table} (" . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_map(
            static fn(int|string|null $value): string => $value === null ? 'NULL' : (is_int($value) ? (string) $value : "'" . SqliteConnection::escapeString($value) . "'"),
            $values,
        )) . ')');

        return $this->id;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . ' in ' . $sql);
    }

    /**
     * @template T
     * @param non-empty-list<T> $of
     * @return T
     */
    private function pick(array $of): mixed
    {
        return $of[$this->random->getInt(0, count($of) - 1)];
    }
}
