<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Core\Database\SharedStrings;
use App\Core\Utils\RowCast;
use App\Tasks\Housekeeping\SharedStringSweeper;
use Tests\Support\LibraryMutationDatabaseTest;

/** The maintenance step deletes the overviews and encoder settings no row references any more. */
final class SharedStringSweeperTest extends LibraryMutationDatabaseTest
{
    public function testAStringLeftBehindByARewrittenRowIsDeleted(): void
    {
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec('INSERT INTO shared_strings (id, kind, hash, value) VALUES
            (1, ' . SharedStrings::KIND_OVERVIEW . ", 0, 'The old overview.'),
            (2, " . SharedStrings::KIND_OVERVIEW . ", 0, 'The new overview.')");
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, summary_id, created_at, updated_at)
            VALUES (1, 1, 1, 'sonarr', 2, '2026-11-14', '2026-11-14')");

        $sweeper = new SharedStringSweeper($this->main, $this->factory, $this->logger);
        $swept = $sweeper->run();

        self::assertTrue($swept->isSuccess(), $swept->getMessage());
        self::assertSame(1, $swept->getValue());
        self::assertSame(['The new overview.'], array_map(
            static fn(array $row): string => RowCast::string($row['value'] ?? null),
            $this->rows('SELECT value FROM shared_strings'),
        ));
        self::assertSame(0, $sweeper->run()->getValue());
    }
}
