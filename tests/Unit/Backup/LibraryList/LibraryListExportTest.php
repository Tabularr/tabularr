<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\LibraryList;

use App\Backup\LibraryList\LibraryListExport;
use App\Backup\LibraryList\LibraryListTrigger;
use PHPUnit\Framework\TestCase;

/** An export's manifest reads back as the export, and a manifest naming a path is not trusted. */
final class LibraryListExportTest extends TestCase
{
    public function testTheManifestReadsBackAsTheSameExport(): void
    {
        $export = new LibraryListExport(
            'library-list-20261115-120000',
            '/lists/library-list-20261115-120000',
            1794772800,
            '2026-09-15',
            true,
            LibraryListTrigger::Backup,
            12,
            340,
            5678,
            ['tabularr-titles-2026-09-15.csv', 'tabularr-files-2026-09-15.csv.gz', 'radarr-list.json'],
        );

        $manifest = $export->toManifest();
        self::assertSame('removed', $manifest['files_listed']);
        self::assertSame('backup', $manifest['trigger']);

        self::assertEquals($export, LibraryListExport::fromManifest($export->folderName, $export->path, $manifest));
    }

    public function testAnotherFormatOrAnUnknownTriggerIsNotRead(): void
    {
        $manifest = $this->manifest();

        self::assertNull(LibraryListExport::fromManifest('f', '/f', ['format' => 2] + $manifest));
        self::assertNull(LibraryListExport::fromManifest('f', '/f', ['trigger' => 'cron'] + $manifest));
        self::assertNull(LibraryListExport::fromManifest('f', '/f', ['written_at' => 'never'] + $manifest));
    }

    public function testAFileNameWithAPathOrTheManifestItselfIsDropped(): void
    {
        $manifest = ['file_names' => ['ok.csv', '../config.json', 'sub/x.csv', '', 'export.json', 7]] + $this->manifest();

        $export = LibraryListExport::fromManifest('f', '/f', $manifest);

        self::assertNotNull($export);
        self::assertSame(['ok.csv', '7'], $export->fileNames);
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return [
            'format' => 1,
            'written_at' => '2026-11-15T20:00:00+00:00',
            'for_date' => '2026-11-15',
            'files_listed' => 'every',
            'trigger' => 'manual',
            'titles' => 1,
            'files' => 1,
            'size_bytes' => 1,
            'file_names' => [],
        ];
    }
}
