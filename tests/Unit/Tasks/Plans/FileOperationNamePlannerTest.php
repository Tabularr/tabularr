<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Tasks\Plans\FileOperationNamePlanner;
use App\Tasks\Plans\PlanDestinations;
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
            $fittedVideo = $planner->fit($video, PlanDestinations::of($paths));
            $fittedSidecar = $planner->fit($sidecar, PlanDestinations::of($paths));

            self::assertTrue($fittedVideo->isSuccess(), $fittedVideo->getMessage());
            self::assertTrue($fittedSidecar->isSuccess(), $fittedSidecar->getMessage());
            self::assertSame(dirname($video), dirname($fittedVideo->getValue()));
            self::assertSame(substr($fittedVideo->getValue(), 0, -4) . '.en.forced.sdh.srt', $fittedSidecar->getValue());
            self::assertLessThanOrEqual(180, strlen($fittedSidecar->getValue()));
            self::assertStringContainsString('S01E01', $fittedVideo->getValue());
            self::assertStringContainsString('[1080p]', $fittedVideo->getValue());
        }
    }

    /**
     * Each file of a plan gets the name it got when its check read every destination of the plan:
     * the grouped destinations give each file the names of every destination whose folder
     * {@see PathNormalizer::equalsOnDisk()} calls its own, in plan order, letter case included on a
     * disk that ignores it. The plan holds videos with their sidecars in either order, a subtitle
     * whose video stays behind, names the long-name policy cuts and refuses, and folders that
     * differ only in letter case.
     */
    public function testEachFileGetsTheNameItGotWhenItsCheckReadTheWholePlan(): void
    {
        $long = str_repeat('Long Title Words ', 9);
        $paths = [];
        for ($show = 0; $show < 3; $show++) {
            $base = '/media/' . str_repeat('Deep Folder Name/', 3) . "Show $show/";
            for ($episode = 1; $episode <= 3; $episode++) {
                $stem = sprintf('Show %d - S01E%02d - %s[1080p]', $show, $episode, $long);
                foreach ($episode === 2 ? ['.en.srt', '.mkv', '.nfo'] : ['.mkv', '.en.forced.srt', '.nfo'] as $extension) {
                    $paths[] = $base . 'Season 01/' . $stem . $extension;
                }
                $paths[] = $base . 'season 01/' . $stem . '.en.srt';
            }
            $paths[] = $base . 'Season 01/' . sprintf('Show %d - S01E09 - %s.en.srt', $show, $long);
            $paths[] = $base . "Season 01/Unrelated $long.flac";
            $paths[] = $base . 'Season 01/notes.txt';
        }
        $grouped = PlanDestinations::of($paths);
        $outcomes = ['cut' => 0, 'refused' => 0, 'kept' => 0];

        foreach ([180, 120] as $limit) {
            $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', $limit), self::createStub(ResultHandler::class));
            foreach ($paths as $path) {
                $sameFolder = array_values(array_filter($paths, static fn(string $other): bool => PathNormalizer::equalsOnDisk(dirname($other), dirname($path))));
                $expected = $planner->fit($path, PlanDestinations::of($sameFolder));
                $actual = $planner->fit($path, $grouped);

                self::assertSame(
                    [$expected->isSuccess(), $expected->isSuccess() ? $expected->getValue() : $expected->getMessage()],
                    [$actual->isSuccess(), $actual->isSuccess() ? $actual->getValue() : $actual->getMessage()],
                    $path,
                );
                $outcomes[match (true) {
                    $actual->isFailure() => 'refused',
                    $actual->getValue() !== $path => 'cut',
                    default => 'kept',
                }]++;
            }
        }

        self::assertGreaterThan(0, $outcomes['cut'], 'The plan holds names the policy cuts.');
        self::assertGreaterThan(0, $outcomes['refused'], 'The plan holds names the policy refuses.');
        self::assertGreaterThan(0, $outcomes['kept'], 'The plan holds names that fit as they are.');
    }

    public function testASidecarMovingWithoutItsVideoIsRefusedRatherThanCut(): void
    {
        $source = $this->createTemporaryDirectory('sidecar-alone');
        $stem = str_repeat('a', 100);
        file_put_contents($source . '/' . $stem . '.mkv', 'video');
        file_put_contents($source . '/' . $stem . '.nfo', 'metadata');
        $destination = '/media/' . str_repeat('folder/', 20) . $stem . '.nfo';
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', 180), self::createStub(ResultHandler::class));

        $result = $planner->fit($destination, PlanDestinations::of([$destination]), $source . '/' . $stem . '.nfo');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')), $result->getMessage());
        self::assertFileExists($source . '/' . $stem . '.nfo');
    }

    public function testRefuseAndAnImpossibleFolderLeaveTheRequestedNameUnwritten(): void
    {
        $path = '/media/' . str_repeat('a', 300) . '.mkv';
        $refuse = new FileOperationNamePlanner(FixedLongNameConfig::policy('refuse'), self::createStub(ResultHandler::class));
        self::assertTrue($refuse->fit($path, PlanDestinations::of([$path]))->isFailure());

        $path = '/' . str_repeat('folder/', 30) . 'Show - S01E01 - Pilot.mkv';
        $windows = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', 100), self::createStub(ResultHandler::class));
        $result = $windows->fit($path, PlanDestinations::of([$path]));
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('destination folder', $result->getMessage());
    }
    public function testAnUnrelatedFileKeepsItsOwnNameBesideASelectedVideo(): void
    {
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy(), self::createStub(ResultHandler::class));
        $result = $planner->fit('/output/Music.flac', PlanDestinations::of(['/output/Movie.mkv', '/output/Music.flac']));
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
        $result = $planner->fit($destination, PlanDestinations::of([$destination]), $folder . '/' . $name);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('...', $result->getValue());
        self::assertStringEndsWith('.flac', $result->getValue());
    }

    public function testASidecarCannotMoveWhenItsSelectedVideoIsRefused(): void
    {
        $video = '/output/' . str_repeat('a', 260) . '.mkv';
        $sidecar = substr($video, 0, -4) . '.en.srt';
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('refuse'), self::createStub(ResultHandler::class));
        self::assertTrue($planner->fit($sidecar, PlanDestinations::of([$video, $sidecar]))->isFailure());
    }

    public function testAnUppercaseSubtitleExtensionStillRequiresAPairedName(): void
    {
        $path = '/output/' . str_repeat('folder/', 10) . str_repeat('Title', 20) . '.SRT';
        $planner = new FileOperationNamePlanner(FixedLongNameConfig::policy('fit_windows_paths', 120), self::createStub(ResultHandler::class));
        self::assertTrue($planner->fit($path, PlanDestinations::of([$path]))->isFailure());
    }

}
