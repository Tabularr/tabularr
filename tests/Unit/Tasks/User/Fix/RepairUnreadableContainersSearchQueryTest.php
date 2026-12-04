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
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Fix\RepairUnreadableContainers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/** The search query keeps every video MediaInfo stored no audio or no video track for. */
final class RepairUnreadableContainersSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    /** @var array<string, int> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
        foreach ([0, 1, 2] as $videos) {
            foreach ([0, 1, 2] as $audios) {
                foreach ([false, true] as $text) {
                    $name = "{$videos} video {$audios} audio" . ($text ? ' and text' : '');
                    $this->files[$name] = $this->seedPrefilterFile(count($this->files) . '.mkv', static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
                        general: new MediaInfoGeneral(mediaFileId: $id),
                        videoTracks: array_fill(0, $videos, new MediaInfoVideo(mediaFileId: $id, format: 'HEVC')),
                        audioTracks: array_fill(0, $audios, new MediaInfoAudio(mediaFileId: $id, format: 'AAC')),
                        textTracks: $text ? [new MediaInfoText(mediaFileId: $id, format: 'UTF-8')] : [],
                    ));
                }
            }
        }
        $this->files['unreadable verdict'] = $this->seedPrefilterFile('Unreadable.mkv', static fn(int $id): MediaInfoRecord => (new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id, sourceMtime: 1748000000, sourceSize: 100000),
        ))->withUnreadableMarker());
        $this->files['no record'] = $this->seedPrefilterFile('No Record.mkv', null);
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function options(): iterable
    {
        yield 'report only' => [[]];
        yield 'rebuild' => [['force_remux' => true]];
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
            'The file has audio and video tracks',
        );

        self::assertSame($counts['acted'], $counts['selected']);
        self::assertLessThan(count($this->files), $counts['selected']);
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task([])->getDefaultSearchMode());
    }

    /** @param array<string, mixed> $options */
    private function task(array $options): RepairUnreadableContainers
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $logger = self::createStub(LoggerInterface::class);

        return new RepairUnreadableContainers(
            $config,
            $logger,
            new ResultHandler($logger),
            new RemuxProcessorResolver(self::createStub(MkvMergeProcessor::class), self::createStub(FfmpegProcessor::class)),
            $this->prefilterMediaInfoService(),
            self::createStub(TaskRunFileFactory::class),
            $taskOptions,
            LiveFileQueryFactory::create(),
        );
    }
}
