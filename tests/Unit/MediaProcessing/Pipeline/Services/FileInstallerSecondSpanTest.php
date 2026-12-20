<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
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
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ShortenedNameReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A stamped episode installs with both shortened titles and reports its final name. */
final class FileInstallerSecondSpanTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, string}> */
    public static function episodes(): iterable
    {
        yield 'S01E06' => ['S01E06 - 006', 'This World You Chose'];
        yield 'S01E08' => ['S01E08 - 008', 'Wash It All Away on a Stormy Night'];
        yield 'S01E12' => ['S01E12 - 012', 'Life Is a Never-Ending Dream'];
    }

    #[DataProvider('episodes')]
    public function testTheSecondSpanInstallsAndReportsTheFinalName(string $marker, string $title): void
    {
        $folder = $this->createTemporaryDirectory('second-span-install');
        $name = 'Badger Does Not Dream of Paper Moon S... (2018) - ' . $marker . ' - [CR Repack3 v4][WEBDL-1080p v4][8bit][x264][EAC3 2.0][JA+EN] - ' . $title . ' -Foxteam.mkv';
        $original = $folder . '/' . $name;
        $temp = $folder . '/processed.tmp';
        file_put_contents($original, 'original');
        file_put_contents($temp, 'processed');
        file_put_contents(substr($original, 0, -4) . '.en.forced.srt', 'subtitle');
        $logger = self::createStub(LoggerInterface::class);
        $lines = [];
        $logger->method('info')->willReturnCallback(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $silent = FileTransferFactory::silentLogger();
        $policy = FixedLongNameConfig::policy('fit_windows_paths', strlen($folder) + 165);
        $transfer = FileTransferFactory::sameDevice();
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturn(Result::successWithString($folder . '/original.trashed'));
        $trash->method('toTrashRelative')->willReturn('original.trashed');
        $styleFactory = self::createStub(VersionTagStyleFactory::class);
        $styleFactory->method('fromConfig')->willReturn(new VersionTagStyle(true, 'CM', VersionTagWrap::Brackets, VersionTagPlacement::CustomFormats, '', ''));
        $installer = new FileInstaller(
            new SidecarFiles($transfer, new ResultHandler($silent), $policy, \Tests\Support\Library\OwedSidecarMovesFactory::repository()),
            $trash,
            new VersionTagEditor(),
            $styleFactory,
            self::createStub(RunOptions::class),
            $logger,
            new ResultHandler($silent),
            $transfer,
            new LedgeredOutputTempPaths('unused'),
            $policy,
            self::createStub(HlsSessionStopper::class),
        );
        $item = new TaskRunFile($original);

        $plan = self::assertSucceeded($installer->planNewVersionPath($item));
        self::assertTrue($plan->isShortened());
        self::assertSame([], $lines);
        $replacement = self::assertSucceeded($installer->installNewVersion($item, $temp));

        self::assertSame($plan->path, $replacement->installedPath);
        self::assertSame($replacement, $item->getReplacement());
        self::assertSame('processed', file_get_contents($replacement->installedPath));
        self::assertSame('original', file_get_contents($folder . '/original.trashed'));
        self::assertSame('subtitle', file_get_contents(substr($replacement->installedPath, 0, -4) . '.en.forced.srt'));
        self::assertFileDoesNotExist($original);
        self::assertFileDoesNotExist($temp);
        self::assertStringStartsWith('Badger Does Not Dream of Paper Moon... (2018) - ' . $marker, basename($replacement->installedPath));
        self::assertSame(['Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . ': ' . basename($replacement->installedPath)], array_values(array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'Name shortened'))));
        $report = ShortenedNameReport::withShortened(FileReport::summary('Installed'), basename($plan->requestedPath), basename($replacement->installedPath));
        self::assertSame('Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . ': ' . basename($plan->requestedPath) . ' became ' . basename($replacement->installedPath), $report->details[0]->text);
    }
}
