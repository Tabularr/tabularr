<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Audio;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Audio\FixIncompatibleAac;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/** The search query keeps every video with a 6-channel AAC track the per-file check re-encodes. */
final class FixIncompatibleAacSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    private const array FORMATS = ['AAC', 'aac', 'E-AC-3', null];

    private const array CHANNELS = [6, 2, 8, null];

    private const array LAYOUTS = ['L R C Cb Lb Rb', 'l r c cb lb rb', 'C L R Ls Rs LFE', '', null];

    /** @var array<string, int> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
        foreach (self::FORMATS as $format) {
            foreach (self::CHANNELS as $channels) {
                foreach (self::LAYOUTS as $layout) {
                    $name = var_export($format, true) . ' ' . var_export($channels, true) . ' ' . var_export($layout, true);
                    $this->files[$name] = $this->seedVideo([[$format, $channels, $layout]]);
                    $this->files['stereo then ' . $name] = $this->seedVideo([['AAC', 2, 'L R'], [$format, $channels, $layout]]);
                }
            }
        }
        $this->files['no audio'] = $this->seedVideo([]);
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function options(): iterable
    {
        yield 'defaults' => [[]];
        yield 'the standard layout' => [['channel_layouts' => ['C L R Ls Rs LFE']]];
        yield 'both layouts as text' => [['channel_layouts' => 'L R C Cb Lb Rb, C L R Ls Rs LFE']];
        yield 'a lowercase layout' => [['channel_layouts' => ['l r c cb lb rb']]];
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
            'No 6-channel AAC track uses an incompatible layout',
        );

        self::assertGreaterThan(0, $counts['acted']);
        self::assertSame($counts['acted'], $counts['selected']);
    }

    public function testNoLayoutsSelectsNothing(): void
    {
        self::assertSame([], $this->prefilterSelection($this->task(['channel_layouts' => []])->getSearchQuery()));
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task([])->getDefaultSearchMode());
    }

    /** @param list<array{0: ?string, 1: ?int, 2: ?string}> $tracks */
    private function seedVideo(array $tracks): int
    {
        return $this->seedPrefilterFile('Video ' . count($this->files) . '.mkv', static function (int $id) use ($tracks): MediaInfoRecord {
            $audio = [];
            foreach ($tracks as $order => [$format, $channels, $layout]) {
                $audio[] = new MediaInfoAudio(mediaFileId: $id, streamOrder: $order + 1, trackId: $order + 2, format: $format, channels: $channels, channelLayout: $layout);
            }

            return new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: $id), audioTracks: $audio);
        });
    }

    /** @param array<string, mixed> $options */
    private function task(array $options): FixIncompatibleAac
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $logger = self::createStub(LoggerInterface::class);

        return new FixIncompatibleAac(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->prefilterMediaInfoService(),
            self::createStub(FfmpegProcessor::class),
            self::createStub(TaskRunFileFactory::class),
            $taskOptions,
            LiveFileQueryFactory::create(),
        );
    }
}
