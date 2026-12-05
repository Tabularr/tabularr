<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R100ShortenLongPathsHandle;
use App\Core\Database\Migration\Steps\V301ShortenLongPaths;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\Models\TaskDefinition;
use PHPUnit\Framework\TestCase;

/** An event takes the new handle of Shorten Long Paths for Windows, and its message stays as it was written. */
final class R100ShortenLongPathsHandleTest extends TestCase
{
    public function testEventsTakeTheRenamedHandleAndKeepTheirMessages(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.events (id INTEGER PRIMARY KEY, source_tag TEXT, message TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.events VALUES
            (1, 'shorten-long-filenames', 'The path is too long.'), (2, 'shorten-long-filenames-x', 'b'), (3, 'library-scan', 'c')"));
        $step = new R100ShortenLongPathsHandle();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(100, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'shorten-long-paths-for-windows:The path is too long.|shorten-long-filenames-x:b|library-scan:c',
            $main->querySingle("SELECT group_concat(source_tag || ':' || message, '|') FROM (SELECT * FROM runtime.events ORDER BY id)"),
        );
        $main->close();
    }

    /** The handles are the ones the task's labels before and after schema step 301 give. */
    public function testTheHandlesFollowTheLabels(): void
    {
        foreach (V301ShortenLongPaths::LABELS as [$old, $new]) {
            self::assertSame(TaskDefinition::handleOf($new), R100ShortenLongPathsHandle::HANDLES[TaskDefinition::handleOf($old)] ?? null, $old);
        }
        self::assertCount(count(V301ShortenLongPaths::LABELS), R100ShortenLongPathsHandle::HANDLES);
    }
}
