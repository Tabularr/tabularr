<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SubtitleLanguageFromName;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Analysis\AssSubtitleAnalyzer;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverter;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractor;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\PgsTimingReader;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFromStreamsFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Web\Http\MimeTypes;
use App\Web\Repositories\FileExtensionCountRepository;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\ValueCatalogs\SubtitleFormatCatalogProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\BuildsHardLinkGuard;
use Tests\Support\FileTransferFactory;
use Tests\Support\PageReadsFactory;
use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;
use Tests\Support\Subtitles\StyledAssCheckFactory;
use Tests\Support\Subtitles\SubtitleSourceBuilder;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/** Pins subtitle capability decisions at the callers that consume them. */
final class SubtitleCapabilitiesCharacterizationTest extends TestCase
{
    use \Tests\Support\Streaming\AnswersSourceProbes;
    use BuildsHardLinkGuard;
    use CreatesTemporaryDirectories;

    /** Pins every codec and format fallback through the MediaInfo factory's resolver call. */
    public function testEveryResolverTableKeyKeepsItsWrittenExtension(): void
    {
        $codecs = [
            'S_HDMV/PGS' => 'sup', 'S_HDMV/TEXTST' => 'textst', 'S_KATE' => 'ogg',
            'S_TEXT/SSA' => 'ass', 'S_TEXT/ASS' => 'ass', 'S_SSA' => 'ass', 'S_ASS' => 'ass',
            'S_TEXT/UTF8' => 'srt', 'S_TEXT/ASCII' => 'srt', 'S_VOBSUB' => 'idx',
            'S_TEXT/USF' => 'usf', 'S_TEXT/WEBVTT' => 'vtt', 'D_WEBVTT/SUBTITLES' => 'vtt',
            'S_WEBVTT' => 'vtt', 'TX3G' => 'srt', 'TEXT' => 'srt', 'MOV_TEXT' => 'srt', 'V_WEBVTT' => 'vtt',
        ];
        $formats = [
            'ass' => 'ass', 'ssa' => 'ass', 'subrip' => 'srt', 'webvtt' => 'vtt',
            'pgs' => 'sup', 'vobsub' => 'idx', 'tx3g' => 'srt', 'timed text' => 'srt',
            'dvb teletext' => 'srt',
        ];
        $temps = TempPathProviderFactory::under($this->createTemporaryDirectory('format-metadata'));
        $factory = new SubtitleTrackFromStreamsFactory($temps, self::createStub(LoggerInterface::class), new SubtitleTrackFactory(), new TaskRunFileFactory());
        foreach ($codecs as $codec => $expected) {
            foreach ([$codec, ' ' . strtolower($codec) . ' '] as $input) {
                $tracks = $factory->createCollection('/media/Video.mp4', self::imageStream(), [new MediaInfoText(trackId: 1, codecId: $input, format: 'SubRip')])->toArray();
                self::assertCount(1, $tracks);
                self::assertSame($expected, $tracks[0]->getExtension(), $input);
            }
        }
        foreach ($formats as $format => $expected) {
            foreach ([$format, ' ' . strtoupper($format) . ' '] as $input) {
                $tracks = $factory->createCollection('/media/Video.mp4', self::imageStream(), [new MediaInfoText(trackId: 1, codecId: 'unknown', format: $input)])->toArray();
                self::assertCount(1, $tracks);
                self::assertSame($expected, $tracks[0]->getExtension(), $input);
            }
        }
        foreach ([null, '', 'UTF-8', 'unknown', 'DVB Subtitle'] as $format) {
            self::assertTrue($factory->createCollection('/media/Video.mp4', self::imageStream(), [new MediaInfoText(trackId: 1, codecId: 'unknown', format: $format)])->isEmpty());
        }
    }

    public function testWorkflowDefaultsAndFileGuardForEverySidecarExtension(): void
    {
        $workflow = $this->workflow();
        $video = new TaskRunFile('/media/Video.mkv');
        $directory = $this->createTemporaryDirectory('format-workflow');
        foreach (SubtitleFormat::EXTENSIONS as $extension) {
            $track = new SubtitleTrack();
            $track->setExtension($extension);
            $track->setLanguage('en');
            $tracks = new SubtitleTrackCollection([$track]);
            $clean = in_array($extension, ['srt', 'ass', 'ssa'], true);
            self::assertSame($clean, $workflow->extractCleanEmbed($video, $tracks)->isFailure(), 'clean ' . $extension);
            self::assertSame($clean, $workflow->extractConvertCleanEmbed($video, $tracks, 'unmatched', 'srt')->isFailure(), 'convert clean ' . $extension);
            self::assertSame(in_array($extension, ['srt', 'ass'], true), $workflow->extractTrimEmbed($video, $tracks, 100.0)->isFailure(), 'trim ' . $extension);
            self::assertSame($extension === 'srt', $workflow->extractFixEmbed($video, $tracks, null, static fn(): Result => Result::noOp('unchanged'))->isFailure(), 'fix ' . $extension);
            foreach ([[], ['vtt']] as $override) {
                $selected = in_array($extension, $override, true);
                self::assertSame($selected, $workflow->extractCleanEmbed($video, $tracks, $override)->isFailure());
                self::assertSame($selected, $workflow->extractConvertCleanEmbed($video, $tracks, 'unmatched', 'srt', $override)->isFailure());
                self::assertSame($selected, $workflow->extractTrimEmbed($video, $tracks, 100.0, $override)->isFailure());
            }
            $path = $directory . '/Video.' . $extension;
            file_put_contents($path, 'more than four bytes');
            $file = (new TaskRunFileFactory())->createSubtitleFile($path);
            $result = $workflow->cleanSubtitle($video, $file);
            self::assertSame($clean, $result->isNoOp(), 'file guard ' . $extension);
            self::assertSame($clean ? 'language gate' : 'File is not an SRT, ASS, or SSA file.', $result->getMessage());
        }
    }

    public function testApplyAndMimeDecisionsForEverySidecarExtension(): void
    {
        $gates = $this->gates();
        $registry = new TaskRegistry();
        foreach (SubtitleFormat::EXTENSIONS as $extension) {
            $external = SubtitleSourceBuilder::external(1, '/media/Video.en.' . $extension);
            $embedded = SubtitleSourceBuilder::embedded(1, '/media/Video.mkv', SubtitleFormat::fromExtension($extension));
            self::assertSame(in_array($extension, ['srt', 'ass', 'ssa', 'vtt'], true), $gates->refusal(SubtitleApplyAction::Embed, $external, $registry->get(TaskKeys::of(EmbedSubtitles::class)), [], '/media/Video.mp4') === null, 'MP4 ' . $extension);
            self::assertSame(in_array($extension, ['srt', 'ass', 'ssa', 'vtt', 'sup', 'idx'], true), $gates->refusal(SubtitleApplyAction::Extract, $embedded, $registry->get(TaskKeys::of(ExtractSubtitles::class)), []) === null, 'extract ' . $extension);
            self::assertSame(in_array($extension, ['srt', 'ass', 'ssa'], true), $gates->refusal(SubtitleApplyAction::Clean, $embedded, $registry->get(TaskKeys::of(CleanEmbeddedSubtitles::class)), []) === null, 'track clean ' . $extension);
            self::assertSame($extension === 'srt', $gates->refusal(SubtitleApplyAction::Fix, $embedded, $registry->get(TaskKeys::of(FixEmbeddedSubtitles::class)), []) === null, 'track fix ' . $extension);
            self::assertSame(in_array($extension, ['srt', 'ass', 'vtt'], true) ? 'text/plain; charset=UTF-8' : 'application/octet-stream', MimeTypes::forExtension($extension), 'MIME ' . $extension);
        }
        $timed = SubtitleSourceBuilder::embedded(1, '/media/Video.mkv', SubtitleFormat::TimedText);
        self::assertNull($gates->refusal(SubtitleApplyAction::Fix, $timed, $registry->get(TaskKeys::of(FixEmbeddedSubtitles::class)), []));
        self::assertNull($gates->refusal(SubtitleApplyAction::Clean, $timed, $registry->get(TaskKeys::of(CleanEmbeddedSubtitles::class)), []));
        self::assertSame(SubtitleApplyGates::EXTRACT_FORMAT, $gates->refusal(SubtitleApplyAction::Extract, $timed, $registry->get(TaskKeys::of(ExtractSubtitles::class)), []));
        foreach (SubtitleFormat::cases() as $format) {
            $source = SubtitleSourceBuilder::embedded(1, '/media/Video.mkv', $format);
            $written = match ($format) {
                SubtitleFormat::Srt, SubtitleFormat::TimedText => 'srt',
                SubtitleFormat::Ass, SubtitleFormat::Ssa => 'ass',
                SubtitleFormat::WebVtt => 'vtt',
                default => '',
            };
            foreach (SubtitleFormat::EXTENSIONS as $extension) {
                self::assertSame($extension === $written, $gates->refusal(SubtitleApplyAction::Clean, $source, $registry->get(TaskKeys::of(CleanEmbeddedSubtitles::class)), ['subtitle_formats' => [$extension]]) === null, $format->value . ' as ' . $extension);
            }
        }
        foreach (['SRT', '.srt', 'ASS', 'textst', 'usf'] as $extension) {
            self::assertSame('application/octet-stream', MimeTypes::forExtension($extension));
        }
    }

    public function testTheCacheTextSelectionForEverySidecarExtension(): void
    {
        $codecs = ['srt' => 'S_TEXT/UTF8', 'ass' => 'S_TEXT/ASS', 'vtt' => 'S_TEXT/WEBVTT', 'sup' => 'S_HDMV/PGS', 'idx' => 'S_VOBSUB'];
        $rows = [];
        foreach (SubtitleFormat::EXTENSIONS as $index => $extension) {
            $rows[] = ['id' => $index, 'type' => 'subtitles', 'properties' => ['codec_id' => $codecs[$extension] ?? $extension]];
        }
        $rows[] = ['id' => 99, 'type' => 'subtitles', 'properties' => ['codec_id' => 'S_DVBSUB']];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::success());
        $runner->method('output')->willReturn((string) json_encode(['tracks' => $rows]));
        $logger = self::createStub(LoggerInterface::class);
        $extractor = new EmbeddedTextExtractor($runner, self::createStub(FfprobeClient::class), new PgsTimingReader(), ToolPaths::offPath(), new ResultHandler($logger), $logger, self::sourceProbe(), new \App\MediaProcessing\Subtitles\Timing\SubtitleRetimer(), PageReadsFactory::none(), EmbeddedSubtitleReaderFactory::with($runner, $logger));
        /** @var Result<list<array{track: EmbeddedTextTrack, tool: string, codec: string}>> $result */
        $result = (new ReflectionMethod(EmbeddedTextExtractor::class, 'planMatroska'))->invoke($extractor, '/media/Video.mkv');
        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertCount(count(SubtitleFormat::EXTENSIONS) + 1, $plan);
        foreach (SubtitleFormat::EXTENSIONS as $index => $extension) {
            self::assertSame(in_array($extension, ['srt', 'ass', 'vtt'], true), $plan[$index]['track']->kind === EmbeddedTextTrackKind::Text, $extension);
            self::assertSame($extension === 'sup', $plan[$index]['track']->kind === EmbeddedTextTrackKind::Timing, $extension);
        }
        self::assertSame(EmbeddedTextTrackKind::Unsupported, $plan[count(SubtitleFormat::EXTENSIONS)]['track']->kind);
        self::assertSame('', $plan[count(SubtitleFormat::EXTENSIONS)]['track']->format);
    }

    public function testADvbTrackIsAnImageNoTaskWritesAsText(): void
    {
        $temps = TempPathProviderFactory::under($this->createTemporaryDirectory('format-dvb'));
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SubtitleTrackFromStreamsFactory($temps, $logger, new SubtitleTrackFactory(), new TaskRunFileFactory());
        $tracks = $factory->createCollection('/media/Video.ts', self::imageStream(), [new MediaInfoText(trackId: 1, codecId: 'S_DVBSUB', format: 'DVB Subtitle')])->toArray();
        self::assertSame([], $tracks);
        $provider = new SubtitleTrackProvider($temps, new SubtitleTrackFactory(), new TaskRunFileFactory(), new LanguageMatcher(new LanguageUtils()));
        $data = ['tracks' => [['type' => 'subtitles', 'id' => 2, 'properties' => ['codec_id' => 'S_DVBSUB']]]];
        $result = $provider->getTrackCollection('/media/Video.mkv', $data);
        self::assertTrue($result->isSuccess());
        self::assertCount(1, $result->getValue());
        self::assertSame('', $result->getValue()->toArray()[0]->getExtension());
        self::assertTrue($provider->getTrackCollection('/media/Video.mkv', $data, ['ext' => ['srt', 'ass']])->getValue()->isEmpty());
        $trackValues = self::createStub(TrackValueCountRepository::class);
        $trackValues->method('subtitleCodecs')->willReturn(Result::successWithArray([['codec_id' => 'S_DVBSUB', 'format' => 'DVB Subtitle', 'tracks' => 136]]));
        $files = self::createStub(FileExtensionCountRepository::class);
        $files->method('extensions')->willReturn(Result::successWithArray([]));
        self::assertSame([], (new SubtitleFormatCatalogProvider($trackValues, $files))->library()->getValue());
        self::assertSame(SubtitleFormat::Dvb, SubtitleFormat::fromMediaInfo('DVB Subtitle', 'S_DVBSUB'));
        self::assertTrue(SubtitleFormat::Dvb->isImageBased());
    }

    /** Stops selected workflows at extraction so the test observes selection without writing media. */
    private function workflow(): SubtitlesWorkflow
    {
        $extractor = self::createStub(SubtitleExtractorUsingMkvMerge::class);
        $extractor->method('extractSubtitles')->willReturn(Result::commandFailure('selected'));
        $rewriter = self::createStub(EmbeddedTrackRewriter::class);
        $rewriter->method('supports')->willReturn(true);
        $cleaner = self::createStub(SubtitleCleaner::class);
        $cleaner->method('languageSkipResult')->willReturn(Result::noOp('language gate'));

        $planningInstaller = self::createStub(FileInstaller::class);
        $planningInstaller->method('planNewVersionPath')->willReturn(Result::success());

        return new SubtitlesWorkflow(
            self::createStub(RunOptions::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::createStub(SubtitleHelper::class),
            $extractor,
            self::createStub(SubtitleExtractorUsingFfmpeg::class),
            $rewriter,
            self::createStub(AssSubtitleAnalyzer::class),
            self::createStub(SubtitleConverter::class),
            $cleaner,
            self::createStub(SubtitleTrimmer::class),
            $planningInstaller,
            self::createStub(TrashPathProvider::class),
            FileTransferFactory::sameDevice(),
            new LanguageMatcher(new LanguageUtils()),
            $this->unlinkedFileGuard(),
        );
    }

    /** Builds the Apply gates with language and styling independent of the development machine. */
    private function gates(): SubtitleApplyGates
    {
        $cleaner = self::createStub(SubtitleCleaner::class);
        $cleaner->method('languageSkipResult')->willReturn(null);

        return new SubtitleApplyGates(
            $cleaner,
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            new TaskRunFileFactory(),
            self::createStub(TrashFileMover::class),
            StyledAssCheckFactory::over($this->createTemporaryDirectory('format-gates')),
        );
    }

    /**
     * One DVB subtitle stream with track id 1, a bitmap with no text format of its own, so a
     * track's extension comes from the MediaInfo track paired to it.
     *
     * @return list<array<string, mixed>>
     */
    private static function imageStream(): array
    {
        return [['index' => 0, 'codec_type' => 'subtitle', 'codec_name' => 'dvb_subtitle', 'id' => '0x1']];
    }
}
