<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextSource;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\User\Convert\SetFileTitlesFromMediaTitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;

/**
 * Set File Titles from Media Titles writes the episode or movie title the library holds into the
 * title a video file stores, or clears it, and leaves a file whose title the library does not hold,
 * a film's extra, and a file that already has the title.
 */
#[AllowMockObjectsWithoutExpectations]
final class SetFileTitlesFromMediaTitlesTest extends TestCase
{
    private const int FILE_ID = 7;

    /** @var list<string> */
    private array $mkvTitles = [];

    /** @var list<array<array-key, mixed>> */
    private array $ffmpegUpdates = [];

    public function testAnEpisodeWithAReleaseNameTakesItsEpisodeTitle(): void
    {
        $outcome = $this->runOn('Show - S01E01.mkv', 'Show.S01E01.720p.BluRay.x264-GRP', self::episode());

        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate, 'A changed file asks the media servers for a library scan of its title.');
        self::assertSame(['Pilot'], $this->mkvTitles);
        self::assertSame('Set the file title to Pilot', $outcome->report?->summary);
    }

    /** A stored title keeps the characters a file name cannot hold. */
    public function testAMovieTakesItsTitleAsTheLibraryHoldsIt(): void
    {
        $this->runOn('Movie.mkv', '', TemplateContext::fromArray(['movietitle' => 'Star Trek: First Contact', 'releaseyear' => 1996], MediaKind::Movie));

        self::assertSame(['Star Trek: First Contact'], $this->mkvTitles);
    }

    public function testTheYearIsAddedToAMovieTitleOnlyWhenTheRunAsks(): void
    {
        $this->runOn('Movie.mkv', '', TemplateContext::fromArray(['movietitle' => 'Heat', 'releaseyear' => 1995], MediaKind::Movie), ['add_movie_year' => true]);

        self::assertSame(['Heat (1995)'], $this->mkvTitles);
    }

    public function testTheLongerEpisodeFormNamesTheSeriesAndTheEpisodes(): void
    {
        foreach ([
            'S01E01-E02'     => [[1, 1], [1, 2]],
            'S02E18, E20'    => [[2, 18], [2, 20]],
            'S01E24, S02E01' => [[1, 24], [2, 1]],
        ] as $number => $episodes) {
            $this->mkvTitles = [];
            $context = TemplateContext::fromArray(['seriestitle' => 'Breaking Bad', 'episodetitle' => 'Part One + Part Two'], MediaKind::Series, episodes: $episodes);

            $this->runOn('Show.mkv', '', $context, ['episode_title_form' => SetFileTitlesFromMediaTitles::FORM_SERIES_NUMBER_EPISODE]);

            self::assertSame(["Breaking Bad - {$number} - Part One + Part Two"], $this->mkvTitles);
        }
    }

    /** Episodes that do not follow each other are named one by one, and so are those of two seasons. */
    public function testTheLongerEpisodeFormNamesEpisodesThatDoNotFollowEachOther(): void
    {
        foreach (['S01E04, E06' => [[1, 4], [1, 6]], 'S01E24, S02E01' => [[1, 24], [2, 1]]] as $code => $episodes) {
            $this->mkvTitles = [];
            $context = new TemplateContext(['seriestitle' => 'Breaking Bad', 'episodetitle' => 'One + Two', 'season' => 1, 'episode' => $episodes[0][1], 'lastepisode' => null], MediaKind::Series, episodes: $episodes);

            $this->runOn('Show.mkv', '', $context, ['episode_title_form' => SetFileTitlesFromMediaTitles::FORM_SERIES_NUMBER_EPISODE]);

            self::assertSame(['Breaking Bad - ' . $code . ' - One + Two'], $this->mkvTitles);
        }
    }

    public function testNoTitleClearsTheStoredTitle(): void
    {
        $outcome = $this->runOn('Show.mkv', 'Show.S01E01.720p.BluRay.x264-GRP', null, ['file_title' => SetFileTitlesFromMediaTitles::TITLE_CLEAR]);

        self::assertSame([''], $this->mkvTitles);
        self::assertSame('Cleared the file title', $outcome->report?->summary);
    }

    public function testAFileThatHasTheTitleIsLeft(): void
    {
        $outcome = $this->runOn('Show.mkv', 'Pilot', self::episode());

        self::assertFalse($outcome->changed);
        self::assertSame('The file already has this title', $outcome->report?->summary);
        self::assertSame([], $this->mkvTitles);
    }

    public function testAFileWhoseTitleTheLibraryDoesNotHoldKeepsItsTitle(): void
    {
        $outcome = $this->runOn('Show.mkv', 'Show.S01E01', TemplateContext::fromArray([], MediaKind::Series));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('Tabularr holds no episode or movie title for this file', $outcome->report?->summary);
        self::assertSame([], $this->mkvTitles);
    }

    public function testAFilmsExtraKeepsItsTitle(): void
    {
        $context = TemplateContext::fromArray(['movietitle' => 'Heat', FilenameTemplateEngine::FILM_ROLE_KEY => 'trailer'], MediaKind::Movie);

        $outcome = $this->runOn('Heat - Trailer.mkv', 'Trailer', $context);

        self::assertTrue($outcome->isSkipped());
        self::assertSame([], $this->mkvTitles);
    }

    /** A title found only by searching its name is a guess, so nothing of it goes into a file until a person confirms it. */
    public function testATitleMatchedOnlyByASearchWritesNothing(): void
    {
        $outcome = $this->runOn('Show.mkv', 'Show.S01E01', self::episode(), heldBy: ['TMDB']);

        self::assertTrue($outcome->isSkipped());
        self::assertSame("The title's TMDB match must be confirmed first", $outcome->report?->summary);
        self::assertSame([], $this->mkvTitles);
    }

    public function testAnMp4IsCopiedWithTheNewTitle(): void
    {
        $outcome = $this->runOn('Show.mp4', 'Show.S01E01.720p', self::episode());

        self::assertTrue($outcome->needsUpdate, 'A changed file asks the media servers for a library scan of its title.');
        self::assertSame([], $this->mkvTitles);
        self::assertSame([['streamType' => 'g', 'newTitle' => 'Pilot']], $this->ffmpegUpdates);
    }

    public function testADryRunSaysWhatItWouldSetAndWritesNothing(): void
    {
        $outcome = $this->runOn('Show.mkv', 'Show.S01E01', self::episode(), dryRun: true);

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would set the file title to Pilot', $outcome->report?->summary);
        self::assertSame([], $this->mkvTitles);
    }

    private static function episode(): TemplateContext
    {
        return TemplateContext::fromArray(['seriestitle' => 'Breaking Bad', 'episodetitle' => 'Pilot', 'season' => 1, 'episode' => 1], MediaKind::Series);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $heldBy the providers whose search match holds the title back
     */
    private function runOn(string $video, string $storedTitle, ?TemplateContext $context, array $options = [], bool $dryRun = false, array $heldBy = []): ProcessOutcome
    {
        $file = new TaskRunFile('/library/' . $video);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => self::FILE_ID]);
        $result = $this->task($options, $dryRun, $storedTitle, $context, $heldBy)->processItem($file);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $heldBy
     */
    private function task(array $options, bool $dryRun, string $storedTitle, ?TemplateContext $context, array $heldBy = []): SetFileTitlesFromMediaTitles
    {
        $holds = self::createStub(SearchMatchHolds::class);
        $holds->method('heldByFile')->willReturn(Result::successWithArray($heldBy));
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $mediainfo = self::createStub(MediaInfoService::class);
        $mediainfo->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(title: $storedTitle === '' ? null : $storedTitle)), 'ok'));
        $contexts = self::createStub(TemplateContextSource::class);
        $contexts->method('load')->willReturn(Result::successWithArray($context === null ? [] : [self::FILE_ID => $context]));

        $mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
        $mkvPropEdit->method('setContainerTitle')->willReturnCallback(function (string $title) use (&$mkvPropEdit): MkvPropEditProcessor {
            $this->mkvTitles[] = $title;

            return $mkvPropEdit;
        });
        $mkvPropEdit->method('applyTrackProperties')->willReturn(Result::success());
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->method('updateTrackTitles')->willReturnCallback(function (TaskRunFile $file, array $updates): Result {
            $this->ffmpegUpdates = array_values(array_map(static fn(mixed $update): array => is_array($update) ? $update : [], $updates));

            return Result::success();
        });
        $ffmpeg->method('finalize')->willReturn(Result::success());
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));

        return new SetFileTitlesFromMediaTitles(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $mediainfo,
            $contexts,
            $holds,
            $ffmpeg,
            $mkvPropEdit,
            $recorder,
            $taskOptions,
        );
    }
}
