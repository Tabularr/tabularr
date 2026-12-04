<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaTreeService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MediaTreeServiceTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use CreatesTemporaryDirectories;

    private string $tmpDir;
    private MediaTreeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = $this->createTemporaryDirectory('mts');

        $this->service = new MediaTreeService(
            self::createStub(MediaTableService::class),
            self::createStub(LibraryRepository::class),
            self::createStub(TitlePathResolver::class),
            $this->webSettings(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function testPlaceholderRowsListFoldersBeforeFiles(): void
    {
        mkdir($this->tmpDir . '/zeta');
        file_put_contents($this->tmpDir . '/alpha.mkv', 'x');
        file_put_contents($this->tmpDir . '/beta.txt', 'yy');

        $rows = $this->service->buildPlaceholderTreeRows($this->tmpDir, 3);

        self::assertCount(3, $rows);
        // Folder sorts first regardless of alphabetical order vs files.
        self::assertSame('folder', $rows[0]['type']);
        self::assertSame('zeta', $rows[0]['item_name']);
        // Files follow, alphabetically.
        self::assertSame('file', $rows[1]['type']);
        self::assertSame('alpha.mkv', $rows[1]['item_name']);
        self::assertSame('mkv', $rows[1]['file_extension']);
        self::assertSame(3, $rows[1]['depth']);
        self::assertTrue($rows[1]['is_placeholder']);
        self::assertSame(0, $rows[1]['id']);
    }

    public function testPlaceholderRowsEmptyForMissingDirectory(): void
    {
        self::assertSame([], $this->service->buildPlaceholderTreeRows($this->tmpDir . '/nope', 2));
        self::assertSame([], $this->service->buildPlaceholderTreeRows('', 2));
    }
}
