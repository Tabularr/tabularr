<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Changes;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\OwnWrites;
use App\Core\Database\Changes\SharedCountRefresher;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Utils\ResultHandler;
use Tests\Support\Database\KeptSharedCounts;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Changes/OwnWrites.php
 *
 * A request that wrote a table a change count covers has the shared counts counted again before
 * it ends, so the next page shows what a person decided, and a request that wrote nothing, or
 * only a table no count covers, counts nothing again.
 */
final class OwnWritesTest extends LibraryMutationDatabaseTest
{
    private int $asked = 0;

    public function testAWriteToACountedTableCountsTheSharedCountsAgain(): void
    {
        $writes = $this->writes();
        $before = $writes->mark();
        self::assertNotNull($before);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");

        self::assertTrue($writes->settle($before));
        self::assertSame(1, $this->asked);
    }

    public function testNoWriteAndAWriteNoCountCoversCountNothingAgain(): void
    {
        $writes = $this->writes();
        self::assertFalse($writes->settle($writes->mark()), 'No write.');

        $before = $writes->mark();
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('x', 'y')");
        self::assertFalse($writes->settle($before), 'A write to a table no count covers.');
        self::assertFalse($writes->settle(null), 'Marks that could not be read.');
        self::assertSame(0, $this->asked);
    }

    private function writes(): OwnWrites
    {
        $source = new class (function (): void {
            $this->asked++;
        }) implements SharedCountSource {
            public function __construct(private readonly \Closure $asked) {}

            public function refreshSharedCounts(): void
            {
                ($this->asked)();
            }
        };

        return new OwnWrites(
            new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger)),
            new SharedCountRefresher(new KeptSharedCounts(), [$source]),
        );
    }
}
