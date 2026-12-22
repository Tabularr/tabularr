<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEffect;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\TaskLabels;
use PHPUnit\Framework\TestCase;

/**
 * The user tasks Run Task labels Removes Tracks and Removes Files, held as lists so a change is a
 * reviewed diff, and the code each label must follow.
 *
 * Each label comes from the task's own declaration, removesTracks for the one and removesFiles or
 * takesFilesOut for the other, never from a list of names, so a new task gets its label from what
 * it declares. These lists only read the result back. See docs/TASK_ENGINE.md "Task labels".
 */
final class TaskRemovalLabelsInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /**
     * The tasks whose run can leave a video without some of the tracks it had: the track removals,
     * Edit Tracks, the conversions that put their SRT track in the place of the track they read,
     * and Convert to MP4, whose Drop Tracks leaves out the subtitles MP4 cannot hold.
     */
    private const array REMOVES_TRACKS = [
        'ConvertAssToSrt',
        'ConvertImageBasedSubtitlesToSrtFiles',
        'ConvertImageBasedSubtitlesToSrtTracks',
        'ConvertToMp4',
        'ConvertVttToSrt',
        'EditTracks',
        'RemoveAudioTracks',
        'RemoveImageTracks',
        'RemoveNonEnglishAudio',
        'RemoveNonEnglishSubtitles',
        'RemoveSubtitleTracks',
    ];

    /**
     * The tasks whose run can take a file or a folder out of the library with nothing in its place
     * under its name: those that remove the files they are given, those that send another file to
     * the trash, those whose new version replaces the original under another name, as a conversion
     * to MKV or an edit that converts to MKV does, and the one that removes empty folders.
     */
    private const array REMOVES_FILES = [
        'ConvertSubtitles',
        'ConvertToMkv',
        'ConvertToMp4',
        'CoverBurnedInSubtitles',
        'DeleteTitle',
        'EditTracks',
        'EmbedSubtitles',
        'ExportArtwork',
        'JoinVideoParts',
        'MoveToTrash',
        'RemoveEmptyTitleFolders',
        'RemoveReleaseLeftoverFiles',
        'SplitMultiEpisodeFile',
    ];

    /** A trash output a task names in its code, which takes a file out of the library with nothing in its place. */
    private const string TRASH_OUTPUT = '/OutputKind::(?:Trash|TrashConsumed|TrashJoined)\b/';

    /** The code of a task that removes tracks from a video. */
    private const string REMOVES_A_TRACK = '/\bextends AbstractTrackRemovalTask\b|\bTrackRemovalWriter\b/';

    public function testOnlyTheListedTasksRemoveTracks(): void
    {
        $declared = array_keys(array_filter($this->definitions(), static fn(TaskDefinition $definition): bool => $definition->removesTracks()));
        sort($declared);

        self::assertSame(self::REMOVES_TRACKS, $declared);
    }

    /**
     * The tasks whose run puts SRT in the place of the subtitle tracks it takes out, which Run Task
     * labels Replaces Tracks rather than Removes Tracks, each with the kind of SRT it writes.
     */
    private const array REPLACES_TRACKS = [
        'ConvertAssToSrt' => 'Takes the ASS subtitle tracks it converts out of the video, puts SRT tracks in their place, and keeps the original video in the trash.',
        'ConvertImageBasedSubtitlesToSrtFiles' => 'Takes the image-based subtitle tracks it reads out of the video, puts SRT files beside the video in their place, and keeps the original video in the trash.',
        'ConvertImageBasedSubtitlesToSrtTracks' => 'Takes the image-based subtitle tracks it reads out of the video, puts SRT tracks in their place, and keeps the original video in the trash.',
        'ConvertVttToSrt' => 'Takes the VTT subtitle tracks it converts out of the video, puts SRT tracks in their place, and keeps the original video in the trash.',
    ];

    /** A Convert task puts SRT where the tracks it takes out were, so its label says Replaces Tracks, with what goes in their place. */
    public function testAConvertTaskShowsReplacesTracksAndNotRemovesTracks(): void
    {
        $shown = [];
        foreach ($this->definitions() as $task => $definition) {
            foreach (TaskLabels::of($definition) as $label) {
                if ($label['text'] === TaskLabels::REPLACES_TRACKS) {
                    self::assertSame(BadgeTone::Danger->value, $label['tone']);
                    $shown[$task] = $label['title'];
                }
                if ($label['text'] === TaskLabels::REMOVES_TRACKS) {
                    self::assertArrayNotHasKey($task, self::REPLACES_TRACKS, $task . ' puts SRT in the place of the tracks, so it replaces them.');
                }
            }
        }
        ksort($shown);

        self::assertSame(self::REPLACES_TRACKS, $shown);
    }

    public function testOnlyTheListedTasksRemoveFiles(): void
    {
        $declared = array_keys(array_filter($this->definitions(), static fn(TaskDefinition $definition): bool => $definition->takesFilesOut()));
        sort($declared);

        self::assertSame(self::REMOVES_FILES, $declared);
    }

    /** A task that removes tracks through the shared removal code shows Removes Tracks or Replaces Tracks, so a new one cannot leave it out. */
    public function testATaskThatRemovesTracksShowsTheRemovesTracksLabel(): void
    {
        $definitions = $this->definitions();
        $unlabeled = [];
        foreach ($this->sourcesMatching(self::REMOVES_A_TRACK) as $task) {
            $texts = array_column(TaskLabels::of($definitions[$task]), 'text');
            if (!in_array(TaskLabels::REMOVES_TRACKS, $texts, true) && !in_array(TaskLabels::REPLACES_TRACKS, $texts, true)) {
                $unlabeled[] = $task;
            }
        }

        self::assertSame([], $unlabeled, 'These tasks remove tracks, so they declare removesTracks and Run Task labels them Removes Tracks, or Replaces Tracks when they put something in their place.');
    }

    /**
     * A task whose code names a trash output shows the label, so a new one cannot leave it out. A
     * task whose effect says it deletes only files Tabularr wrote takes no file of the library out,
     * so it shows the effect alone.
     */
    public function testATaskThatNamesATrashOutputShowsTheRemovesFilesLabel(): void
    {
        $definitions = $this->definitions();
        $unlabeled = [];
        foreach ($this->sourcesMatching(self::TRASH_OUTPUT) as $task) {
            if ($definitions[$task]->effect() !== TaskEffect::RemovesFiles && !in_array(TaskLabels::REMOVES_FILES, array_column(TaskLabels::of($definitions[$task]), 'text'), true)) {
                $unlabeled[] = $task;
            }
        }

        self::assertSame([], $unlabeled, 'These tasks send files to the trash with nothing in their place, so they declare takesFilesOut and Run Task labels them Removes Files.');
    }

    /** Both labels are in the danger tone, right after the effect, and the Irreversible effect takes the same tone, so no label looks riskier than it. */
    public function testTheLabelsAreInTheDangerToneBesideTheEffect(): void
    {
        $definitions = $this->definitions();
        $labels = TaskLabels::of($definitions['EditTracks']);

        self::assertSame(['Modifies', TaskLabels::REMOVES_TRACKS, TaskLabels::REMOVES_FILES], array_slice(array_column($labels, 'text'), 0, 3));
        self::assertSame([BadgeTone::Danger->value, BadgeTone::Danger->value], array_slice(array_column($labels, 'tone'), 1, 2));
    }

    /**
     * The short names of the task classes whose source matches a pattern.
     *
     * @return list<string>
     */
    private function sourcesMatching(string $pattern): array
    {
        $found = [];
        foreach ((array) glob(self::USER_TASK_DIR . '/*/*.php') as $file) {
            $source = (string) file_get_contents((string) $file);
            if (str_contains($source, '#[Task(') && preg_match($pattern, $source) === 1) {
                $found[] = basename((string) $file, '.php');
            }
        }
        self::assertNotSame([], $found, 'the scan must find the tasks the pattern names');

        return $found;
    }

    /** @return array<string, TaskDefinition> */
    private function definitions(): array
    {
        $scanner = new TaskClassScanner();
        $definitions = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute === null) {
                continue;
            }
            $definitions[substr($class, (int) strrpos($class, '\\') + 1)] = TaskRegistry::fromAttribute($class, $attribute);
        }

        self::assertNotEmpty($definitions, 'the task scan must find the user tasks');

        return $definitions;
    }
}
