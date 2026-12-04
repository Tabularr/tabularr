<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V199ReadableColumnLabels;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/**
 * V199 renames the header a column preset stored for three fields. A header the user typed, the
 * order of the columns, and every other preset keep their bytes, and a second run changes
 * nothing.
 */
final class V199ReadableColumnLabelsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        self::assertTrue($this->db->exec('PRAGMA user_version = 198'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredNinetyNine(): void
    {
        self::assertSame(199, (new V199ReadableColumnLabels())->targetVersion());
        self::assertNotSame('', (new V199ReadableColumnLabels())->describe());
    }

    public function testAStoredHeaderTakesTheColumnsLabelAndTheColumnsKeepTheirOrder(): void
    {
        $columns = [
            self::column('file.filename', 'Filename'),
            self::column('plex_title.rating_rt_critic', 'Rating Rt Critic'),
            self::column('title.rating_rt_audience', 'Rating Rt Audience'),
            self::column('emby_entry.originally_available_at', 'Originally Available At'),
            self::column('jellyfin_title.rating_rt_critic', 'Critics'),
            self::column('plex_title.title', 'Rating Rt Critic'),
        ];
        $this->preset(50, 'column', $columns);

        self::assertTrue($this->apply()->isSuccess());
        $once = $this->config(50);
        self::assertTrue($this->apply()->isSuccess());

        $fields = MediaTableMetadata::filterFields();
        foreach ([1, 2, 3] as $index) {
            $columns[$index]['label'] = Cast::toString($fields[$columns[$index]['key']]['label'] ?? '');
        }
        self::assertSame('Rotten Tomatoes Critics', $columns[1]['label']);
        self::assertSame($columns, $once);
        self::assertSame($once, $this->config(50));
    }

    public function testOtherPresetsAndUnreadableOnesKeepTheirBytes(): void
    {
        $this->preset(50, 'filter', [self::column('title.rating_rt_critic', 'Rating Rt Critic')]);
        $this->preset(51, 'column', [self::column('title.rating_rt_critic', 'Mine')]);
        $this->preset(52, 'column', ['title.rating_rt_critic', self::column('title.rating_rt_critic', 'Rating Rt Critic')]);
        self::assertTrue($this->db->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (53, 'column', 'Broken', '{not json')"));
        $before = $this->bytes();

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame($before, $this->bytes());
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'prepare' => ['prepare'];
        yield 'execute' => ['execute'];
    }

    #[DataProvider('failures')]
    public function testAFailingStatementIsAFailureThatNamesIt(string $failure): void
    {
        $this->preset(50, 'column', [self::column('title.rating_rt_critic', 'Rating Rt Critic')]);
        if ($failure === 'prepare') {
            self::assertTrue($this->db->exec('DROP TABLE ui_presets'));
        } else {
            self::assertTrue($this->db->exec("CREATE TRIGGER refuse BEFORE UPDATE ON ui_presets BEGIN SELECT RAISE(ABORT, 'refused'); END"));
        }

        $result = @$this->apply();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($failure === 'prepare' ? 'no such table' : 'refused', $result->getMessage());
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return (new V199ReadableColumnLabels())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return array{key: string, label: string, format: string, pinned: bool} */
    private static function column(string $key, string $label): array
    {
        return ['key' => $key, 'label' => $label, 'format' => 'auto', 'pinned' => false];
    }

    /** @param array<mixed> $config */
    private function preset(int $id, string $kind, array $config): void
    {
        $statement = $this->db->prepare('INSERT INTO ui_presets (id, kind, name, config_json) VALUES (:id, :kind, :name, :config)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', 'Preset ' . $id, SQLITE3_TEXT);
        $statement->bindValue(':config', Cast::toString(Json::encodeValue($config)), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    /** @return array<mixed> */
    private function config(int $id): array
    {
        return Json::decodeArrayOrEmpty(Cast::toString($this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . $id)));
    }

    private function bytes(): string
    {
        return Cast::toString($this->db->querySingle("SELECT group_concat(id || ':' || config_json, char(10)) FROM ui_presets WHERE id >= 50"));
    }
}
