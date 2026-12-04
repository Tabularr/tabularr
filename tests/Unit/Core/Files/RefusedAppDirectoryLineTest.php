<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRecord;
use App\Core\Files\RefusedAppDirectoryLine;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeResult;
use App\Core\Files\WriteProbeStatus;
use App\Core\Lifecycle\InstallShape;
use PHPUnit\Framework\TestCase;

/**
 * The Events line for an app folder the boot probe could not write.
 *
 * Every worker and CLI run boots, so the cases that matter most are the ones that stay quiet:
 * a verdict the last boot already recorded, and a folder that is writable.
 */
final class RefusedAppDirectoryLineTest extends TestCase
{
    private const string TRASH = 'C:/Users/owner/Trash';

    public function testANewRefusalOnTheServiceNamesTheFolderAndSetup(): void
    {
        $line = RefusedAppDirectoryLine::for(
            null,
            self::TRASH,
            WriteProbeResult::notWritable(DirectoryWriteProbe::REFUSED_DETAIL, 3),
            InstallShape::Service,
        );

        self::assertSame(
            'Tabularr cannot write to its folder C:/Users/owner/Trash: Windows does not let Tabularr open this'
            . ' folder or a folder above it. The Windows service runs under its own Windows account, and this'
            . ' folder does not let that account in. Run Setup again and choose Reinstall (repair), which gives the service\'s account access'
            . ' to every local folder the settings name.',
            $line,
        );
    }

    public function testARefusedDeleteOnTheServiceSaysTheAccountCannotDeleteFiles(): void
    {
        $line = (string) RefusedAppDirectoryLine::for(
            null,
            self::TRASH,
            WriteProbeResult::notWritable(DirectoryWriteProbe::UNDELETABLE_DETAIL, 3, tookFile: true),
            InstallShape::Service,
        );

        self::assertStringContainsString('and this folder does not let that account delete files.', $line);
        self::assertStringNotContainsString('let that account in', $line);
    }

    public function testOffTheServiceTheLineCarriesNoSetupAdvice(): void
    {
        self::assertSame(
            'Tabularr cannot write to its folder /srv/trash: Permission denied.',
            RefusedAppDirectoryLine::for(null, '/srv/trash', WriteProbeResult::notWritable('Permission denied', 3), null),
        );
    }

    /** The same verdict as the last boot recorded is not news, and a changed reason is. */
    public function testOnlyAChangedVerdictIsLogged(): void
    {
        $probe = WriteProbeResult::notWritable('Permission denied', 3);

        self::assertNull(RefusedAppDirectoryLine::for($this->record(WriteProbeStatus::NotWritable, 'Permission denied'), self::TRASH, $probe, InstallShape::Service));
        self::assertNotNull(RefusedAppDirectoryLine::for($this->record(WriteProbeStatus::NotWritable, 'Disk full'), self::TRASH, $probe, InstallShape::Service));
        self::assertNotNull(RefusedAppDirectoryLine::for($this->record(WriteProbeStatus::Writable, ''), self::TRASH, $probe, InstallShape::Service));
    }

    public function testAWritableOrMissingFolderIsNotThisLine(): void
    {
        self::assertNull(RefusedAppDirectoryLine::for(null, self::TRASH, WriteProbeResult::writable(1), InstallShape::Service));
        self::assertNull(RefusedAppDirectoryLine::for(null, self::TRASH, WriteProbeResult::missing('The directory does not exist.', 1), InstallShape::Service));
    }

    private function record(WriteProbeStatus $status, string $detail): DirectoryWriteProbeRecord
    {
        return new DirectoryWriteProbeRecord(self::TRASH, WriteProbeKind::App, $status, $detail, '2026-11-20 03:00:00', 'web');
    }
}
