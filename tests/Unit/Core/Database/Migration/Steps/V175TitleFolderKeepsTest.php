<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V175TitleFolderKeeps;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** V175 creates `title_folder_keeps`, and applying it twice keeps its rows. */
final class V175TitleFolderKeepsTest extends TestCase
{
    public function testItTargetsOneHundredSeventyFive(): void
    {
        self::assertSame(175, (new V175TitleFolderKeeps())->targetVersion());
    }

    public function testTheTableIsCreatedOnce(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $step = new V175TitleFolderKeeps();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        $db->exec("INSERT INTO title_folder_keeps (media_title_id, folder_name, manager_id, kept_at) VALUES (1, 'Show', 'tvdb-5', '2026-11-13 10:00:00')");
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM title_folder_keeps'));
        $db->close();
    }
}
