<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Staging\StagedCopyVideos;
use App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;

/**
 * A run of Edit Subtitle Tracks in Staged Files names each copy it takes by the video the copy belongs to,
 * which its plan names, and a run of any other task reads nothing.
 */
final class StagedCopyVideosTest extends TestCase
{
    private const string COPY = '/media/Shows/Show (2020)/Season 01/.tmp/.Show - S01E08.101188f8.mkv';

    private const string VIDEO = '/media/Shows/Show (2020)/Season 01/Show - S01E08.mkv';

    public function testACopyIsNamedByTheVideoItsPlanNames(): void
    {
        $videos = $this->videos([12 => self::VIDEO]);

        self::assertSame([PathNormalizer::onDiskKey(self::COPY) => self::VIDEO], $videos->ofJob(self::runOf(7, self::editKey(), [self::COPY => 12])));
    }

    public function testRunsOfOtherTasksAndVideosThatCannotBeFoundAreLeftOut(): void
    {
        $other = '/media/Shows/Show (2020)/Season 01/.tmp/.Show - S01E09.0a1b2c3d.mkv';
        $videos = $this->videos([12 => self::VIDEO]);

        $found = $videos->ofJobs([
            self::runOf(1, 'aaaaaaaa', [self::COPY => 12]),
            self::runOf(2, self::editKey(), [self::COPY => 12, $other => 13]),
        ]);

        self::assertSame([2 => [PathNormalizer::onDiskKey(self::COPY) => self::VIDEO]], $found);
    }

    public function testAReadThatFailsNamesNoVideo(): void
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFilePathsByIds')->willReturn(Result::databaseFailure('locked'));
        $logger = FileTransferFactory::silentLogger();

        $videos = new StagedCopyVideos(new TaskRegistry(), $files, new ResultHandler($logger), $logger);

        self::assertSame([], $videos->ofJob(self::runOf(7, self::editKey(), [self::COPY => 12])));
    }

    /** @param array<int, string> $paths */
    private function videos(array $paths): StagedCopyVideos
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFilePathsByIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray(array_filter($paths, static fn(int $id): bool => in_array($id, $ids, true), ARRAY_FILTER_USE_KEY)));
        $logger = FileTransferFactory::silentLogger();

        return new StagedCopyVideos(new TaskRegistry(), $files, new ResultHandler($logger), $logger);
    }

    private static function editKey(): string
    {
        return (new TaskRegistry())->keyFor(EditSubtitleTracksInStagedFiles::class);
    }

    /** @param array<string, int> $copies the video of each copy the plan names */
    private static function runOf(int $id, string $taskKey, array $copies): TaskJob
    {
        $entries = [];
        foreach ($copies as $path => $videoId) {
            $entries[] = ['staged_id' => 40 + $videoId, 'video_id' => $videoId, 'path' => $path, 'fingerprint' => ['size' => 1, 'mtime' => 1], 'tracks' => []];
        }

        return TaskJob::fromRow([
            'id' => $id,
            'task_key' => $taskKey,
            'has_plan' => 1,
            'target_paths_json' => json_encode(array_keys($copies)),
            'plan_json' => json_encode(['version' => 1, 'entries' => $entries]),
        ])->getValue();
    }
}
