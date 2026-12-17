<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch;

use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Audio\ExtractAudio;
use App\Tasks\User\Audio\FixAudioDelay;
use App\Tasks\User\Audio\RemoveAudioTracks;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Fix\RebuildFrameCountMetadata;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Rename\RenameFromTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tasks that act on a file by a field a fast MediaInfo read can get wrong, and the fields
 * each one names. docs/MEDIAINFO_PARSE_SPEED.md "Tasks that need Detailed MediaInfo" lists the
 * same tasks, so a task that starts to read such a field is added in both places.
 */
final class DetailedMediaInfoTaskNeedsTest extends TestCase
{
    public function testTheseAreTheTasksThatCheckAFilesDetailedMediaInfo(): void
    {
        $root = dirname(__DIR__, 4) . '/src/Tasks/User';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\Tasks\\User\\' . str_replace('/', '\\', substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $root)) + 1, -4));
            if (class_exists($class) && is_subclass_of($class, UsesDetailedMediaInfoInterface::class)) {
                $found[] = $class;
            }
        }
        sort($found);

        self::assertSame([
            ExtractAudio::class,
            RemoveAudioTracks::class,
            EditTracks::class,
            \App\Tasks\User\Convert\NameTracksFromMediaInfo::class,
            RebuildFrameCountMetadata::class,
            RenameFiles::class,
            RenameFromMediaInfo::class,
            RenameFromTemplate::class,
        ], $found);
    }

    /**
     * Fix Audio Sync Delay acts by each audio track's delay, which a fast read can leave empty,
     * and makes no file wait for it, because it reads such a file in detail itself, in memory,
     * when it reaches the file, which FixAudioDelayFastReadTest holds.
     */
    public function testFixAudioSyncDelayReadsAFileItselfAndMakesNoFileWait(): void
    {
        self::assertFalse(is_subclass_of(FixAudioDelay::class, UsesDetailedMediaInfoInterface::class));
    }

    /** @return iterable<string, array{class-string<UsesDetailedMediaInfoInterface>, list<DetailedMediaInfoField>}> */
    public static function tasksWithOneNeed(): iterable
    {
        yield 'Rebuild Frame Count Metadata reads the frame count' => [RebuildFrameCountMetadata::class, [DetailedMediaInfoField::VideoFrameCount]];
        yield 'Edit Tracks can pick, sort, or title a track by each of these' => [EditTracks::class, [
            DetailedMediaInfoField::AudioFormat,
            DetailedMediaInfoField::AudioChannelLayout,
            DetailedMediaInfoField::AudioBitRate,
            DetailedMediaInfoField::AudioServiceKind,
            DetailedMediaInfoField::VideoHdrFormat,
        ]];
    }

    /**
     * @param class-string<UsesDetailedMediaInfoInterface> $class
     * @param list<DetailedMediaInfoField> $fields
     */
    #[DataProvider('tasksWithOneNeed')]
    public function testATaskNamesTheFieldsItActsBy(string $class, array $fields): void
    {
        $need = $this->bare($class)->detailedMediaInfoNeed(new TaskRunFile('/media/Films/A (2020)/A.mkv'));

        self::assertSame($fields, $need->fields);
        self::assertFalse($need->firstTracksOnly, 'The task reads every track of the kind.');
    }

    public function testRenameFromMediaInfoNeedsTheAudioFormatOnlyWhileItUpdatesTheAudioTag(): void
    {
        self::assertSame([DetailedMediaInfoField::AudioFormat], $this->renameFromMediaInfo(['update_audio_tag' => true])->fields);
        self::assertTrue($this->renameFromMediaInfo(['update_audio_tag' => false])->isEmpty());
    }

    /**
     * Remove Audio Tracks picks the tracks it deletes by codec and by role, which a fast read can
     * leave unknown, such as a DTS-HD Master Audio track stored as DTS or a commentary track whose
     * service kind is empty, so it names those fields while an option of the run tests them, and
     * none for a run by language or channels alone.
     *
     * @return iterable<string, array{array<string, mixed>, list<DetailedMediaInfoField>}>
     */
    public static function audioTrackOptions(): iterable
    {
        yield 'languages only' => [['languages_to_keep' => ['en']], []];
        yield 'channels only' => [['max_channels' => 6], []];
        yield 'codecs to remove' => [['codecs_to_remove' => ['dts-hd ma']], [DetailedMediaInfoField::AudioFormat]];
        yield 'codecs to keep' => [['codecs_to_keep' => ['aac']], [DetailedMediaInfoField::AudioFormat]];
        yield 'commentary' => [['remove_commentary' => true], [DetailedMediaInfoField::AudioServiceKind]];
        yield 'audio description' => [['remove_audio_description' => true], [DetailedMediaInfoField::AudioServiceKind]];
        yield 'an excluded role' => [['excluded_track_roles' => ['commentary']], [DetailedMediaInfoField::AudioServiceKind]];
        yield 'codecs and a role' => [['codecs_to_remove' => ['dts'], 'track_roles' => ['original']], [DetailedMediaInfoField::AudioFormat, DetailedMediaInfoField::AudioServiceKind]];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<DetailedMediaInfoField> $fields
     */
    #[DataProvider('audioTrackOptions')]
    public function testRemoveAudioTracksNamesTheFieldsItsOptionsPickTracksBy(array $options, array $fields): void
    {
        $task = $this->bare(RemoveAudioTracks::class);
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options + ['remove_commentary' => false, 'remove_audio_description' => false]);
        (new \ReflectionProperty(RemoveAudioTracks::class, 'taskRunOptions'))->setValue($task, $runOptions);

        self::assertSame($fields, $task->detailedMediaInfoNeed(new TaskRunFile('/media/Films/A (2020)/A.mkv'))->fields);
    }

    /**
     * Extract Audio leaves out a track by its codec, and by its role while Extract Commentary
     * Tracks is off, which it is by default, so a fast-read file waits while either test runs.
     *
     * @return iterable<string, array{array<string, mixed>, list<DetailedMediaInfoField>}>
     */
    public static function extractAudioOptions(): iterable
    {
        yield 'every track, commentary included' => [['commentary_tracks' => true], []];
        yield 'commentary left out' => [['commentary_tracks' => false], [DetailedMediaInfoField::AudioServiceKind]];
        yield 'codecs' => [['commentary_tracks' => true, 'audio_codecs' => ['truehd']], [DetailedMediaInfoField::AudioFormat]];
        yield 'a required role' => [['commentary_tracks' => true, 'track_roles' => ['original']], [DetailedMediaInfoField::AudioServiceKind]];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<DetailedMediaInfoField> $fields
     */
    #[DataProvider('extractAudioOptions')]
    public function testExtractAudioNamesTheFieldsItsOptionsPickTracksBy(array $options, array $fields): void
    {
        $task = $this->bare(ExtractAudio::class);
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        (new \ReflectionProperty(\App\Tasks\Extraction\AbstractTrackExtractionTask::class, 'taskOptions'))->setValue($task, $runOptions);

        self::assertSame($fields, $task->detailedMediaInfoNeed(new TaskRunFile('/media/Films/A (2020)/A.mkv'))->fields);
    }

    /** @param array<string, mixed> $options */
    private function renameFromMediaInfo(array $options): DetailedMediaInfoNeed
    {
        $task = $this->bare(RenameFromMediaInfo::class);
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        (new \ReflectionProperty(RenameFromMediaInfo::class, 'taskRunOptions'))->setValue($task, $runOptions);

        return $task->detailedMediaInfoNeed(new TaskRunFile('/media/Films/A (2020)/A.mkv'));
    }

    /**
     * The task without its collaborators, which the need of these tasks never reads.
     *
     * @template T of UsesDetailedMediaInfoInterface
     * @param class-string<T> $class
     * @return T
     */
    private function bare(string $class): UsesDetailedMediaInfoInterface
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
