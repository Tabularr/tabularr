<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PresetBrowser;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TagSets\TagSetRule;
use App\Web\PresetBrowser\LibraryDrawTurn;
use App\Web\PresetBrowser\LibraryTagSetPreview;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableTitleTagRuleMatcher;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds that a tag set drawn on the person's library counts the titles Auto Tagging judges, which
 * leaves out a work folder's, and names its examples from every title a rule tags.
 */
final class LibraryTagSetPreviewTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ProvidesDefaultExtensionGroups;

    /** More titles than the 900 the examples were once chosen among. */
    private const int TITLES = 1_000;

    private SqliteConnection $db;

    private LibraryTagSetPreview $preview;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $lookups = self::createStub(MediaManagerLookupRepository::class);
        $lookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([]));
        $runners = new SqliteRunnerFactory();
        $matcher = new MediaTableTitleTagRuleMatcher(
            $main,
            $logger,
            $runners,
            new MediaTableQueryBuilder(new FilterConditionBuilder()),
            new MediaFilterRuleResolver($lookups, $logger, $this->extensionGroups(), new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers())),
            FixedLibraryRegistry::of([new Library('work', 'work', '', [new LibraryPath('/work', 'unknown', 1, null, false)], LibraryKind::WorkFolder)]),
        );
        $this->preview = new LibraryTagSetPreview($matcher, $main, $runners, $logger, new LibraryDrawTurn($this->createTemporaryDirectory('tag-set-draw') . '/library-draw.lock'));
        self::assertTrue($this->db->exec('BEGIN'));
        for ($id = 1; $id <= self::TITLES; $id++) {
            $this->seedTitle($id, sprintf('Title %04d', $id), '/media/title-' . $id);
        }
        // The title first by name has an id past the first 900 a rule tags.
        $this->seedTitle(self::TITLES + 1, 'Aardvark', '/media/aardvark');
        $this->seedTitle(self::TITLES + 2, 'Abacus in Staging', '/work/abacus');
        $this->seedTitle(self::TITLES + 3, 'Another in Staging', '/work/another');
        self::assertTrue($this->db->exec('COMMIT'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private function seedTitle(int $id, string $name, string $folder): void
    {
        $now = '2026-11-27 00:00:00';
        $statement = $this->db->prepare('INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (:id, :title, :path, \'movie\', :now, :now)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':title', $name, SQLITE3_TEXT);
        $statement->bindValue(':path', $folder, SQLITE3_TEXT);
        $statement->bindValue(':now', $now, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        self::assertTrue($this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, {$id}, '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$id}, {$id}, '{$folder}/film.mkv', 'film.mkv', 'mkv', 1, 1, '{$now}')",
        ));
    }

    private static function mkvSet(): TagSet
    {
        return new TagSet('Containers', [], [], [new TagSetRule('Matroska', '', [], 'add_remove', 'any_file', [
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'enabled' => true],
        ])]);
    }

    public function testTheTotalLeavesOutAWorkFoldersTitles(): void
    {
        $drawn = $this->preview->draw(self::mkvSet());

        self::assertTrue($drawn->isSuccess(), $drawn->getMessage());
        self::assertSame(self::TITLES + 1, $drawn->getValue()['rules'][0]['found']);
        self::assertSame(self::TITLES + 1, $drawn->getValue()['total'], 'The total counts the titles of a work folder, which the Media Table hides.');
    }

    public function testTheExamplesComeFromEveryTitleARuleTags(): void
    {
        $drawn = $this->preview->draw(self::mkvSet());

        self::assertTrue($drawn->isSuccess(), $drawn->getMessage());
        self::assertSame(['Aardvark', 'Title 0001', 'Title 0002', 'Title 0003', 'Title 0004'], $drawn->getValue()['rules'][0]['titles'], 'The examples were chosen among the first titles alone.');
    }
}
