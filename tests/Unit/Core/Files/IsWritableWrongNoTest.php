<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\AppDataRoot;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\BootError;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogPaths;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Extraction\ExtractionPlacementService;
use App\Web\Services\ImportPlanBuilder;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins that each check of whether the app may write a folder trusts a write over
 * `is_writable()`, which answers no for a folder on a Windows SMB share that takes writes.
 *
 * Each case runs in a process of its own, where `is_writable()` answers no in the app's namespaces.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IsWritableWrongNoTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Files/IsWritableSaysNo.php';
        $this->folder = $this->createTemporaryDirectory('wrong-no');
        self::assertFalse(\App\Tasks\Extraction\is_writable($this->folder), 'the arrange step answers as the share does');
    }

    /** A boot error lands in a log folder on a share. */
    public function testABootErrorIsWrittenToTheLogFolder(): void
    {
        $logDir = $this->folder . '/logs';
        mkdir($logDir);
        file_put_contents($this->folder . '/config.json', (string) json_encode(['global_config' => ['log_dir' => $logDir]]));
        putenv(AppDataRoot::ENV_VAR . '=' . $this->folder . '/data');
        AppDataRoot::resetForTests();
        BootError::setConfigPath($this->folder . '/config.json');
        BootError::setStderrSink(static function (string $text): void {});

        BootError::capture(new \RuntimeException('Boot error on a share'), 'share-script');

        self::assertStringContainsString('Boot error on a share', (string) @file_get_contents(LogPaths::mainLogFile($logDir)));
    }

    /** A database folder on a share raises no warning that it cannot be written. */
    public function testADatabaseFolderOnAShareRaisesNoWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $files = DIRECTORY_SEPARATOR === '\\' ? $this->folder . '/app.db' : $this->folder . '/new.db';
        if (DIRECTORY_SEPARATOR === '\\') {
            // On Windows the files are asked as the folder is. Elsewhere the kernel answers for them.
            foreach (['', '-wal', '-shm'] as $suffix) {
                file_put_contents($files . $suffix, 'bytes');
            }
        }

        self::assertTrue((new SqliteConnectionFactory())->probeWritable($files, $logger));
    }

    /** An extraction may write into a folder outside every library on a share. */
    public function testAnExtractionFolderOnAShareIsWritable(): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $handler = self::createStub(ResultHandler::class);
        $policy = self::createStub(WritePolicy::class);
        $policy->method('verdictFor')->willReturn(WriteVerdict::allowed());
        $service = new ExtractionPlacementService(new LibraryPathGuard($repository, self::createStub(LoggerInterface::class), $handler), $policy, $handler);

        $checked = $service->checkWritable($this->folder);

        self::assertTrue($checked->isSuccess(), $checked->getMessage());
    }

    /**
     * A tool in a folder the app's account can write is refused, though is_writable() says no, as
     * a share can that answers from permissions its server does not apply. POSIX only, because on
     * Windows the account counts as writing everything and this question is never asked.
     */
    public function testAToolInAFolderTheAccountWritesIsRefused(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Windows never asks whether the account can change the tool.');
        }
        file_put_contents($this->folder . '/ffmpeg', '#!/bin/sh');
        $trust = new \App\Core\Process\ToolPathTrust([], false);

        self::assertNotNull($trust->refusal(\App\Core\Process\ExternalTool::Ffmpeg, $this->folder . '/ffmpeg', $this->folder . '/ffmpeg'));
    }

    /** Sessions may live in a runtime folder on a share. */
    public function testASessionFolderOnAShareIsUsed(): void
    {
        $kernel = (new \ReflectionClass(\App\Web\WebKernel::class))->newInstanceWithoutConstructor();

        self::assertTrue((new \ReflectionMethod($kernel, 'ensureWritableDirectory'))->invoke($kernel, $this->folder . '/sessions'));
    }

    /** An import that moves files may take them from a folder on a share. */
    public function testAnImportMayMoveFilesOutOfAFolderOnAShare(): void
    {
        $handler = self::createStub(ResultHandler::class);
        $builder = new ImportPlanBuilder(
            new LibraryPathGuard(self::createStub(LibraryRepository::class), self::createStub(LoggerInterface::class), $handler),
            self::createStub(\App\Config\Config::class),
            self::createStub(LoggerInterface::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );

        self::assertTrue((new \ReflectionMethod($builder, 'canWriteIn'))->invoke($builder, $this->folder));
    }
}
