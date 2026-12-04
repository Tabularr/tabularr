<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackRemoval\ImageTrackRemovalPlan;
use App\Tasks\TrackRemoval\ImageTrackRemovalSelection;
use App\Tasks\User\Convert\RemoveImageTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/** The search query keeps every rewritable video whose stored tracks hint at a still image. */
final class RemoveImageTracksSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    private const array FORMATS = ['PNG', ' png ', 'V_MJPEG', 'mjpeg', '0x4D4A5047 "MJPG"', 'V_QUICKTIME', null];

    /** @var array<string, int> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
        foreach (['mkv', 'MP4', 'mov', 'avi', 'mp3'] as $extension) {
            foreach (self::FORMATS as $format) {
                $this->seedVideo("{$extension} second track " . var_export($format, true), $extension, [$format]);
            }
            foreach ([null, 0, 1] as $images) {
                $this->seedVideo("{$extension} image count " . var_export($images, true), $extension, [], imageCount: $images);
            }
            foreach (['Yes', 'yes', 'Yes / Yes', 'No', 7] as $cover) {
                $this->seedVideo("{$extension} cover " . var_export($cover, true), $extension, [], misc: ['Cover' => $cover]);
            }
            foreach (['cover.jpg / font.ttf', '', 0] as $attachments) {
                $this->seedVideo("{$extension} attachments " . var_export($attachments, true), $extension, [], extra: ['Attachments' => $attachments]);
            }
        }
        $this->files['malformed JSON'] = $this->seedVideo('malformed JSON', 'mkv', [], misc: ['Cover' => 'Yes'], extra: ['Attachments' => 'cover.jpg']);
        $this->prefilterDb->exec("UPDATE mediainfo_general_tracks SET misc_json = '{\"Cover\": \"Yes\"', extra_json = '[' WHERE media_file_id = {$this->files['malformed JSON']}");
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function options(): iterable
    {
        yield 'tracks only' => [[]];
        yield 'image attachments too' => [['remove_image_attachments' => true]];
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
            ['The file has no image tracks', 'Image tracks are removed from MKV, MP4, M4V, and MOV files only'],
        );

        self::assertGreaterThan(0, $counts['acted']);
        self::assertLessThan(count($this->files), $counts['selected']);
    }

    public function testAMalformedJsonRowFailsNeitherTheQueryNorItsCheck(): void
    {
        $selected = $this->prefilterSelection($this->task(['remove_image_attachments' => true])->getSearchQuery());

        self::assertNotContains($this->prefilterFilePath($this->files['malformed JSON']), $selected);
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task([])->getDefaultSearchMode());
    }

    /**
     * @param list<?string> $formats Formats of the video tracks after the first, HEVC one.
     * @param array<string, mixed> $misc
     * @param array<string, mixed> $extra
     */
    private function seedVideo(string $name, string $extension, array $formats, ?int $imageCount = null, array $misc = [], array $extra = []): int
    {
        $id = $this->seedPrefilterFile('Video ' . count($this->files) . '.' . $extension, static function (int $id) use ($formats, $imageCount, $misc, $extra): MediaInfoRecord {
            $video = [new MediaInfoVideo(mediaFileId: $id, streamOrder: 0, format: 'HEVC')];
            foreach ($formats as $order => $format) {
                $video[] = new MediaInfoVideo(mediaFileId: $id, streamOrder: $order + 1, format: $format);
            }

            return new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $id, imageCount: $imageCount, extra: $extra, misc: $misc),
                videoTracks: $video,
            );
        });
        $this->files[$name] = $id;

        return $id;
    }

    /** @param array<string, mixed> $options */
    private function task(array $options): RemoveImageTracks
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $logger = self::createStub(LoggerInterface::class);
        $selection = self::createStub(ImageTrackRemovalSelection::class);
        $selection->method('select')->willReturn(Result::successWithObject(new ImageTrackRemovalPlan([1], [], [['text' => 'Track 1 · PNG', 'title' => 'Still image']], true)));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());

        return new RemoveImageTracks(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->prefilterMediaInfoService(),
            $selection,
            self::createStub(TrackRemovalWriter::class),
            $installer,
            $taskOptions,
            LiveFileQueryFactory::create(),
        );
    }
}
