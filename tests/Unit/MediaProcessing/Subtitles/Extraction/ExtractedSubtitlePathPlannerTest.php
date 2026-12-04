<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use App\Core\Files\LongNamePolicy;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Extraction\ExtractedSubtitlePathPlanner;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies complete destination sets before an extractor writes files. */
final class ExtractedSubtitlePathPlannerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;
    private ExtractedSubtitlePathPlanner $planner;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('subtitle-paths');
        $this->planner = new ExtractedSubtitlePathPlanner(new LanguageUtils(), policy: \Tests\Support\Config\FixedLongNameConfig::policy(), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class));
    }

    private function track(int $id, string $language = 'eng', string $title = '', bool $forced = false, bool $hearing = false): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setLanguage($language);
        $track->setTitle($title);
        $track->setForced($forced);
        $track->setHearingImpaired($hearing);
        $track->setExtension('srt');
        return $track;
    }

    /**
     * @param list<SubtitleTrack> $tracks
     * @return \App\Core\Models\Result<list<string>>
     */
    private function paths(array $tracks, bool $hidden = false, bool $overwrite = false, bool $language = true, bool $types = true, bool $numbers = false): \App\Core\Models\Result
    {
        return $this->planner->plan(
            $this->directory . DIRECTORY_SEPARATOR . 'Movie.mkv',
            new SubtitleTrackCollection($tracks),
            $hidden,
            $overwrite,
            $language,
            $types,
            $numbers,
        );
    }

    public function testLanguageAndDispositionTagsUseFlagsAndTrackTitles(): void
    {
        $result = $this->paths([$this->track(3, 'eng', 'English Forced SDH')]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Movie.en.forced.sdh.srt'], array_map('basename', $result->getValue()));
    }

    /** The name follows `SubtitleFileNamer`, so a commentary track is tagged as the tree reads it. */
    public function testACommentaryTrackIsTaggedAfterTheOtherMarks(): void
    {
        $commentary = $this->track(5, hearing: true);
        $commentary->setCommentary(true);

        $result = $this->paths([$this->track(3), $commentary]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Movie.en.srt', 'Movie.en.sdh.commentary.srt'], array_map('basename', $result->getValue()));
    }

    /**
     * A sidecar beside a video on a share is joined with `/` on every host, so the sentence
     * naming it and the row it gets spell it as the stored folder does.
     */
    public function testASidecarOnAShareKeepsTheFoldersSeparator(): void
    {
        $result = $this->planner->plan(
            '//nas/media/Show/Season 01/Show - S01E04.mkv',
            new SubtitleTrackCollection([$this->track(3)]),
            false,
            false,
            true,
            true,
            false,
            static fn(string $path): bool => false,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame(['//nas/media/Show/Season 01/Show - S01E04.en.srt'], $result->getValue());
    }

    /** Step 2 plans names against the folder listing it read, with no stat of its own. */
    public function testAGivenListingDecidesWhichNamesAreTaken(): void
    {
        $asked = [];
        $result = $this->planner->plan(
            '/tv/Show/Movie.mkv',
            new SubtitleTrackCollection([$this->track(3)]),
            false,
            false,
            true,
            true,
            false,
            static function (string $path) use (&$asked): bool {
                $asked[] = basename($path);

                return basename($path) === 'Movie.en.srt';
            },
        );

        self::assertTrue($result->isSuccess());
        self::assertSame(['Movie.track3.en.srt'], array_map('basename', $result->getValue()));
        self::assertSame(['Movie.en.srt', 'Movie.track3.en.srt'], $asked);
    }

    public function testDuplicateNamesNumberBothTracks(): void
    {
        $result = $this->paths([$this->track(3, forced: true), $this->track(4, title: 'forced')]);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ['Movie.track3.en.forced.srt', 'Movie.track4.en.forced.srt'],
            array_map(static fn(string $path): string => basename($path), $result->getValue()),
        );
    }

    public function testExistingDestinationGetsTrackNumberWithoutOverwrite(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.srt', 'original');

        $result = $this->paths([$this->track(7)]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Movie.track7.en.srt'], array_map('basename', $result->getValue()));
        self::assertSame('original', file_get_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.srt'));
    }

    public function testOccupiedNumberedDestinationFailsBeforeExtraction(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.srt', 'original');
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.track7.en.srt', 'numbered');

        $result = $this->paths([$this->track(7)]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Movie.track7.en.srt', $result->getMessage());
        self::assertSame('numbered', file_get_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.track7.en.srt'));
    }

    /**
     * @param list<SubtitleTrack> $tracks
     * @return array{paths: array<int, string>, taken: array<int, string>}
     */
    private function newPaths(array $tracks, bool $numbers = false): array
    {
        $result = $this->planner->planNew(
            $this->directory . DIRECTORY_SEPARATOR . 'Movie.mkv',
            new SubtitleTrackCollection($tracks),
            false,
            true,
            true,
            $numbers,
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();

        return ['paths' => array_map('basename', $value['paths']), 'taken' => array_map('basename', $value['taken'])];
    }

    /** A track whose file is already beside the video is left out, and the file is named. */
    public function testATrackWhoseFileIsAlreadyThereIsLeftOut(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.srt', 'first run');

        self::assertSame(['paths' => [], 'taken' => [0 => 'Movie.en.srt']], $this->newPaths([$this->track(7)]));
    }

    /** Each track keeps its place in the collection, so a caller tells which were left out. */
    public function testOnlyTheTracksWithoutAFileArePlanned(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.srt', 'first run');

        self::assertSame(
            ['paths' => [1 => 'Movie.fr.srt'], 'taken' => [0 => 'Movie.en.srt']],
            $this->newPaths([$this->track(7), $this->track(8, 'fre')]),
        );
    }

    /** Two tracks that share a name keep their track numbers when one of them is left out. */
    public function testTracksThatShareANameKeepTheirNumbersWhenOneIsAlreadyThere(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.track7.en.srt', 'first run');

        self::assertSame(
            ['paths' => [1 => 'Movie.track8.en.srt'], 'taken' => [0 => 'Movie.track7.en.srt']],
            $this->newPaths([$this->track(7), $this->track(8)]),
        );
    }

    /** With a track number in every name, the numbered file is the one that counts. */
    public function testANumberedNameIsTakenByItsOwnFileOnly(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.srt', 'another file');

        self::assertSame(['paths' => [0 => 'Movie.track7.en.srt'], 'taken' => []], $this->newPaths([$this->track(7)], numbers: true));
    }

    public function testOverwriteKeepsTheUnnumberedDestination(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.srt', 'original');

        $result = $this->paths([$this->track(7)], overwrite: true);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Movie.en.srt'], array_map('basename', $result->getValue()));
    }

    public function testAlwaysNumberAndHiddenOptionsApplyTogether(): void
    {
        $result = $this->paths([$this->track(3, 'eng', hearing: true)], hidden: true, numbers: true);

        self::assertTrue($result->isSuccess());
        self::assertSame(['.Movie.track3.en.sdh.srt'], array_map('basename', $result->getValue()));
    }

    public function testOptionalTagsCanBeRemoved(): void
    {
        $result = $this->paths([$this->track(3, 'eng', forced: true)], language: false, types: false);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Movie.srt'], array_map('basename', $result->getValue()));
    }

    public function testDuplicateTrackNumbersFailEvenWhenOverwriteIsEnabled(): void
    {
        $result = $this->paths([$this->track(3), $this->track(3)], overwrite: true);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Multiple subtitle tracks', $result->getMessage());
    }

    public function testNegatedTitlesAddNoDispositionTag(): void
    {
        $result = $this->paths([$this->track(3, 'eng', 'English (Non-Forced)'), $this->track(4, 'eng', 'Not SDH', forced: true)]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Movie.en.srt', 'Movie.en.forced.srt'], array_map('basename', $result->getValue()));
    }

    public function testAnExistingVobSubCompanionNumbersTheTrack(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.sub', 'bitmaps');
        $track = $this->track(5);
        $track->setExtension('idx');

        $result = $this->paths([$track]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Movie.track5.en.idx'], array_map('basename', $result->getValue()));
    }

    public function testAnOccupiedVobSubCompanionFailsBeforeExtraction(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.en.sub', 'bitmaps');
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'Movie.track5.en.sub', 'bitmaps');
        $track = $this->track(5);
        $track->setExtension('idx');

        $result = $this->paths([$track]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Movie.track5.en.sub', $result->getMessage());
    }

    /** A sidecar that cannot carry its video's name is refused before anything is extracted. */
    public function testASidecarNamePast255BytesIsRefusedNamingTheFile(): void
    {
        $video = $this->directory . DIRECTORY_SEPARATOR . str_repeat('a', 250) . '.mkv';

        $result = $this->planner->plan($video, new SubtitleTrackCollection([$this->track(2)]), false, false, true, true, false);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The sidecar would be written as ' . $this->directory . '/' . str_repeat('a', 250) . '.en.srt, whose name is 257 bytes', $result->getMessage());
    }

    public function testASidecarNameOf255BytesIsPlanned(): void
    {
        $video = $this->directory . DIRECTORY_SEPARATOR . str_repeat('a', 248) . '.mkv';

        $result = $this->planner->plan($video, new SubtitleTrackCollection([$this->track(2)]), false, false, true, true, false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(255, strlen(basename($result->getValue()[0])));
    }
    public function testAnExtractedSidecarFollowsTheWindowsPathPolicyWithoutCuttingItsStem(): void
    {
        $planner = new ExtractedSubtitlePathPlanner(new LanguageUtils(), \Tests\Support\Config\FixedLongNameConfig::policy('fit_windows_paths', strlen($this->directory) + 12), self::createStub(\App\Core\Utils\ResultHandler::class));
        $result = $planner->plan($this->directory . '/Movie.mkv', new SubtitleTrackCollection([$this->track(1)]), false, false, true, true, false);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('UTF-16', $result->getMessage());
        self::assertStringContainsString(LongNamePolicy::SETTINGS_REFERENCE, $result->getMessage());
        self::assertSame([], glob($this->directory . '/*'));
    }

}
