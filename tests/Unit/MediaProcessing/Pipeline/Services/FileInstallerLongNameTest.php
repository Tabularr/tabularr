<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileStamp;
use App\Core\Files\FittedFileName;
use App\Core\Files\LongNameFailure;
use App\Core\Files\LongNamePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Streaming\HlsSessionStopper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A task's new version installs under the name `library.long_names` allows, with the real
 * version tag, transfer engine and sidecar renames. The names are the Interseasons Gardeners
 * episodes the version tag pushed past 255 bytes in a live run.
 */
#[CoversClass(FileInstaller::class)]
final class FileInstallerLongNameTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string S01E04 = 'Interseasons Gardeners (2020) - S01E04 - 004 - [Bluray-1080p][10bit][x265][FLAC 2.0][JA] - Golden Gardens Will Sustain the Soil Out of You Even If You Say You Cant Go On Strawberry Roses Have Such Big Buds Leaves Figs and Berries that Yo... -GROUPONE.mkv';
    private const string S01E05 = 'Interseasons Gardeners (2020) - S01E05 - 005 - [Bluray-1080p][10bit][x265][FLAC 2.0][JA] - I Wanna Relax in a Sunbeam Roses Pretty Bed But Its Pretty Warm Speaking of Warm Let the Bees Pick Out the Perfect Mulberry Bush for a Muddy Stick... -GROUPONE.mkv';

    private string $folder;
    private string $trashRoot;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('installer-long-names');
        $this->folder = $root . '/Season 01';
        $this->trashRoot = $root . '/trash';
        mkdir($this->folder);
        mkdir($this->trashRoot);
    }

    /** @return iterable<string, array{string}> */
    public static function episodes(): iterable
    {
        yield 'S01E04' => [self::S01E04];
        yield 'S01E05' => [self::S01E05];
    }

    #[DataProvider('episodes')]
    public function testFitFileNamesInstallsTheTaggedEpisodeUnder255BytesAndTheSidecarFollows(string $name): void
    {
        [$original, $temp] = $this->episode($name);
        // A `.en.ass` beside a 254-byte video would be 257 bytes, which no filesystem holds.
        file_put_contents($this->stem($original) . '.ass', 'subtitle');
        $item = new TaskRunFile($original);

        $result = $this->installer('fit_file_names')->installNewVersion($item, $temp);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        $installed = basename($replacement->installedPath);
        self::assertLessThanOrEqual(FittedFileName::MAX_LENGTH, strlen($installed));
        $beforeTags = substr($name, 0, (int) strpos($name, '['));
        self::assertStringStartsWith($beforeTags . '[MBv1][Bluray-1080p][10bit][x265][FLAC 2.0][JA] - ', $installed);
        self::assertStringEndsWith('-GROUPONE.mkv', $installed);
        self::assertSame('output', file_get_contents($replacement->installedPath));

        self::assertNotNull($replacement->requestedPath);
        self::assertGreaterThan(FittedFileName::MAX_LENGTH, strlen(basename($replacement->requestedPath)));

        $sidecar = $this->stem($replacement->installedPath) . '.ass';
        self::assertFileExists($sidecar, 'The sidecar is renamed with the shortened stem.');
        self::assertLessThanOrEqual(FittedFileName::MAX_LENGTH, strlen(basename($sidecar)));
    }

    public function testFitWindowsPathsAlsoHoldsTheWholePathToTheLimit(): void
    {
        [$original, $temp] = $this->episode(self::S01E04);
        $item = new TaskRunFile($original);
        $limit = strlen($this->folder) + 1 + 200;

        $result = $this->installer('fit_windows_paths', $limit)->installNewVersion($item, $temp);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        $installedPath = $replacement->installedPath;
        self::assertLessThanOrEqual($limit, mb_strlen($installedPath));
        self::assertStringEndsWith('-GROUPONE.mkv', $installedPath);
    }

    public function testRefuseLeavesTheOriginalAndNamesTheSetting(): void
    {
        [$original, $temp] = $this->episode(self::S01E04);
        $item = new TaskRunFile($original);

        $result = $this->installer('refuse')->installNewVersion($item, $temp);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The new version of ' . self::S01E04 . ' was not installed.', $result->getMessage());
        self::assertStringContainsString(LongNamePolicy::SETTINGS_REFERENCE, $result->getMessage());
        self::assertSame(LongNameFailure::Refused, $result->getFailureReason());
        self::assertSame('original', file_get_contents($original));
        self::assertNull($item->getReplacement());
        self::assertSame([], glob($this->trashRoot . '/*') ?: []);
    }

    public function testA254ByteNameIsShortenedOnlyOnceTheTagPushesItPastTheLimit(): void
    {
        $name = 'Show (2020) - S01E01 - ' . str_repeat('Long Title ', 20);
        $name = substr($name, 0, 254 - strlen(' [WEBDL-1080p]-GRP.mkv')) . ' [WEBDL-1080p]-GRP.mkv';
        self::assertSame(254, strlen($name));
        [$original, $temp] = $this->episode($name);
        $item = new TaskRunFile($original);

        $planned = $this->installer('fit_file_names')->planNewVersionPath($item);

        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        self::assertTrue($planned->getValue()->isShortened());
        self::assertLessThanOrEqual(FittedFileName::MAX_LENGTH, strlen(basename($planned->getValue()->path)));
        self::assertFileExists($temp, 'Planning installs nothing.');
        self::assertFileExists($original);
    }

    /**
     * Two names that differ only past the cut fit to one name. The second is refused when it
     * is planned, before any tool runs, rather than after its output exists.
     */
    public function testAShortenedNameAnotherFileHoldsIsRefusedWhenPlanned(): void
    {
        [$first, $temp] = $this->episode(self::S01E04);
        $installer = $this->installer('fit_file_names');
        self::assertTrue($installer->installNewVersion(new TaskRunFile($first), $temp)->isSuccess());
        $second = $this->folder . '/' . str_replace('that Yo...', 'that You...', self::S01E04);
        file_put_contents($second, 'second');

        $planned = $installer->planNewVersionPath(new TaskRunFile($second));

        self::assertTrue($planned->isFailure());
        self::assertStringContainsString('belongs to another file', $planned->getMessage());
        self::assertSame('second', file_get_contents($second));
    }

    public function testTheShortenedNameIsLoggedOnceAtTheInstallAndNotWhenPlanned(): void
    {
        [$original, $temp] = $this->episode(self::S01E04);
        $item = new TaskRunFile($original);
        $lines = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message) use (&$lines): void {
            $lines[] = $message;
        });
        $installer = $this->installer('fit_file_names', taskLogger: $logger);

        self::assertTrue($installer->planNewVersionPath($item)->isSuccess());
        self::assertSame([], array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'Name shortened')));

        $installed = $installer->installNewVersion($item, $temp);

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        self::assertCount(1, array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'Name shortened')));
    }

    /** A joined file takes the joined name, tagged and fitted once, and the planned one is installed as it is. */
    public function testAJoinedFileIsNamedAfterTheJoinedName(): void
    {
        [$original, $temp] = $this->episode('Movie (1999) - cd1 [WEBDL-1080p].avi');
        file_put_contents($temp, "\x1A\x45\xDF\xA3output");
        $item = new TaskRunFile($original);
        $installer = $this->installer('fit_file_names');

        $planned = $installer->planNewVersionPath($item, 'mkv', $this->folder . '/Movie (1999) [WEBDL-1080p].mkv');
        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        self::assertSame($this->folder . '/Movie (1999) [MBv1][WEBDL-1080p].mkv', $planned->getValue()->path);

        $placed = $installer->placeJoined($item, $temp, $planned->getValue()->requestedPath);
        self::assertTrue($placed->isSuccess(), $placed->getMessage());
        self::assertSame($planned->getValue()->path, $placed->getValue());
        $partOne = FileStamp::of($original);
        self::assertNotNull($partOne);
        $installed = $installer->finishJoined($item, $placed->getValue(), $planned->getValue()->requestedPath, $this->folder . '/trash/cd1.avi', $partOne, false, []);

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        self::assertSame($planned->getValue()->path, $installed->getValue()->installedPath);
        self::assertFileDoesNotExist($original);
    }

    /** The version tag goes where the naming format of the file's own series puts it, so the style is read for the file. */
    public function testTheTagFollowsTheFormatOfTheFile(): void
    {
        [$original] = $this->episode('Late Show - 2024-03-15 - Guest.mkv');
        $asked = [];

        $planned = $this->installer('fit_file_names', asked: $asked)->planNewVersionPath(new TaskRunFile($original));

        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        self::assertSame([$original], $asked);
    }

    public function testANameThatDoesNotChangeIsNeverFittedOrRefused(): void
    {
        [$original] = $this->episode(self::S01E04);
        $style = new VersionTagStyle(false, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::CustomFormats, '', '');

        $planned = $this->installer('refuse', style: $style)->planNewVersionPath(new TaskRunFile($original));

        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        self::assertSame($original, $planned->getValue()->path);
        self::assertFalse($planned->getValue()->isShortened());
    }

    /** @return array{string, string} The original and the staged output. */
    private function episode(string $name): array
    {
        $original = $this->folder . '/' . $name;
        $temp = $this->folder . '/staging.tmp';
        file_put_contents($original, 'original');
        file_put_contents($temp, 'output');

        return [$original, $temp];
    }

    private function stem(string $path): string
    {
        return substr($path, 0, (int) strrpos($path, '.'));
    }

    /** @param list<string|null> $asked Collects the file each version tag style was read for. */
    private function installer(string $mode, int $windowsPathLimit = 259, ?VersionTagStyle $style = null, ?LoggerInterface $taskLogger = null, array &$asked = []): FileInstaller
    {
        $policy = FixedLongNameConfig::policy($mode, $windowsPathLimit);
        $logger = FileTransferFactory::silentLogger();
        $transfer = FileTransferFactory::sameDevice();
        $trashRoot = $this->trashRoot;

        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturnCallback(
            static fn(string $path): Result => Result::successWithString($trashRoot . '/original.mkv.trashed'),
        );
        $trash->method('toTrashRelative')->willReturn('original.mkv.trashed');
        $styleFactory = self::createStub(VersionTagStyleFactory::class);
        $style ??= new VersionTagStyle(true, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::CustomFormats, '', '');
        $styleFactory->method('fromConfig')->willReturnCallback(static function (?string $path = null) use ($style, &$asked): VersionTagStyle {
            $asked[] = $path;

            return $style;
        });

        return new FileInstaller(
            new SidecarFiles($transfer, new ResultHandler($logger), $policy, \Tests\Support\Library\OwedSidecarMovesFactory::repository()),
            $trash,
            new VersionTagEditor(),
            $styleFactory,
            self::createStub(RunOptions::class),
            $taskLogger ?? self::createStub(LoggerInterface::class),
            new ResultHandler($logger),
            $transfer,
            new LedgeredOutputTempPaths('unused'),
            $policy,
            self::createStub(HlsSessionStopper::class),
        );
    }
}
