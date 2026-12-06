<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SupportExport;

use App\Backup\SupportExport\SupportExportFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Settings, Logs lists the finished files of the two support exports with a Download button
 * each, and the download serves only a file the list names, so a request reaches nothing else
 * in the support folder and nothing outside it.
 */
final class SupportExportFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->createTemporaryDirectory('support-export-files');
        foreach ([
            'support-export_0.1.0_20261205_101500.db.gz' => 'library',
            'support-export_0.1.0_20261205_101500_runtime.db.gz' => 'tasks',
            'support-export_0.1.0_20261205_111500.db.1a2b3c4d.tmp' => 'a copy being written',
            'support-logs_0.1.0_20261205_101700.log.gz' => 'logs',
            'support-logs_0.1.0_20261205_111700.log.5e6f7a8b.tmp' => 'an archive being written',
            'notes.txt' => 'someone else\'s file',
        ] as $name => $contents) {
            file_put_contents($this->folder . '/' . $name, $contents);
        }
    }

    public function testTheDatabaseExportListsTheLibraryFileBeforeTheTaskLogs(): void
    {
        $files = (new SupportExportFiles($this->folder))->database();

        self::assertSame(
            [
                ['name' => 'support-export_0.1.0_20261205_101500.db.gz', 'button' => 'Download Library', 'size_bytes' => 7],
                ['name' => 'support-export_0.1.0_20261205_101500_runtime.db.gz', 'button' => 'Download Task Logs and Events', 'size_bytes' => 5],
            ],
            $files,
        );
    }

    public function testTheLogExportListsItsArchiveAndNoWorkingFile(): void
    {
        self::assertSame(
            [['name' => 'support-logs_0.1.0_20261205_101700.log.gz', 'button' => 'Download Logs', 'size_bytes' => 4]],
            (new SupportExportFiles($this->folder))->logs(),
        );
    }

    public function testOnlyAListedFileHasADownloadPath(): void
    {
        $files = new SupportExportFiles($this->folder);

        self::assertSame($this->folder . '/support-logs_0.1.0_20261205_101700.log.gz', $files->downloadPath('support-logs_0.1.0_20261205_101700.log.gz'));
        self::assertSame($this->folder . '/support-export_0.1.0_20261205_101500_runtime.db.gz', $files->downloadPath('support-export_0.1.0_20261205_101500_runtime.db.gz'));
        foreach ([
            'support-export_0.1.0_20261205_111500.db.1a2b3c4d.tmp',
            'notes.txt',
            '../support/support-logs_0.1.0_20261205_101700.log.gz',
            'support-logs_0.1.0_20261205_101700.log.gz/..',
            '',
            'support-logs_0.1.0_20261299_000000.log.gz',
        ] as $name) {
            self::assertNull($files->downloadPath($name), $name);
        }
    }

    public function testAFolderThatIsNotThereListsNothing(): void
    {
        $files = new SupportExportFiles($this->folder . '/missing');

        self::assertSame([], $files->database());
        self::assertSame([], $files->logs());
        self::assertNull($files->downloadPath('support-logs_0.1.0_20261205_101700.log.gz'));
    }
}
