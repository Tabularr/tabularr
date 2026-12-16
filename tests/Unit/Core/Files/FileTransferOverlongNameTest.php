<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FittedFileName;
use App\Core\Files\MountTable;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\TransferOptions;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every operation that creates a name refuses one past 255 bytes before the filesystem sees
 * it, and leaves its source where it was. The install swap's refusal is in
 * {@see FileTransferInstallNewVersionTest}, the one test the installer rule lets call it.
 */
final class FileTransferOverlongNameTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private string $source;
    private string $overlong;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('overlong-name');
        $this->source = $this->root . '/source.mkv';
        file_put_contents($this->source, 'video');
        $this->overlong = $this->root . '/' . str_repeat('a', FittedFileName::MAX_LENGTH - 3) . '.mkv';
    }

    public function testMoveRefusesAndKeepsTheSource(): void
    {
        $this->assertRefused(FileTransferFactory::sameDevice()->move($this->source, $this->overlong, TransferOptions::labeled('install')), 'install');
    }

    public function testCopyRefuses(): void
    {
        $this->assertRefused(FileTransferFactory::sameDevice()->copy($this->source, $this->overlong, TransferOptions::labeled('backup')), 'backup');
    }

    public function testRenameRefuses(): void
    {
        $this->assertRefused(FileTransferFactory::sameDevice()->rename($this->source, $this->overlong), 'rename');
    }

    public function testMoveLinkRefusesBeforeItLooksAtTheLink(): void
    {
        $this->assertRefused(FileTransferFactory::sameDevice()->moveLink($this->source, $this->overlong), 'move-link');
    }

    public function testWriteFileRefuses(): void
    {
        $this->assertRefused(FileTransferFactory::sameDevice()->writeFile($this->overlong, 'subtitle', TransferOptions::labeled('write')), 'write');
    }

    public function testCreateDirectoryRefusesAnOverlongFolderAndCreatesNoneAboveIt(): void
    {
        $result = FileTransferFactory::sameDevice()->createDirectory($this->root . '/Show/' . str_repeat('b', 256) . '/Season 01');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('past the 255 a file name can hold', $result->getMessage());
        self::assertDirectoryDoesNotExist($this->root . '/Show');
    }

    public function testANameOfExactly255BytesIsWritten(): void
    {
        $atLimit = $this->root . '/' . str_repeat('a', FittedFileName::MAX_LENGTH - 4) . '.mkv';

        $result = FileTransferFactory::sameDevice()->move($this->source, $atLimit, TransferOptions::labeled('install'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($atLimit);
    }

    /**
     * A Windows host refuses a name past 255 bytes on a network drive before anything is
     * written, because the Linux server behind the share holds 255 bytes, though NTFS would hold
     * the 130 units of this name. The lookup reports this test's own folder as a network drive,
     * so nothing reaches the network.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testOnWindowsANameOnANetworkDrivePast255BytesIsRefused(): void
    {
        $transfer = FileTransferFactory::sameDeviceWithShares(new NetworkShareLookup(new MountTable(), HostPlatform::Windows, static fn(string $root): int => 4));
        $name = str_repeat('é', 126) . '.mkv';

        $result = $transfer->move($this->source, $this->root . '/' . $name, TransferOptions::labeled('install'));

        self::assertTrue($result->isFailure());
        self::assertSame('install: the name ' . $name . ' is 256 bytes, past the 255 a file name can hold, so nothing was written to ' . \App\Core\Utils\PathNormalizer::forDisplay($this->root) . '.', $result->getMessage());
        self::assertFileExists($this->source);
        self::assertFileDoesNotExist($this->root . '/' . $name);
    }

    /** @param Result<mixed> $result */
    private function assertRefused(Result $result, string $label): void
    {
        self::assertTrue($result->isFailure());
        self::assertSame(
            sprintf('%s: the name %s is ' . FittedFileName::measure(256, new NetworkShareLookup()->nameLengthUnit($this->root)) . ', past the 255 a file name can hold, so nothing was written to %s.', $label, basename($this->overlong), \App\Core\Utils\PathNormalizer::forDisplay($this->root)),
            $result->getMessage(),
        );
        self::assertFileExists($this->source);
        self::assertFileDoesNotExist($this->overlong);
    }
}
