<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Backup\LibraryList\LibraryListExport;
use App\Backup\LibraryList\LibraryListTrigger;
use App\Core\Utils\ByteFormatter;
use App\Tasks\System\LibraryListExportSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;

/** Export Library List names where it wrote the list, and its bar counts the titles listed. */
final class LibraryListExportSystemTaskTest extends TestCase
{
    public function testTheLineNamesTheListAndTheBarCountsTheTitles(): void
    {
        $export = new LibraryListExport('2026-12-17', '/data/exports/2026-12-17', 0, '2026-12-17', false, LibraryListTrigger::Manual, 120, 2400, 4096, []);
        $outcome = LibraryListExportSystemTask::outcome($export, new ByteFormatter());

        self::assertStringEndsWith('120 titles listed.', $outcome->terminalMessage());
        self::assertStringContainsString('2,400 files', $outcome->message);
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);
    }
}
