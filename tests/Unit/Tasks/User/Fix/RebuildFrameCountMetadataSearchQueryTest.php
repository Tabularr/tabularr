<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Fix;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\User\Fix\RebuildFrameCountMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/** The search query keeps every MKV whose stored MediaInfo has no frame count. */
final class RebuildFrameCountMetadataSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    /** @var array<string, int> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
        foreach (['mkv', 'MKV', 'mp4', 'avi'] as $extension) {
            foreach ([null, 0, 34000] as $frames) {
                foreach ([null, 34000] as $videoFrames) {
                    $name = "{$extension} general " . var_export($frames, true) . ' video ' . var_export($videoFrames, true);
                    $this->files[$name] = $this->seedPrefilterFile(count($this->files) . '.' . $extension, static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
                        general: new MediaInfoGeneral(mediaFileId: $id, frameCount: $frames),
                        videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'HEVC', frameCount: $videoFrames)],
                        audioTracks: [new MediaInfoAudio(mediaFileId: $id, format: 'AAC')],
                    ));
                }
            }
            $this->files["{$extension} no record"] = $this->seedPrefilterFile('No Record ' . count($this->files) . '.' . $extension, null);
        }
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    public function testTheQueryKeepsEveryVideoTheCheckActsOn(): void
    {
        $task = $this->task();

        $counts = $this->assertQueryKeepsEveryActedOnFile(
            $task->getSearchQuery(),
            $this->files,
            static fn(string $path) => $task->processItem(new TaskRunFile($path)),
            ['The file already records its frame count', 'This task repairs MKV files only'],
        );

        self::assertSame($counts['acted'], $counts['selected']);
        self::assertLessThan(count($this->files), $counts['selected']);
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task()->getDefaultSearchMode());
    }

    private function task(): RebuildFrameCountMetadata
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $logger = self::createStub(LoggerInterface::class);

        return new RebuildFrameCountMetadata(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->prefilterMediaInfoService(),
            self::createStub(MkvMergeProcessor::class),
            new MediaInfoAnalyzer(),
            self::createStub(TaskRunFileFactory::class),
            LiveFileQueryFactory::create(),
        );
    }
}
