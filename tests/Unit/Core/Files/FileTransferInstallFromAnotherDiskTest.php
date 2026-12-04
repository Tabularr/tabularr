<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MonotonicClock;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An output made in a Temp Directory on another disk replaces a file of the same name. It is
 * copied beside the original first, so the library holds the original for the whole copy and
 * is without a file only for the two renames of the swap.
 */
final class FileTransferInstallFromAnotherDiskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    private string $original;

    private string $output;

    private string $trash;

    /** @var list<bool> Whether the library held the original at each chunk any copy wrote. */
    private array $heldDuringCopies = [];

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('install-other-disk');
        foreach (['library', 'trash', 'temp', 'temp/.tmp'] as $folder) {
            mkdir($this->root . '/' . $folder);
        }
        $this->original = $this->root . '/library/Episode.mkv';
        $this->output = $this->root . '/temp/.tmp/Episode.a1b2c3d4.mkv';
        $this->trash = $this->root . '/trash/Episode.mkv';
        file_put_contents($this->original, 'ORIGINAL');
        file_put_contents($this->output, 'PROCESSED');
    }

    public function testTheOriginalStaysInTheLibraryWhileTheOutputIsCopied(): void
    {
        $result = $this->transfer()->installNewVersion($this->original, $this->output, $this->trash, $this->original);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotSame([], $this->heldDuringCopies);
        self::assertNotContains(false, $this->heldDuringCopies);
        self::assertSame(
            ['PROCESSED', 'ORIGINAL', false, false],
            [file_get_contents($this->original), file_get_contents($this->trash), file_exists($this->output), is_dir($this->root . '/library/.tmp')],
        );
    }

    public function testACopyThatFailsLeavesTheOriginalUntouched(): void
    {
        $result = $this->transfer(failCopies: true)->installNewVersion($this->original, $this->output, $this->trash, $this->original);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The original is untouched.', $result->getMessage());
        self::assertSame(['ORIGINAL', false, false], [file_get_contents($this->original), file_exists($this->trash), file_exists($this->output)]);
        self::assertSame([], glob($this->root . '/library/.tmp/*') ?: []);
    }

    public function testAKeptOutputStaysAtItsTempPathWhenTheCopyFails(): void
    {
        $result = $this->transfer(failCopies: true)->installNewVersion($this->original, $this->output, $this->trash, $this->original, keepOutput: true);

        self::assertTrue($result->isFailure());
        self::assertSame(['ORIGINAL', 'PROCESSED'], [file_get_contents($this->original), file_get_contents($this->output)]);
    }

    private function transfer(bool $failCopies = false): FileTransfer
    {
        $device = new class ($this->root) extends DeviceIdentity {
            /** @noinspection PhpMissingParentConstructorInspection The answer is the folder each path is in. */
            public function __construct(private readonly string $root) {}

            #[Override]
            public function sameDevice(string $sourcePath, string $destinationDirectory): bool
            {
                return $this->disk(dirname($sourcePath)) === $this->disk($destinationDirectory);
            }

            /** The library and the trash share a disk, and the Temp Directory has its own. */
            private function disk(string $path): string
            {
                $below = substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', $this->root)) + 1);

                return str_starts_with($below, 'temp') ? 'temp' : 'library';
            }
        };
        /** @param resource $handle */
        $writer = function ($handle, string $chunk) use ($failCopies): int|false {
            $this->heldDuringCopies[] = is_file($this->original);

            return $failCopies || !is_resource($handle) ? false : fwrite($handle, $chunk);
        };

        return new FileTransfer(
            $device,
            self::createStub(MonotonicClock::class),
            self::createStub(LoggerInterface::class),
            self::createStub(Config::class),
            new FakeTempFileRegistry(),
            FixedWritePolicy::readAndWrite(),
            FileTransferFactory::inheritedPermissions(),
            new DirectoryMaker(),
            $writer,
            static function (int $seconds): void {},
        );
    }
}
