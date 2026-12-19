<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Tasks\Plans\FileOperationNamePlanner;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies that fitting a selected group keeps every sidecar paired with its video. */
final class FileOperationNamePlannerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testASelectedSidecarUsesTheVideosFittedStemInEitherOrder(): void
    {
        $folder = '/media/' . str_repeat('folder/', 12);
        $stem = 'Show - S01E01 - ' . str_repeat('Title ', 25) . '[1080p]';
        $video = $folder . $stem . '.mkv';
        $sidecar = $folder . $stem . '.en.forced.sdh.srt';
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', 180), self::createStub(ResultHandler::class));

        foreach ([[$video, $sidecar], [$sidecar, $video]] as $paths) {
            $fittedVideo = $planner->fit($video, $paths);
            $fittedSidecar = $planner->fit($sidecar, $paths);

            self::assertTrue($fittedVideo->isSuccess(), $fittedVideo->getMessage());
            self::assertTrue($fittedSidecar->isSuccess(), $fittedSidecar->getMessage());
            self::assertSame(dirname($video), dirname($fittedVideo->getValue()));
            self::assertSame(substr($fittedVideo->getValue(), 0, -4) . '.en.forced.sdh.srt', $fittedSidecar->getValue());
            self::assertLessThanOrEqual(180, strlen($fittedSidecar->getValue()));
            self::assertStringContainsString('S01E01', $fittedVideo->getValue());
            self::assertStringContainsString('[1080p]', $fittedVideo->getValue());
        }
    }

    public function testASidecarMovingWithoutItsVideoIsRefusedRatherThanCut(): void
    {
        $source = $this->createTemporaryDirectory('sidecar-alone');
        $stem = str_repeat('a', 100);
        file_put_contents($source . '/' . $stem . '.mkv', 'video');
        file_put_contents($source . '/' . $stem . '.nfo', 'metadata');
        $destination = '/media/' . str_repeat('folder/', 20) . $stem . '.nfo';
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', 180), self::createStub(ResultHandler::class));

        $result = $planner->fit($destination, [$destination], $source . '/' . $stem . '.nfo');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')), $result->getMessage());
        self::assertFileExists($source . '/' . $stem . '.nfo');
    }

    public function testRefuseAndAnImpossibleFolderLeaveTheRequestedNameUnwritten(): void
    {
        $path = '/media/' . str_repeat('a', 300) . '.mkv';
        $refuse = new FileOperationNamePlanner(FixedLongNameConfig::policy('refuse'), self::createStub(ResultHandler::class));
        self::assertTrue($refuse->fit($path, [$path])->isFailure());

        $path = '/' . str_repeat('folder/', 30) . 'Show - S01E01 - Pilot.mkv';
        $windows = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', 100), self::createStub(ResultHandler::class));
        $result = $windows->fit($path, [$path]);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('destination folder', $result->getMessage());
    }
    public function testAnUnrelatedFileKeepsItsOwnNameBesideASelectedVideo(): void
    {
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy(), self::createStub(ResultHandler::class));
        $result = $planner->fit('/output/Music.flac', ['/output/Movie.mkv', '/output/Music.flac']);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('/output/Music.flac', $result->getValue());
    }

    public function testAnUnrelatedSourceFileCanShortenBesideAnUnselectedVideo(): void
    {
        $folder = $this->createTemporaryDirectory('unrelated-source');
        file_put_contents($folder . '/Movie.mkv', 'video');
        $name = str_repeat('a', 100) . '.flac';
        file_put_contents($folder . '/' . $name, 'audio');
        $destination = '/output/' . str_repeat('folder/', 10) . $name;
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', 120), self::createStub(ResultHandler::class));
        $result = $planner->fit($destination, [$destination], $folder . '/' . $name);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('...', $result->getValue());
        self::assertStringEndsWith('.flac', $result->getValue());
    }

    public function testASidecarCannotMoveWhenItsSelectedVideoIsRefused(): void
    {
        $video = '/output/' . str_repeat('a', 260) . '.mkv';
        $sidecar = substr($video, 0, -4) . '.en.srt';
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('refuse'), self::createStub(ResultHandler::class));
        self::assertTrue($planner->fit($sidecar, [$video, $sidecar])->isFailure());
    }

    public function testAnUppercaseSubtitleExtensionStillRequiresAPairedName(): void
    {
        $path = '/output/' . str_repeat('folder/', 10) . str_repeat('Title', 20) . '.SRT';
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', 120), self::createStub(ResultHandler::class));
        self::assertTrue($planner->fit($path, [$path])->isFailure());
    }

}
