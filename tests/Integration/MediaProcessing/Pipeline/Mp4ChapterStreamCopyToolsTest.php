<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Pipeline;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitOptions;
use App\MediaProcessing\Splitting\SplitPartWriter;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\Embedding\SubtitleEmbedderUsingFfmpeg;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Tasks\TrackRemoval\AudioTrackRemovalSelector;
use App\Tasks\TrackRemoval\SubtitleTrackRemovalSelector;
use App\Tasks\TrackRemoval\TrackRemovalLanguages;
use App\Tasks\TrackSelection\TrackSelector;
use App\Tasks\User\Audio\RemoveAudioTracks;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Tasks\User\Subtitles\RemoveSubtitleTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OutputTempPaths;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Tasks\PlanSource;
use Tests\Support\Tasks\ProvidesTaskFileInstaller;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;
use Tests\Support\UnreadSourceFactory;

/** A stream copy keeps the chapters and the track titles of generated media, through real probes and remuxers. */
final class Mp4ChapterStreamCopyToolsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ProvidesTaskFileInstaller;

    private string $root;
    private string $output;
    private TaskRunFile $file;
    private MediaInfoRecord $record;
    private SpyLogger $logger;
    private ResultHandler $handler;
    private CommandRunner $runner;
    private FfmpegProcessor $processor;
    private FileInstaller $installer;
    private LedgeredOutputTempPaths $temps;
    private Mp4TrackTitles $titles;
    private Mp4StreamCopy $streamCopy;

    /** @param list<string> $arguments */
    private function command(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(30);
        self::assertSame(0, $process->run(), $process->getErrorOutput());
        return $process->getOutput();
    }

    /** @param list<string> $arguments */
    private function ffmpeg(array $arguments): void
    {
        $this->command(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', ...$arguments]);
    }

    /** @return array<string, mixed> */
    private function document(string $json): array
    {
        $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $fields = [];
        foreach ($document as $key => $field) {
            self::assertIsString($key);
            $fields[$key] = $field;
        }
        return $fields;
    }

    /** @return array<mixed> */
    private function probe(string $path): array
    {
        return $this->document($this->command(['ffprobe', '-v', 'error', '-show_streams', '-show_chapters', '-show_format', '-of', 'json', $path]));
    }

    /** @return list<array<string, mixed>> */
    private function rows(mixed $value): array
    {
        self::assertIsArray($value);
        $rows = [];
        foreach ($value as $row) {
            self::assertIsArray($row);
            $fields = [];
            foreach ($row as $key => $field) {
                self::assertIsString($key);
                $fields[$key] = $field;
            }
            $rows[] = $fields;
        }
        return $rows;
    }

    /** @return list<array{start: string, end: string, title: string}> */
    private function chapterValues(mixed $value): array
    {
        $chapters = [];
        foreach ($this->rows($value) as $row) {
            self::assertIsString($row['start_time']);
            self::assertIsString($row['end_time']);
            self::assertIsArray($row['tags']);
            self::assertIsString($row['tags']['title']);
            $chapters[] = ['start' => $row['start_time'], 'end' => $row['end_time'], 'title' => $row['tags']['title']];
        }
        return $chapters;
    }

    /** Builds independent fixtures and services entirely inside the system temp directory. */
    private function initialize(string $extension, bool $chaptered = true, bool $timecode = false, int $keyframeInterval = 25): void
    {
        $this->root = $this->createTemporaryDirectory('mp4-chapters');
        $source = $this->root . '/source.' . $extension;
        file_put_contents($this->root . '/sub.srt', "1\n00:00:00,000 --> 00:00:03,800\nSubtitle\n");
        file_put_contents($this->root . '/chapters.txt', ";FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=2000\ntitle=Opening\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=2000\nEND=4000\ntitle=Ending\n");
        $this->ffmpeg([
            '-f', 'lavfi', '-i', 'color=c=blue:s=64x64:r=25:d=4',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=4',
            '-f', 'lavfi', '-i', 'sine=frequency=880:duration=4',
            '-i', $this->root . '/sub.srt', '-f', 'ffmetadata', '-i', $this->root . '/chapters.txt',
            '-map', '0:v', '-map', '1:a', '-map', '2:a', '-map', '3:s', '-map_chapters', $chaptered ? '4' : '-1',
            '-c:v', 'libx264', '-g', (string) $keyframeInterval, '-c:a', 'aac', '-c:s', 'mov_text',
            '-metadata:s:a:0', 'language=eng', '-metadata:s:a:1', 'language=spa', '-metadata:s:s:0', 'language=spa',
            '-metadata:s:v:0', 'title=Picture', '-metadata:s:a:0', 'title=English', '-metadata:s:a:1', 'title=Spanish', '-metadata:s:s:0', 'title=Signs',
            // FFmpeg's muxer for an M4V name writes no track title.
            ...($timecode ? ['-timecode', '01:00:00:00'] : []), '-f', $extension === 'mov' ? 'mov' : 'mp4', $source,
        ]);
        $this->file = new TaskRunFile($source);
        $this->logger = new SpyLogger();
        $this->handler = new ResultHandler($this->logger);
        $tempPaths = TempPathProviderFactory::under($this->root . '/runtime');
        $this->runner = new CommandRunner(new SystemMonotonicClock(), $this->logger, ToolAvailabilityFactory::configured(), $tempPaths, new NoCommandDeadline());
        $probe = new FfprobeClient($this->runner, $this->handler, ToolPaths::offPath());
        $this->titles = new Mp4TrackTitles($this->runner, ToolPaths::offPath(), $probe, $this->handler);
        $this->streamCopy = new Mp4StreamCopy(new Mp4ChapterStreams($probe, $this->handler), $this->titles, new Mp4TrackLanguages(new LanguageUtils(), $probe), new \App\MediaProcessing\Pipeline\Services\Mp4DolbyVision($probe, $this->handler, new \App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords()), \Tests\Support\Mp4DolbyVisionFactory::finisher());
        $this->output = $this->root . '/output.' . $extension;
        $this->temps = new LedgeredOutputTempPaths($this->root . '/remux.' . $extension);
        $this->installer = $this->taskFileInstaller($this->output, $this->root . '/original.' . $extension, self::createStub(RunOptions::class), FileTransferFactory::sameDevice(), $this->temps);
        $this->processor = new FfmpegProcessor(
            $this->logger,
            $this->handler,
            $this->installer,
            $this->temps,
            $tempPaths,
            $this->runner,
            new SubtitleContainerAnalyzer(),
            ToolPaths::offPath(),
            new TrackEditOutputVerifier($probe, $this->handler),
            $this->streamCopy,
        );
        $this->processor->setFinalize(false);
        $json = $this->document($this->command(['mediainfo', '--Output=JSON', $source]));
        $this->record = (new MediaInfoJsonParser($this->logger, new LanguageUtils(), new MusicTagNormalizer()))
            ->parse($json, 0, (int) filemtime($source), (int) filesize($source));
    }

    /** @return iterable<string, array{string, string}> */
    public static function copies(): iterable
    {
        foreach (['mp4', 'm4v', 'mov'] as $extension) {
            foreach (['audio', 'subtitle', 'nonenglish-audio', 'nonenglish-subtitle', 'titles', 'edits', 'aac', 'trim', 'remux', 'force-mp4', 'force-m4v', 'force-mov', 'embed-preserve'] as $method) {
                yield $extension . ' ' . $method => [$extension, $method];
            }
        }
    }

    /** Runs a configured removal task through its selectors, writer and real installer. */
    private function remove(string $kind): void
    {
        $run = self::createStub(RunOptions::class);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $media = self::createStub(MediaInfoService::class);
        $media->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($this->record));
        $utils = new LanguageUtils();
        $normalizer = new TrackLanguageNormalizer($utils);
        $languages = new TrackRemovalLanguages(new LanguageMatcher($utils), $normalizer);
        $roles = new TrackRoleDetector();
        $options = new TaskRunOptions();
        $options->initialize(['languages_to_remove' => ['es']]);
        $selector = new TrackSelector($roles, new LanguageMatcher($utils), $utils);
        $writer = new TrackRemovalWriter($this->handler, $this->installer, $this->temps, $this->runner, ToolPaths::offPath(), $this->processor, $run, UnreadSourceFactory::reading());
        $class = $kind === 'audio' ? RemoveAudioTracks::class : RemoveSubtitleTracks::class;
        $task = match ($kind) {
            'nonenglish-audio' => new RemoveNonEnglishAudio($config, $this->logger, $this->handler, $media, $options, $utils, $writer, new LanguageMatcher($utils), \Tests\Support\Tasks\LiveFileQueryFactory::create(), new \App\Tasks\Plans\TaskPlanRegistry()),
            'nonenglish-subtitle' => new RemoveNonEnglishSubtitles($config, $this->logger, $this->handler, $media, $this->installer, $options, $utils, $writer, new LanguageMatcher($utils), \Tests\Support\Tasks\LiveFileQueryFactory::create(), new \App\Tasks\Plans\TaskPlanRegistry()),
            default => new $class(
                $config,
                $this->logger,
                $this->handler,
                $media,
                new TrackSnapshotService($normalizer),
                self::createStub(MediaFileRepository::class),
                $writer,
                $this->installer,
                $utils,
                $options,
                new AudioTrackRemovalSelector($languages, $roles, $selector),
                new SubtitleTrackRemovalSelector($languages, $roles, $selector),
                new \App\Tasks\Plans\TaskPlanRegistry(),
            ),
        };
        $result = $task->processItem($this->file)->log($this->handler, __METHOD__);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->changed);
        self::assertNotNull($this->file->getReplacement());
        self::assertSame($this->output, $this->file->getEffectivePath());
    }

    private function copy(string $method): string
    {
        if (in_array($method, ['audio', 'subtitle', 'nonenglish-audio', 'nonenglish-subtitle'], true)) {
            $this->remove($method);
            return $this->output;
        }
        if (str_starts_with($method, 'embed')) {
            $track = new SubtitleTrack();
            $track->setId(0);
            $track->setExtension('srt');
            $track->setSubtitleFile(new SubtitleFile($this->root . '/sub.srt', new SubtitleCleanerFileData()));
            $embedder = new SubtitleEmbedderUsingFfmpeg($this->logger, $this->handler, self::createStub(SubtitleHelper::class), $this->temps, $this->runner, ToolPaths::offPath(), $this->streamCopy, new LanguageUtils());
            $result = $embedder->embed($this->file, new SubtitleTrackCollection([$track]), false, $method === 'embed-preserve')->log($this->handler, __METHOD__);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            return $result->getValue();
        }
        if (str_starts_with($method, 'force-')) {
            $this->processor->setForcedOutputContainer(substr($method, 6));
        }
        $result = match ($method) {
            'titles' => $this->processor->updateTrackTitles($this->file, [['streamType' => 'a', 'streamIndex' => 1, 'newTitle' => 'Edited']]),
            'edits' => $this->processor->applyTrackEdits($this->file, ['-map', '0', '-metadata:s:a:0', 'title=Edited']),
            'aac' => $this->processor->fixAac6ChannelLayout($this->file, [['format' => 'AAC', 'channels' => '2'], ['format' => 'AAC', 'channels' => '2']]),
            'trim' => $this->processor->trimToVideoDuration($this->file, 4.0, null),
            default => $this->processor->remux($this->file),
        };
        $result->log($this->handler, __METHOD__);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $this->processor->getTempFile();
    }

    /**
     * @param list<string> $expectedKinds
     * @param list<string> $expectedTitles the title of each video, audio, and subtitle track
     */
    private function assertCopy(string $output, array $expectedKinds, array $expectedTitles): void
    {
        $before = $this->probe(is_file($this->file->getRealPath()) ? $this->file->getRealPath() : $this->root . '/original.' . $this->file->getExtension());
        $after = $this->probe($output);
        $chapters = $this->chapterValues($after['chapters']);
        self::assertCount(2, $chapters);
        self::assertSame(['Opening', 'Ending'], array_column($chapters, 'title'));
        self::assertSame($this->chapterValues($before['chapters']), $chapters);
        $streams = $this->rows($after['streams']);
        self::assertSame($expectedKinds, array_column($streams, 'codec_type'));
        self::assertSame(['text'], array_column(array_values(array_filter($streams, static fn(array $stream): bool => $stream['codec_type'] === 'data')), 'codec_tag_string'));
        self::assertSame($expectedTitles, $this->titlesOf($output));
    }

    /** @return list<string> */
    private function titlesOf(string $path): array
    {
        $media = $this->document($this->command(['mediainfo', '--Output=JSON', $path]))['media'] ?? null;
        self::assertIsArray($media);
        $titles = [];
        foreach ($this->rows($media['track'] ?? null) as $track) {
            if (in_array($track['@type'] ?? null, ['Video', 'Audio', 'Text'], true)) {
                $title = $track['Title'] ?? '';
                self::assertIsString($title);
                $titles[] = $title;
            }
        }
        return $titles;
    }

    #[DataProvider('copies')]
    public function testChapteredStreamCopy(string $extension, string $method): void
    {
        $this->initialize($extension);
        $output = $this->copy($method);
        $kinds = match ($method) {
            'audio', 'nonenglish-audio' => ['video', 'audio', 'subtitle', 'data'],
            'subtitle', 'nonenglish-subtitle' => ['video', 'audio', 'audio', 'data'],
            default => ['video', 'audio', 'audio', 'subtitle', 'data'],
        };
        $titles = match (true) {
            in_array($method, ['audio', 'nonenglish-audio'], true) => ['Picture', 'English', 'Signs'],
            in_array($method, ['subtitle', 'nonenglish-subtitle'], true) => ['Picture', 'English', 'Spanish'],
            in_array($method, ['titles', 'edits'], true) => ['Picture', 'Edited', 'Spanish', 'Signs'],
            $method === 'embed-preserve' => ['Picture', 'English', 'Spanish', ''],
            default => ['Picture', 'English', 'Spanish', 'Signs'],
        };
        $this->assertCopy($output, $kinds, $titles);
    }

    /** @return iterable<string, array{string}> */
    public static function containers(): iterable
    {
        foreach (['mp4', 'm4v', 'mov'] as $extension) {
            yield $extension => [$extension];
        }
    }

    #[DataProvider('containers')]
    public function testASecondCopyDoesNotGrowDataStreams(string $extension): void
    {
        $this->initialize($extension);
        $first = $this->copy('titles');
        $this->file = new TaskRunFile($first);
        $this->temps = new LedgeredOutputTempPaths($this->root . '/second.' . $extension);
        $this->processor = new FfmpegProcessor(
            $this->logger,
            $this->handler,
            $this->installer,
            $this->temps,
            TempPathProviderFactory::under($this->root . '/second-runtime'),
            $this->runner,
            new SubtitleContainerAnalyzer(),
            ToolPaths::offPath(),
            new TrackEditOutputVerifier(new FfprobeClient($this->runner, $this->handler, ToolPaths::offPath()), $this->handler),
            $this->streamCopy,
        );
        $this->processor->setFinalize(false);
        $this->assertCopy($this->copy('titles'), ['video', 'audio', 'audio', 'subtitle', 'data'], ['Picture', 'Edited', 'Spanish', 'Signs']);
    }

    #[DataProvider('containers')]
    public function testNoChaptersKeepsTheStreamInventory(string $extension): void
    {
        $this->initialize($extension, false);
        $after = $this->probe($this->copy('titles'));
        self::assertSame([], $after['chapters']);
        self::assertSame(['video', 'audio', 'audio', 'subtitle'], array_column($this->rows($after['streams']), 'codec_type'));
    }

    #[DataProvider('containers')]
    public function testSubtitleRewriteAlreadyKeepsChapters(string $extension): void
    {
        $this->initialize($extension);
        $layout = ContainerLayout::fromFfprobeJson($this->probe($this->file->getRealPath()), $this->titles->read($this->file->getRealPath())->getValue())->log($this->handler, __METHOD__);
        self::assertTrue($layout->isSuccess());
        $plan = array_map(PlannedTrack::unchanged(...), $layout->getValue()->tracks);
        $command = (new RewriteCommandBuilder(ToolPaths::offPath()))->mp4Remux($this->file->getRealPath(), $plan, $this->output, $extension === 'mov' ? 'mov' : 'mp4');
        $result = $this->runner->run($command)->log($this->handler, __METHOD__);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertCopy($this->output, ['video', 'audio', 'audio', 'subtitle', 'data'], ['Picture', 'English', 'Spanish', 'Signs']);
    }

    #[DataProvider('containers')]
    public function testVideoAndAudioEmbeddingAlreadyKeepsChapters(string $extension): void
    {
        $this->initialize($extension);
        $this->assertCopy($this->copy('embed'), ['video', 'audio', 'audio', 'subtitle', 'data'], ['Picture', 'English', 'Spanish', '']);
    }

    /** @return iterable<string, array{string}> */
    public static function editableContainers(): iterable
    {
        yield 'mp4' => ['mp4'];
        yield 'm4v' => ['m4v'];
    }

    #[DataProvider('editableContainers')]
    public function testEditTracksAlreadyMapsOnlyMediaStreams(string $extension): void
    {
        $this->initialize($extension);
        $applier = new TrackEditApplier(self::createStub(MkvPropEditProcessor::class), self::createStub(MkvMergeProcessor::class), $this->processor, $this->logger, $this->handler, self::trackRecorder(), new TrackLanguageNormalizer(new LanguageUtils()), new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())));
        $entry = new TrackEditEntry(0, $this->file->getRealPath(), $extension, [
            new TrackSpec(0, null, StreamKind::Video, null, new TrackTitleEdit(), []),
            new TrackSpec(1, null, StreamKind::Audio, null, new TrackTitleEdit('set', 'Edited'), []),
            new TrackSpec(2, null, StreamKind::Audio, null, new TrackTitleEdit(), []),
            new TrackSpec(3, null, StreamKind::Text, null, new TrackTitleEdit(), []),
        ], PlanSource::of($this->record));
        $result = $applier->apply($this->file, $entry, $this->record, false)->log($this->handler, __METHOD__);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertCopy($this->file->getEffectivePath(), ['video', 'audio', 'audio', 'subtitle', 'data'], ['Picture', 'Edited', 'Spanish', 'Signs']);
    }

    public function testMovTimecodeSurvivesAlongsideChapters(): void
    {
        $this->initialize('mov', true, true);
        $after = $this->probe($this->copy('titles'));
        $before = $this->probe($this->file->getRealPath());
        self::assertSame($this->chapterValues($before['chapters']), $this->chapterValues($after['chapters']));
        $tags = array_column(array_values(array_filter($this->rows($after['streams']), static fn(array $stream): bool => $stream['codec_type'] === 'data')), 'codec_tag_string');
        sort($tags);
        self::assertSame(['text', 'tmcd'], $tags);
    }

    /**
     * A cut at 2 seconds lands between the keyframes at 1.6 and 3.2, so a split that seeks
     * per part would lose the frames from 2 to 3.2. The segment muxer cuts at 3.2 instead.
     */
    #[DataProvider('containers')]
    public function testSplitPartsHoldTheirOwnChaptersAndEveryFrame(string $extension): void
    {
        $this->initialize($extension, keyframeInterval: 40);
        mkdir($this->root . '/parts');
        $splitter = new MediaSplitter(new SplitSegmentNamer(), $this->runner, $this->handler, $this->logger, ToolPaths::offPath(), FileTransferFactory::sameDevice(), OutputTempPaths::under($this->root . '/parts'), FixedLongNameConfig::policy(), new SplitPartWriter(
            new FfprobeClient($this->runner, $this->handler, ToolPaths::offPath()),
            $this->runner,
            ToolPaths::offPath(),
            TempPathProviderFactory::under($this->root . '/scratch'),
            $this->streamCopy,
            $this->handler,
            $this->logger,
        ), \Tests\Support\ExactCutterFactory::unread(), \Tests\Support\TrackPropertiesFactory::none(), \Tests\Support\KeyframePartLinesFactory::none(), \Tests\Support\LeadingPicturesFactory::none());
        $episodes = [
            ['season' => 'S01', 'number' => 'E01', 'title' => 'Pilot', 'prefix' => 'Show - ', 'middle' => ' - ', 'releaseGroup' => ''],
            ['season' => 'S01', 'number' => 'E02', 'title' => 'Second', 'prefix' => 'Show - ', 'middle' => ' - ', 'releaseGroup' => ''],
        ];
        $result = $splitter->cut($this->file->getRealPath(), [2.0], $episodes, 4.0, new SplitOptions())->log($this->handler, __METHOD__);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(2, $result->getValue());
        $frames = 0;
        $chapters = [];
        foreach ($result->getValue() as $segment) {
            $probe = $this->probe($segment->tempPath);
            self::assertSame(['video', 'audio', 'audio', 'subtitle', 'data'], array_column($this->rows($probe['streams']), 'codec_type'));
            $chapters[] = array_column($this->chapterValues($probe['chapters']), 'title');
            $packets = array_values(array_filter(explode("\n", trim($this->command(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'packet=flags', '-of', 'csv=p=0', $segment->tempPath])))));
            self::assertSame(['Picture', 'English', 'Spanish', 'Signs'], $this->titlesOf($segment->tempPath));
            self::assertStringStartsWith('K', $packets[0]);
            $frames += count($packets);
        }
        self::assertSame(100, $frames);
        self::assertSame([['Opening', 'Ending'], ['Ending']], $chapters);
    }

    private static function trackRecorder(): TrackPropertyRecorder
    {
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));

        return $recorder;
    }
}
