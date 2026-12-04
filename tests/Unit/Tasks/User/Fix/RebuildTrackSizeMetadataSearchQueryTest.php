<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RebuildTrackSizeMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/** The search query keeps every video whose stored stream sizes the per-file check refuses. */
final class RebuildTrackSizeMetadataSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    private const int FILE_SIZE = 100000;

    /** Video sizes on and around the 2.5% and 10% bounds of a 100,000-byte file. */
    private const array VIDEO = [null, 0, 50000, 89000, 90000, 95000, 95500, 97500, 98000, 100500, 102500, 103000];

    /** @var array<string, int> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
        $texts = [
            'no text' => [],
            'zlib PGS' => [['S_HDMV/PGS', 4000, ['MuxingMode' => 'zlib']]],
            'whole PGS' => [['S_HDMV/PGS', 4000, []]],
            'zlib VobSub' => [['S_VOBSUB', 4000, ['MuxingMode' => 'zlib']]],
            'unsized PGS and SRT' => [['S_HDMV/PGS', null, ['MuxingMode' => 'zlib']], ['S_TEXT/UTF8', 2000, []]],
        ];
        foreach ([null, 500] as $general) {
            foreach (self::VIDEO as $video) {
                foreach ([null, 2000] as $audio) {
                    foreach ($texts as $textName => $text) {
                        $name = 'general ' . var_export($general, true) . ' video ' . var_export($video, true) . ' audio ' . var_export($audio, true) . ' ' . $textName;
                        $this->files[$name] = $this->seedVideo($general, $video, $audio, $text, self::FILE_SIZE);
                    }
                }
            }
        }
        $this->files['MediaInfo of an older size'] = $this->seedVideo(null, 100000, null, [], 90000);
        $this->files['no video track'] = $this->seedPrefilterFile('No Video.mkv', static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, sourceSize: self::FILE_SIZE, streamSize: 100000),
        ));
        foreach ($this->files as $id) {
            self::writeFileOfSize($this->prefilterFilePath($id), self::FILE_SIZE);
        }
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function options(): iterable
    {
        yield 'defaults' => [[]];
        yield 'ten percent' => [['size_diff_ratio' => 0.1]];
        yield 'no tolerance' => [['size_diff_ratio' => 0.0]];
        yield 'rebuild the container' => [['force_remux' => true, 'size_diff_ratio' => 0.04]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('options')]
    public function testTheQueryKeepsEveryVideoTheCheckActsOn(array $options): void
    {
        $task = $this->task($options);

        $counts = $this->assertQueryKeepsEveryActedOnFile(
            $task->getSearchQuery(),
            $this->files,
            static fn(string $path) => $task->processItem(new TaskRunFile($path)),
            'The track sizes are already right',
        );

        self::assertGreaterThan(0, $counts['acted']);
    }

    public function testTheQueryLeavesOutAVideoWhoseSizesAddUp(): void
    {
        $selected = $this->prefilterSelection($this->task([])->getSearchQuery());

        self::assertSame([false, false, true, true], [
            in_array($this->prefilterFilePath($this->files['general NULL video 98000 audio NULL no text']), $selected, true),
            in_array($this->prefilterFilePath($this->files['general 500 video 95500 audio 2000 zlib PGS']), $selected, true),
            in_array($this->prefilterFilePath($this->files['general NULL video 95500 audio NULL zlib PGS']), $selected, true),
            in_array($this->prefilterFilePath($this->files['MediaInfo of an older size']), $selected, true),
        ]);
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task([])->getDefaultSearchMode());
    }

    /** @param list<array{0: string, 1: ?int, 2: array<string, mixed>}> $text */
    private function seedVideo(?int $general, ?int $video, ?int $audio, array $text, int $readSize): int
    {
        return $this->seedPrefilterFile('Video ' . count($this->files) . '.mkv', static function (int $id) use ($general, $video, $audio, $text, $readSize): MediaInfoRecord {
            $textTracks = [];
            foreach ($text as [$codec, $size, $misc]) {
                $textTracks[] = new MediaInfoText(mediaFileId: $id, codecId: $codec, streamSize: $size, misc: $misc);
            }

            return new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $id, sourceSize: $readSize, streamSize: $general),
                videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'HEVC', streamSize: $video)],
                audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC', streamSize: $audio)],
                textTracks: $textTracks,
            );
        }, self::FILE_SIZE);
    }

    /** @param int<0, max> $size */
    private static function writeFileOfSize(string $path, int $size): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, $size);
        fclose($handle);
    }

    /** @param array<string, mixed> $options */
    private function task(array $options): RebuildTrackSizeMetadata
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $logger = self::createStub(LoggerInterface::class);

        return new RebuildTrackSizeMetadata(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->prefilterMediaInfoService(),
            self::createStub(RemuxProcessorResolver::class),
            new MediaInfoAnalyzer(),
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(TaskRunFileFactory::class),
            $taskOptions,
            LiveFileQueryFactory::create(),
        );
    }
}
