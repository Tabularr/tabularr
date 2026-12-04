<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\DatabaseOpenedRecord;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record that tells a lost database from one a data root never had.
 */
final class DatabaseOpenedRecordTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testANewDataRootHasNoRecord(): void
    {
        $record = DatabaseOpenedRecord::in($this->createTemporaryDirectory('opened-record') . '/runtime');

        self::assertFalse($record->exists());
        self::assertSame('', $record->databasePath());
    }

    public function testTheRecordNamesTheLastPathItSaw(): void
    {
        $runtimeDir = $this->createTemporaryDirectory('opened-record') . '/runtime';
        $record = DatabaseOpenedRecord::in($runtimeDir);

        $record->record('/data/databases/tabularr.db');
        $record->record('/mnt/share/tabularr.db');

        self::assertTrue($record->exists());
        self::assertSame('/mnt/share/tabularr.db', DatabaseOpenedRecord::in($runtimeDir)->databasePath());
    }
}
