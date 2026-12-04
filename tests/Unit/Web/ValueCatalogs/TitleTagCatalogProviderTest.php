<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\TitleTags\TitleTagRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\TitleTagCatalogProvider;
use PHPUnit\Framework\TestCase;

final class TitleTagCatalogProviderTest extends TestCase
{
    private SqliteConnection $db;
    private TitleTagCatalogProvider $provider;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, tag_key TEXT, label TEXT, label_normalized TEXT, is_archived INTEGER NOT NULL DEFAULT 0, sort_order INTEGER NOT NULL DEFAULT 0)');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $this->provider = new TitleTagCatalogProvider(
            new TitleTagRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            new ResultHandler($logger),
        );
    }

    public function testTheEntriesAreTheAssignableTagsValuedByTheirStableKeys(): void
    {
        $this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, sort_order) VALUES
            (1, 'tag-anime', 'Anime', 'anime', 0, 2),
            (2, 'tag-kids', 'Kids', 'kids', 0, 1),
            (3, 'tag-old', 'Old', 'old', 1, 0)");

        $entries = array_map(static fn(CatalogEntry $entry): array => [$entry->value, $entry->label], $this->provider->supplied());

        self::assertSame(ValueCatalog::TitleTag, $this->provider->catalog());
        self::assertSame([['tag-kids', 'Kids'], ['tag-anime', 'Anime']], $entries);
        self::assertNull($this->provider->library());
    }

    public function testAFailedReadOffersNothing(): void
    {
        $this->db->exec('DROP TABLE tags');

        self::assertSame([], $this->provider->supplied());
    }
}
