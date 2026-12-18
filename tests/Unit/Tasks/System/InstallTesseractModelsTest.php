<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppDataRoot;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tools\Provisioning\ArchiveExtractor;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModelInstaller;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use App\Tools\Provisioning\ToolDownload;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolDownloader;
use App\Tools\Provisioning\ToolInstaller;
use App\Tools\Provisioning\ToolInventory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/**
 * The Tesseract button and the Other Subtitle Languages button run Install External Tools with the
 * name of their model set, which installs on every system, Linux included, because Tabularr downloads
 * the models itself, while the media tools install on Windows alone.
 */
#[AllowMockObjectsWithoutExpectations]
final class InstallTesseractModelsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->createTemporaryDirectory('install-tesseract-models'));
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testEachModelSetIsAcceptedOnLinux(): void
    {
        $task = $this->task();

        self::assertTrue($task->validate($this->context('tesseract'))->isSuccess());
        self::assertTrue($task->validate($this->context('tesseract-languages'))->isSuccess());
        self::assertFalse($task->validate($this->context('ffmpeg'))->isSuccess(), 'FFmpeg still installs on Windows alone.');
    }

    public function testTheTesseractButtonInstallsTheEnglishModel(): void
    {
        $result = $this->task()->execute($this->context('tesseract'), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('Tool install completed: installed the English model of Tesseract 4.1.0.', $result->getMessage());
        self::assertSame('english', file_get_contents(OcrModels::directory() . '/eng.traineddata'));
        self::assertFileDoesNotExist(OcrModels::directory() . '/spa.traineddata');
    }

    public function testTheOtherLanguagesButtonInstallsTheirModelsAndASecondRunHasNothingToDo(): void
    {
        $task = $this->task();
        $first = $task->execute($this->context('tesseract-languages'), self::createStub(TaskProgressReporter::class));
        self::assertTrue($first->isSuccess(), $first->getMessage());

        $again = $task->execute($this->context('tesseract-languages'), self::createStub(TaskProgressReporter::class));

        self::assertSame('spanish', file_get_contents(OcrModels::directory() . '/spa.traineddata'));
        self::assertSame('Tool install completed: the Tesseract models of other subtitle languages already up to date.', $again->getMessage());
    }

    private function task(): InstallExternalToolsSystemTask
    {
        $catalog = new OcrModelCatalog([
            'eng' => ['English', hash('sha256', 'english'), 7, OcrModelSet::English],
            'spa' => ['Spanish', hash('sha256', 'spanish'), 7, OcrModelSet::OtherLanguages],
        ]);
        $downloader = new class implements ToolDownloader {
            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                file_put_contents($destinationPath, basename($download->url) === 'eng.traineddata' ? 'english' : 'spanish');

                return Result::success('Downloaded.');
            }
        };
        $tools = new ToolDownloadCatalog(\App\Core\Platform\HostPlatform::Linux, 'x86_64');

        return new InstallExternalToolsSystemTask(
            new ToolInstaller($downloader, self::createStub(ArchiveExtractor::class), new ResultHandler(new SpyLogger())),
            $tools,
            new ToolInventory($tools, ToolAvailabilityFactory::configured(), new ResultHandler(new SpyLogger())),
            self::createStub(VersionedCache::class),
            new ByteFormatter(),
            new SpyLogger(),
            new ResultHandler(new SpyLogger()),
            new TaskDeadline(new SettableMonotonicClock()),
            new OcrModelInstaller($downloader, $catalog, new OcrModels($catalog)),
        );
    }

    private function context(string $package): TaskExecutionContext
    {
        return new TaskExecutionContext(1, TaskKeys::of(InstallExternalToolsSystemTask::class), ['package' => $package], [], null);
    }
}
