<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Execution\EditDryRunOptions;
use App\Tasks\Execution\EditorAdjustment;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Subtitles\ConvertEmbeddedPictureSubtitlesToSrtFiles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Subtitles\WaitingTracks;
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

    /**
     * Subtitle files read from a video's picture tracks wait beside it and open themselves in the
     * Edit step, every one from the Outputs header and only the one asked for from its own row.
     */
    public function testNewSubtitleFilesBesideAVideoOpenThemselvesAndOneOpensAlone(): void
    {
        $row = new StagedOutput(4, 3, TaskKeys::of(ConvertEmbeddedPictureSubtitlesToSrtFiles::class), 40, '/tv/Show/Show S01E01.mkv', 8, 1, [
            new StagedFile('/tv/Show/.tmp/Show S01E01.1a2b3c4d.srt', '/tv/Show/Show S01E01.en.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
            new StagedFile('/tv/Show/.tmp/Show S01E01.9f8e7d6c.srt', '/tv/Show/Show S01E01.es.srt', StagedFileRole::Beside, OutputKind::AddIndependent),
        ], 4, '2026-12-01 10:00:00');

        $every = self::assertSucceeded($this->adjustment($row, [])->forStaged(4));
        $one = self::assertSucceeded($this->adjustment($row, [])->forStaged(4, 1));

        self::assertSame('edit', $every['step']);
        self::assertSame(['external:40:/tv/Show/.tmp/Show S01E01.1a2b3c4d.srt', 'external:40:/tv/Show/.tmp/Show S01E01.9f8e7d6c.srt'], $every['opened_keys']);
        self::assertSame(['external:40:/tv/Show/.tmp/Show S01E01.9f8e7d6c.srt'], $one['opened_keys']);
        self::assertTrue(EditorAdjustment::opensWaitingFile($row, $row->files[1]));
    }

    public function testARetimeAgainstTheAudioOpensSyncToAudio(): void
    {
        $speech = self::assertSucceeded($this->adjustment($this->row(SyncSubtitleFiles::class, '/tv/Show/a.en.srt'), ['sync_method' => 'speech'])->forStaged(4));
        $offset = self::assertSucceeded($this->adjustment($this->row(SyncSubtitleFiles::class, '/tv/Show/a.en.srt'), ['sync_method' => 'offset'])->forStaged(4));

        self::assertSame('speech', $speech['step']);
        self::assertSame('sync', $offset['step']);
    }

    /**
     * Open in Edit Tracks opens Edit Tracks on the original video with the presets of the run that
     * staged it and the run's plan for that file, so the dialog shows the edit the output holds,
     * and says when a preset of the run is gone.
     */
    public function testAnEditTracksOutputOpensEditTracksWithTheRunsPresetsAndPlan(): void
    {
        $entry = ['media_file_id' => 40, 'path' => '/tv/Show/Show S01E01.mkv', 'container' => 'mkv', 'tracks' => [['source_stream_order' => 0]]];
        $opening = self::assertSucceeded($this->adjustment(
            $this->row(EditTracks::class, '/tv/Show/Show S01E01.mkv'),
            ['convert_to_mkv' => true],
            ['version' => 2, 'entries' => [['media_file_id' => 41, 'path' => '/tv/Show/Show S01E02.mkv'], $entry]],
            ['ids' => [5, 7], 'unmatched' => 1],
        )->forStaged(4));

        self::assertSame('track-editor', $opening['editor']);
        self::assertSame([40], $opening['video_ids']);
        self::assertSame([5, 7], $opening['preset_ids']);
        self::assertSame($entry, $opening['plan_entry']);
        self::assertSame('A preset the staging run used was changed or deleted since, so it is not chosen.', $opening['notice']);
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

    /**
     * A track a run wrote into a copy that waits in Staged Files opens Edit Subtitles at the Edit
     * step with that track alone checked, on its video, and the Apply replaces no staged output,
     * because it writes into the copy. A track the copy does not list, or a row that is gone, says why.
     */
    public function testATrackOfAWaitingCopyOpensAtTheEditStepOnItself(): void
    {
        $copy = '/tv/Show/Season 01/.tmp/Show S01E01.mkv';
        $track = new WaitingVideoTrack(4, 40, '/tv/Show/Season 01/Show S01E01.mkv', $copy, 2, 'Signs', 'eng', 'en', 'ass', false, false, new SourceFingerprint(10, 1));
        $adjustment = $this->adjustment($this->row(FixSubtitleFiles::class, '/tv/Show/Season 01/Show S01E01.mkv'), [], tracks: [$track]);

        $opening = self::assertSucceeded($adjustment->forStagedTrack(4, 2));

        self::assertSame(['edit', [40], ['staged:40:4:track:2'], [], '', false], [$opening['step'], $opening['video_ids'], $opening['opened_keys'], $opening['options'], $opening['folder'], $opening['replaces']]);
        self::assertSame("This track is no longer in the copy that waits in \u{2061}Staged Files\u{2062}.", $adjustment->forStagedTrack(4, 3)->getMessage());
    }

    /** @param class-string $task */
    private function row(string $task, string $source): StagedOutput
    {
        return new StagedOutput(4, 3, TaskKeys::of($task), 40, $source, 8, 1, [], 4, '2026-12-01 10:00:00', FileReport::summary('Fixed'));
    }

    /**
     * @param array<string, mixed>|null $options the staging run's options, or null when the run is gone
     * @param array<string, mixed> $plan the staging run's plan
     * @param array{ids: list<int>, unmatched: int} $presets the Edit Tracks presets of the run
     * @param list<WaitingVideoTrack> $tracks the tracks of copies that wait in Staged Files
     */
    private function adjustment(StagedOutput $row, ?array $options, array $plan = [], array $presets = ['ids' => [], 'unmatched' => 0], array $tracks = []): EditorAdjustment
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
                'plan_json' => $plan === [] ? null : json_encode($plan),
            ]))));
        $dryRunOptions = self::createStub(EditDryRunOptions::class);
        $dryRunOptions->method('presetsOf')->willReturn(Result::successWithArray($presets));
        // A subtitle file opens without reading the tracks of a video, so the inventory, which
        // reads the library database, is never asked here.
        $inventory = new \ReflectionClass(SubtitleInventoryService::class)->newInstanceWithoutConstructor();

        return new EditorAdjustment($staged, $jobs, new TaskRegistry(), $inventory, $dryRunOptions, self::createStub(ResultHandler::class), new WaitingTracks($tracks));
    }
}
