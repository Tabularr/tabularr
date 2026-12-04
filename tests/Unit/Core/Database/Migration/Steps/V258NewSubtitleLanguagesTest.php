<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V253SubtitleChecks;
use App\Core\Database\Migration\Steps\V255NewSubtitleStates;
use App\Core\Database\Migration\Steps\V258NewSubtitleLanguages;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\RowCast;
use App\Core\Utils\SubtitleLanguageFromName;
use PHPUnit\Framework\TestCase;

/**
 * The step gives each New Subtitles row listed before step 255 the language a new row of its
 * kind gets: a file's row the language its name claims, and a track's row the language MediaInfo
 * stored for the track. A row that names no language keeps none, and a row with a language is
 * left as it is.
 */
final class V258NewSubtitleLanguagesTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER, filename TEXT)');
        $this->db->exec('CREATE TABLE mediainfo_text_tracks (id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER, stream_order INTEGER, language_normalized TEXT)');
        $this->db->exec('INSERT INTO media_items DEFAULT VALUES');
        self::assertSucceeded((new V253SubtitleChecks())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
        self::assertSucceeded((new V255NewSubtitleStates())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachRowGetsTheLanguageANewRowOfItsKindGets(): void
    {
        $files = [
            1 => 'Show - S01E01.en.srt',
            2 => 'Show - S01E02.pt.forced.srt',
            3 => 'Show - S01E03.srt',
            4 => 'Part.II.srt',
            5 => 'Show - S01E05.mkv',
            6 => 'Show - S01E06.fr.srt',
            7 => 'Show - S01E07.mkv',
            8 => 'Show - S01E08.deu.sdh.srt',
        ];
        foreach ($files as $id => $name) {
            $this->db->exec(sprintf("INSERT INTO media_files (id, media_item_id, filename) VALUES (%d, 1, '%s')", $id, $name));
        }
        $this->db->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, language_normalized) VALUES (5, 3, ' es '), (5, 4, NULL), (7, 2, 'ja')");
        $insert = "INSERT INTO media_new_subtitles (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, language)
                   VALUES (1, %d, %s, 'h%d', 'library', 'new', '2026-11-28 10:00:00', %s, %s)";
        $this->db->exec(sprintf($insert, 1, 'NULL', 1, "'2026-11-28 11:00:00'", 'NULL'));
        $this->db->exec(sprintf($insert, 2, 'NULL', 2, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 3, 'NULL', 3, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 4, 'NULL', 4, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 5, '3', 5, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 5, '4', 6, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 6, 'NULL', 7, 'NULL', "'DE'"));
        $this->db->exec(sprintf($insert, 7, '2', 8, 'NULL', "'KO'"));
        $this->db->exec(sprintf($insert, 8, 'NULL', 9, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 7, '9', 10, 'NULL', 'NULL'));

        $this->apply();
        $this->apply();

        self::assertSame([
            '1:' => ['EN', '2026-11-28 11:00:00'],
            '2:' => ['PT', null],
            '3:' => [null, null],
            '4:' => [null, null],
            '5:3' => ['ES', null],
            '5:4' => [null, null],
            '6:' => ['DE', null],
            '7:2' => ['KO', null],
            '7:9' => [null, null],
            '8:' => ['DE', null],
        ], $this->rows());
    }

    public function testAFileRowTakesWhatTheParserOfANewRowAnswersForEveryName(): void
    {
        $parser = new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils()));
        $names = ['Film.en.srt', 'Film.EN.forced.srt', 'Film.pt-BR.srt', 'Film.zh_Hans.srt', 'Film_track4_[eng].srt', 'Film.hi.srt', 'Film.no.srt', 'en.srt', 'Film.2019.srt', 'Film.english.srt', "Film's.it.srt"];
        foreach ($names as $index => $name) {
            $id = $index + 1;
            $statement = $this->db->prepare('INSERT INTO media_files (id, media_item_id, filename) VALUES (:id, 1, :name)');
            self::assertNotFalse($statement);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->bindValue(':name', $name);
            self::assertNotFalse($statement->execute());
            $this->db->exec(sprintf("INSERT INTO media_new_subtitles (media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at) VALUES (1, %d, 'h%d', 'library', 'new', '2026-11-28 10:00:00')", $id, $id));
        }

        $this->apply();

        $expected = [];
        foreach ($names as $index => $name) {
            $code = $parser->resolve($name);
            $expected[($index + 1) . ':'] = [$code === null ? null : strtoupper($code), null];
        }
        self::assertSame($expected, $this->rows());
    }

    private function apply(): void
    {
        self::assertSucceeded((new V258NewSubtitleLanguages())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    /** @return array<string, array{0: ?string, 1: ?string}> Each row's file and track, with its language and its check. */
    private function rows(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT media_file_id, track_number, language, checked_at FROM media_new_subtitles ORDER BY media_file_id, track_number');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::int($row['media_file_id'] ?? null) . ':' . RowCast::nullableString($row['track_number'] ?? null)] = [RowCast::nullableString($row['language'] ?? null), RowCast::nullableString($row['checked_at'] ?? null)];
        }

        return $rows;
    }

    private function ddl(): SchemaDdlOperations
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
    }
}
