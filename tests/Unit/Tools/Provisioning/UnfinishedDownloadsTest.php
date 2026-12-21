<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tools\Provisioning\ArchiveExtractor;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\ToolDownload;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolDownloader;
use App\Tools\Provisioning\ToolDownloadFile;
use App\Tools\Provisioning\ToolInstaller;
use App\Tools\Provisioning\ToolPackage;
use App\Tools\Provisioning\UnfinishedDownloads;
use App\Tools\Provisioning\UnfinishedDownloadsDuty;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An install that stopped leaves its files for the next one, which goes on with them, checks the
 * whole, and downloads nothing a second time that is whole already.
 */
#[CoversClass(UnfinishedDownloads::class)]
#[CoversClass(UnfinishedDownloadsDuty::class)]
#[CoversClass(ToolInstaller::class)]
final class UnfinishedDownloadsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string|false $originalDataDir = false;

    /** @var array<string, string> The upstream files, by their URL. */
    private array $upstream = [];

    /** @var list<array{string, int}> Each request: the URL and the bytes that were here. */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->originalDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->createTemporaryDirectory('unfinished-downloads'));
        AppDataRoot::resetForTests();
        $this->upstream = [
            'https://example.test/program.tar.gz' => str_repeat('program ', 100),
            'https://example.test/model.onnx'     => str_repeat('a model ', 200),
        ];
    }

    protected function tearDown(): void
    {
        putenv('TABULARR_DATA_DIR' . ($this->originalDataDir === false ? '' : '=' . $this->originalDataDir));
        AppDataRoot::resetForTests();
    }

    public function testTheNextInstallGoesOnAndDownloadsNoWholeFileAgain(): void
    {
        $package = $this->package();
        $stopped = $this->installer(cutAfter: ['https://example.test/model.onnx' => 500])->install($package);

        self::assertTrue($stopped->isFailure());
        self::assertDirectoryDoesNotExist(ManagedToolPaths::packageDir(ToolPackage::SpeechLanguageModel), 'A part is no installed tool.');
        self::assertSame(800 + 500, UnfinishedDownloads::bytesOf($package->files()), 'The page names what is here.');

        $this->requests = [];
        $figures = [];
        $installed = $this->installer()->install($package, static function (int $received, int $expected) use (&$figures): void {
            $figures[] = [$received, $expected];
        });

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        self::assertSame([['https://example.test/model.onnx', 500]], $this->requests, 'The whole archive is not asked for again.');
        self::assertSame([[800, 2400], [2400, 2400]], $figures, 'The progress starts where the download stopped.');
        self::assertStringEqualsFile(ManagedToolPaths::packageDir(ToolPackage::SpeechLanguageModel) . '/models/model.onnx', $this->upstream['https://example.test/model.onnx']);
        self::assertSame(0, UnfinishedDownloads::bytesOf($package->files()));
        self::assertSame([], $this->downloads(), 'An installed package leaves nothing.');
    }

    /** The bytes of the earlier try may be wrong, as after a power cut, so the file gets one whole try. */
    public function testAContinuedFileThatFailsItsCheckIsDownloadedOnceMoreFromTheStart(): void
    {
        $package = $this->package();
        $this->leave($package, str_repeat('x', 300));

        $installed = $this->installer()->install($package);

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        self::assertSame([
            ['https://example.test/program.tar.gz', 300],
            ['https://example.test/program.tar.gz', 0],
            ['https://example.test/model.onnx', 0],
        ], $this->requests);
    }

    public function testAFileThatFailsItsCheckFromTheStartFailsTheInstallAtOnce(): void
    {
        $package = $this->package();
        $this->upstream['https://example.test/program.tar.gz'] = str_repeat('changed ', 100);

        $failed = $this->installer()->install($package);

        self::assertTrue($failed->isFailure());
        self::assertStringContainsString('does not match its expected SHA-256', $failed->getMessage());
        self::assertCount(1, $this->requests);
        self::assertSame([], $this->downloads(), 'The next install does not go on with a file that is wrong.');
    }

    /** A stop between the last byte and the check, and a file that was damaged after its check. */
    public function testAWholeFileIsCheckedAgainBeforeItIsUsed(): void
    {
        $package = $this->package();
        $this->leave($package, $this->upstream['https://example.test/program.tar.gz']);
        self::assertTrue($this->installer(cutAfter: ['https://example.test/model.onnx' => 0])->install($package)->isFailure());
        self::assertSame([['https://example.test/model.onnx', 0]], $this->requests);

        $whole = ManagedToolPaths::downloadsRoot() . '/speech_language_model-' . $package->sha256 . '.tar.gz';
        self::assertFileExists($whole);
        file_put_contents($whole, str_repeat('damaged ', 100));
        $this->requests = [];

        self::assertTrue($this->installer()->install($package)->isSuccess());
        self::assertSame([['https://example.test/program.tar.gz', 0], ['https://example.test/model.onnx', 0]], $this->requests);
    }

    /** An install that cannot unpack or activate keeps its whole files for the next one. */
    public function testAnInstallThatFailsAfterTheDownloadKeepsItsFiles(): void
    {
        $package = $this->package();
        $unpacksNothing = $this->createStub(ArchiveExtractor::class);
        $unpacksNothing->method('extract')->willReturn(Result::commandFailure('bzip2 is missing.'));
        self::assertTrue($this->installer(extractor: $unpacksNothing)->install($package)->isFailure());

        $this->requests = [];
        self::assertTrue($this->installer()->install($package)->isSuccess());
        self::assertSame([], $this->requests);
    }

    public function testAnInstallDeletesThePartOfAnEarlierPin(): void
    {
        $package = $this->package();
        $this->leave($package, 'earlier', sha256: str_repeat('a', 64));
        $this->leave($package, 'of another package', package: ToolPackage::DoviTool);

        self::assertTrue($this->installer(cutAfter: ['https://example.test/program.tar.gz' => 8])->install($package)->isFailure());

        self::assertSame([
            'dovi_tool-' . $package->sha256 . '.part',
            'speech_language_model-' . $package->sha256 . '.part',
        ], $this->downloads());
    }

    /** A second install beside the first downloads for itself, so neither waits and neither spoils the other's file. */
    public function testAnInstallBesideAnotherLeavesItsPartsAlone(): void
    {
        $package = $this->package();
        $this->leave($package, 'program ');
        $other = UnfinishedDownloads::open('');

        self::assertTrue($this->installer()->install($package)->isSuccess());

        self::assertSame([['https://example.test/program.tar.gz', 0], ['https://example.test/model.onnx', 0]], $this->requests);
        self::assertSame(['speech_language_model-' . $package->sha256 . '.part'], $this->downloads());
        $other->close();
    }

    public function testTheRunnerDeletesWhatNobodyGoesOnWith(): void
    {
        $catalog = new ToolDownloadCatalog();
        $models = new OcrModelCatalog();
        $model = $models->all()[0]->download();
        $fresh = $catalog->find(ToolPackage::SpeechLanguageModel) ?? self::markTestSkipped('This system has no build of the model.');
        $this->leave($fresh, 'kept');
        $this->leave($model, 'too old');
        touch($this->partOf($model), time() - SettingsRegistry::UNFINISHED_TOOL_DOWNLOAD_KEEP_SECONDS - 60);
        $this->leave($fresh, 'no longer pinned', sha256: str_repeat('b', 64));
        $clock = new SettableMonotonicClock();
        $duty = new UnfinishedDownloadsDuty($catalog, $models, $clock);

        self::assertSame(0, $duty->secondsUntilNextTick(), 'The first pass runs as the runner starts, which every update does.');
        self::assertSame('Deleted 2 unfinished tool downloads that no install goes on with.', $duty->tick()->getMessage());
        self::assertSame([basename($this->partOf($fresh))], $this->downloads());
        self::assertSame(86_400, $duty->secondsUntilNextTick());
    }

    private function package(): ToolDownload
    {
        $program = $this->upstream['https://example.test/program.tar.gz'];
        $model = $this->upstream['https://example.test/model.onnx'];

        return new ToolDownload(
            package: ToolPackage::SpeechLanguageModel,
            version: '1.0',
            url: 'https://example.test/program.tar.gz',
            sha256: hash('sha256', $program),
            bytes: strlen($program),
            stripPrefix: '',
            executables: ['sherpa-onnx' => 'bin/program'],
            files: [new ToolDownloadFile('https://example.test/model.onnx', hash('sha256', $model), strlen($model), 'models/model.onnx')],
        );
    }

    /** @param array<string, int> $cutAfter The bytes after which the connection drops, by URL. */
    private function installer(array $cutAfter = [], ?ArchiveExtractor $extractor = null): ToolInstaller
    {
        $downloader = $this->createStub(ToolDownloader::class);
        $downloader->method('download')->willReturnCallback(function (ToolDownload $download, string $path, ?callable $onProgress = null) use ($cutAfter): Result {
            $here = is_file($path) ? (int) filesize($path) : 0;
            $this->requests[] = [$download->url, $here];
            $body = $this->upstream[$download->url];
            $to = $cutAfter[$download->url] ?? strlen($body);
            file_put_contents($path, substr($body, $here, $to - $here), FILE_APPEND);
            if ($to < strlen($body)) {
                return Result::commandFailure('The connection dropped.');
            }
            if ($onProgress !== null) {
                $onProgress(strlen($body), strlen($body));
            }

            return Result::successWithBool($here > 0);
        });
        if ($extractor === null) {
            $extractor = $this->createStub(ArchiveExtractor::class);
            $extractor->method('extract')->willReturnCallback(static function (string $_archive, string $folder): Result {
                mkdir($folder . '/bin', 0o777, true);
                file_put_contents($folder . '/bin/program', 'binary');

                return Result::success('');
            });
        }

        return new ToolInstaller($downloader, $extractor, new ResultHandler(new SpyLogger()));
    }

    /** Leaves the part of a download as an install that was ended does. */
    private function leave(ToolDownload $download, string $content, ?string $sha256 = null, ?ToolPackage $package = null): void
    {
        $path = $this->partOf($download, $sha256, $package);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $content);
    }

    private function partOf(ToolDownload $download, ?string $sha256 = null, ?ToolPackage $package = null): string
    {
        return ManagedToolPaths::downloadsRoot() . '/' . ($package ?? $download->package)->value . '-' . ($sha256 ?? $download->sha256) . '.part';
    }

    /** @return list<string> */
    private function downloads(): array
    {
        return array_values(array_diff(scandir(ManagedToolPaths::downloadsRoot()) ?: [], ['.', '..', '.lock']));
    }
}
