<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\EditorAdjustment;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;

/**
 * Open in Edit Subtitles opens the editor on the original of a staged subtitle, on the step of the
 * task that staged it, with the options of that run, so the preview shows what the task did. A
 * subtitle file opens in its folder by its own ID. A video opens on its embedded text tracks,
 * which the lab check of Clean Embedded Subtitles covers, because the inventory reads the library.
 */
final class EditorAdjustmentTest extends TestCase
{
    use AssertsResults;

    public function testASubtitleFileOpensInItsFolderOnTheStepOfItsTask(): void
    {
        $opening = self::assertSucceeded($this->adjustment(
            $this->row(FixSubtitleFiles::class, '/tv/Show/Season 01/Show S01E01.en.srt'),
            ['fix_music_notes' => false, 'run_all' => true, 'replaces_staged' => [2]],
        )->forStaged(4));

        self::assertSame('edit-subtitles', $opening['editor']);
        self::assertSame('fix', $opening['step']);
        self::assertSame('/tv/Show/Season 01', $opening['folder']);
        self::assertSame([40], $opening['opened_ids']);
        self::assertSame([], $opening['video_ids']);
        // Only the task's own options carry over, so the run's engine keys stay behind.
        self::assertSame(['fix_music_notes' => false], $opening['options']);
    }

    public function testARetimeAgainstTheAudioOpensSyncToAudio(): void
    {
        $speech = self::assertSucceeded($this->adjustment($this->row(SyncSubtitleFiles::class, '/tv/Show/a.en.srt'), ['sync_method' => 'speech'])->forStaged(4));
        $offset = self::assertSucceeded($this->adjustment($this->row(SyncSubtitleFiles::class, '/tv/Show/a.en.srt'), ['sync_method' => 'offset'])->forStaged(4));

        self::assertSame('speech', $speech['step']);
        self::assertSame('sync', $offset['step']);
    }

    public function testATaskWithoutAnEditorIsRefused(): void
    {
        $result = $this->adjustment($this->row(RemoveNonEnglishAudio::class, '/tv/Show/Show S01E01.mkv'), [])->forStaged(4);

        self::assertTrue($result->isFailure());
        self::assertSame('Remove Audio in Other Languages opens no editor on its staged output.', $result->getMessage());
    }

    public function testARowWhoseRunIsNoLongerRecordedSaysSo(): void
    {
        $result = $this->adjustment($this->row(FixSubtitleFiles::class, '/tv/Show/a.en.srt'), null)->forStaged(4);

        self::assertTrue($result->isFailure());
        self::assertSame('The run that staged this file, task run #3, is no longer recorded, so its options are not known.', $result->getMessage());
    }

    /** @param class-string $task */
    private function row(string $task, string $source): StagedOutput
    {
        return new StagedOutput(4, 3, TaskKeys::of($task), 40, $source, 8, 1, [], 4, '2026-12-01 10:00:00', FileReport::summary('Fixed'));
    }

    /** @param array<string, mixed>|null $options the staging run's options, or null when the run is gone */
    private function adjustment(StagedOutput $row, ?array $options): EditorAdjustment
    {
        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('find')->willReturn(Result::successWithNullableObject($row, StagedOutput::class));
        $staged->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn($options === null
            ? Result::fileNotFoundFailure('No such run')
            : Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
                'id' => 3, 'task_key' => $row->taskKey, 'status' => 'completed', 'trigger_source' => 'manual',
                'origin' => 'manual', 'target_paths_json' => json_encode(['/tv']), 'options_json' => json_encode($options),
            ]))));
        // A subtitle file opens without reading the tracks of a video, so the inventory, which
        // reads the library database, is never asked here.
        $inventory = new \ReflectionClass(SubtitleInventoryService::class)->newInstanceWithoutConstructor();

        return new EditorAdjustment($staged, $jobs, new TaskRegistry(), $inventory, self::createStub(ResultHandler::class));
    }
}
