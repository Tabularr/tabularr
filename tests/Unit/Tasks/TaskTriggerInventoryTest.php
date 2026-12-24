<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every task's answer to whether a trigger may start it, held as a list by name, so a new task
 * has to answer and a changed answer is a reviewed diff.
 *
 * A trigger runs its task once, unattended, on the files another app just told Tabularr about,
 * so a wrong Yes runs a task that needs a person's judgment of each file on every new file, and
 * a wrong refusal hides one a person needs. Null is the answer of a task no other app may start,
 * which a trigger never offers. The evidence for each answer is in the private notes,
 * verify/fix-task-picks-2026-11-29. See docs/TASK_ENGINE.md "Starting a task from a trigger".
 */
final class TaskTriggerInventoryTest extends TestCase
{
    /** Each task's answer, keyed by its label, and null for a task no other app may start. */
    private const array ANSWERS = [
        'Accept Staged Output'                          => null,
        'Add AC3 Track from DTS or TrueHD'              => Triggerable::Yes,
        'Add Blank Forced Subtitle Tracks'              => Triggerable::Yes,
        'Add Stereo AAC Track'                          => Triggerable::Yes,
        'Add SRT Tracks from ASS or VTT Subtitles'                 => Triggerable::Yes,
        'Add SRT Tracks from Image-Based Subtitles'      => Triggerable::Yes,
        'Convert Image-Based Subtitles to SRT Files'     => Triggerable::Yes,
        'Convert Image-Based Subtitles to SRT Tracks'    => Triggerable::Yes,
        'Mark Commentary Tracks'                        => Triggerable::Yes,
        'Set Languages of Undetermined Audio Tracks'    => Triggerable::Yes,
        'Add Locking Tags'                              => Triggerable::Yes,
        'Add Release Group Tags'                        => Triggerable::Yes,
        'Add Streaming Service Tags'                    => Triggerable::Yes,
        'Add Titles Back to Media Manager'              => Triggerable::UndoesAChoice,
        'Ask Connections to Rescan'                     => Triggerable::Yes,
        'Ask the Subtitle Manager'                      => null,
        'Back Up Database'                              => null,
        'Change Media Location'                         => null,
        'Check Browser Stream Skips'                    => Triggerable::Yes,
        'Check for Updates'                             => null,
        'Check Keyframe Gaps'                           => Triggerable::Yes,
        'Check Actual Subtitle Language'                      => Triggerable::Yes,
        'Check Files Against Checksums'                 => Triggerable::Yes,
        'Check Video Integrity'                         => Triggerable::Yes,
        'Check Video Truncation'                        => Triggerable::Yes,
        'Clean Embedded Subtitles'                      => Triggerable::Yes,
        'Clean Subtitle Files'                          => Triggerable::Yes,
        'Clean Up After Media Manager Upgrades'         => null,
        'Clean Up Tabularr Data'                        => null,
        'Clear Connection Data'                         => null,
        'Compress Update Backups'                       => Triggerable::WorksOnAFixedTarget,
        'Convert ASS Subtitles to SRT Tracks'                   => Triggerable::Yes,
        'Add SRT Files from Image-Based Subtitles' => Triggerable::Yes,
        'Convert VTT Subtitles to SRT Tracks'                   => Triggerable::Yes,
        'Convert Subtitle Files'                        => Triggerable::Yes,
        'Convert to MKV'                                => Triggerable::Yes,
        'Convert to MP4'                                => Triggerable::Yes,
        'Convert Dolby Vision Profile 7 to 8.1'         => Triggerable::Yes,
        'Remove Dolby Vision Layer'                     => Triggerable::Yes,
        'Copy Files'                                    => null,
        'Cover Burned-in Subtitles'                     => Triggerable::NeedsAJudgment,
        'Deep Scan & Update'                            => Triggerable::Yes,
        'Delete Provider Details'                       => null,
        'Delete Title'                                  => null,
        'Edit Tracks'                                   => Triggerable::Yes,
        'Embed Cover Art in Music Files'                => Triggerable::Yes,
        'Embed Subtitles'                               => Triggerable::Yes,
        'Empty Trash'                                   => null,
        'Export Library List'                           => null,
        'Export Support Database'                       => null,
        'Export Support Logs'                           => null,
        'Export Table View as CSV'                           => Triggerable::NeedsItsDialog,
        'Extract Audio'                                 => Triggerable::Yes,
        'Extract Subtitles'                             => Triggerable::Yes,
        'Extract Video'                                 => Triggerable::Yes,
        'Fetch Other Orders'                            => Triggerable::WorksOnAFixedTarget,
        'Find Abnormal Episode Bitrate'                 => Triggerable::Yes,
        'Find Abnormal Episode Duration'                => Triggerable::Yes,
        'Find Abnormal Episode Size'                    => Triggerable::Yes,
        'Find Audio Start Offsets'                      => Triggerable::Yes,
        'Find Mixed Audio Language'                     => Triggerable::Yes,
        'Find Mixed Release Groups'                     => Triggerable::Yes,
        'Find Mixed Resolution'                         => Triggerable::Yes,
        'Find Mixed Streaming Platforms'                => Triggerable::Yes,
        'Find Mixed Video Quality'                      => Triggerable::Yes,
        'Find Renamed Title Folders'                    => Triggerable::Yes,
        'Find Tracks Longer Than Video'                 => Triggerable::Yes,
        'Find Duplicate Episode Files'                  => Triggerable::Yes,
        'Find Duplicate Movie Files'                    => Triggerable::Yes,
        'Find Interlaced Videos'                        => Triggerable::Yes,
        'Find Low Bitrate for Resolution'               => Triggerable::Yes,
        'Find Unrecorded Trash Files'                   => Triggerable::WorksOnAFixedTarget,
        'Find Untracked Episode Files'                  => Triggerable::Yes,
        'Find Upgradable Format Score'                  => Triggerable::Yes,
        'Find Video Start Offsets'                      => Triggerable::Yes,
        'Finish Media Server Reads'                     => null,
        'Finish Restores'                               => null,
        'Finish Stopped Renames'                        => null,
        'Fix AAC 5.1 Channel Layout'                    => Triggerable::Yes,
        'Fix ASS Black Screen'                          => Triggerable::Yes,
        'Fix Audio Sync Delay'                               => Triggerable::Yes,
        'Fix Embedded Subtitles'                        => Triggerable::Yes,
        'Fix IsStreamable'                              => Triggerable::Yes,
        'Fix Subtitle Files'                            => Triggerable::Yes,
        'Edit Embedded Subtitles'                       => null,
        'Edit Subtitle Files'                           => null,
        'Edit Subtitle Tracks in Staged Files'          => null,
        'Get Latest from All Emby Libraries'            => null,
        'Get Latest from All Jellyfin Libraries'        => null,
        'Get Latest from All Plex Libraries'            => null,
        'Get Latest from Emby'                          => Triggerable::Yes,
        'Get Latest from Jellyfin'                      => Triggerable::Yes,
        'Get Latest from Media Managers'                => Triggerable::Yes,
        'Get Latest from NFO Files'                     => Triggerable::Yes,
        'Get Latest from Plex'                          => Triggerable::Yes,
        'Get Latest from TVDB'                       => Triggerable::Yes,
        'Get Latest from TMDB'                          => Triggerable::Yes,
        'Get Recent Changes from Managers and Servers'  => null,
        'Get Recent Changes from Metadata Providers'    => Triggerable::WorksOnAFixedTarget,
        'Import Files'                                  => null,
        'Install External Tools'                        => null,
        'Install Update'                                => null,
        'Join Video Parts'                              => Triggerable::NeedsAJudgment,
        'Library Scan'                                  => Triggerable::Yes,
        'List Library File History'                     => Triggerable::Yes,
        'Lock Titles and Summaries in Media Servers'     => Triggerable::Yes,
        'Look for New Orders'                           => null,
        'Mark New Subtitles as Checked'                 => null,
        'Matcher Calibration'                           => null,
        'Measure Folder Sizes'                          => null,
        'Move Episodes into Season Folders'             => Triggerable::Yes,
        'Move Files'                                    => null,
        'Move to Trash'                                 => null,
        'Optimize Databases'                            => null,
        'Prune History and Logs'                        => null,
        'Purge Scanned Data'                            => null,
        'Name Tracks from MediaInfo'                    => Triggerable::Yes,
        'Re-read Absolute Numbers'                      => Triggerable::Yes,
        'Re-read MediaInfo'                             => Triggerable::Yes,
        'Re-read Release Facts'                         => Triggerable::WorksOnAFixedTarget,
        'Read Audio for Subtitle Checks'                => null,
        'Read Detailed MediaInfo'                       => Triggerable::Yes,
        'Read Missing MediaInfo'                        => null,
        'Read New Subtitles'                            => null,
        'Rebuild Episode Matches'                       => null,
        'Rebuild File Added Dates'                      => Triggerable::WorksOnAFixedTarget,
        'Rebuild Frame Count Metadata'                  => Triggerable::Yes,
        'Rebuild Music Credits'                         => Triggerable::WorksOnAFixedTarget,
        'Rebuild Title Metadata'                        => Triggerable::WorksOnAFixedTarget,
        'Rebuild Track Size Metadata'                   => Triggerable::Yes,
        'Record File Checksums'                         => Triggerable::Yes,
        'Record Trash Drives'                           => null,
        'Record Trash Moves'                            => null,
        'Remove .plexmatch Files'                       => Triggerable::UndoesAChoice,
        'Remove ASS Tags from Embedded SRT'             => Triggerable::Yes,
        'Remove ASS Tags from SRT Files'                => Triggerable::Yes,
        'Remove Audio in Other Languages'               => Triggerable::Yes,
        'Remove Audio Tracks'                           => Triggerable::Yes,
        'Remove Empty Title Folders'                    => Triggerable::Yes,
        'Remove Image Tracks'                           => Triggerable::Yes,
        'Remove Release Leftover Files'                 => Triggerable::NeedsAJudgment,
        'Remove Subtitle Tracks'                        => Triggerable::Yes,
        'Remove Subtitles in Other Languages'           => Triggerable::Yes,
        'Remove Words from Track Titles'                => Triggerable::Yes,
        'Remux'                                         => Triggerable::Yes,
        'Rename Files'                                  => null,
        'Rename Files in Media Manager'                 => Triggerable::Yes,
        'Rename from MediaInfo'                         => Triggerable::Yes,
        'Rename from Template'                          => Triggerable::Yes,
        'Rename Subtitle Files'                         => null,
        'Rename Temporary Episode Titles'               => Triggerable::Yes,
        'Rename Title Folders from Template'            => Triggerable::Yes,
        'Rename Title Folders to Match Media Manager'   => Triggerable::Yes,
        'Rename Files to Episode Order'                       => Triggerable::Yes,
        'Repair Duration Mismatch'                      => Triggerable::Yes,
        'Repair Files Missing Audio or Video'           => Triggerable::Yes,
        'Replace Special Characters in Filenames'       => Triggerable::Yes,
        'Restore Backup Copy'                           => null,
        'Restore File Version'                          => null,
        'Restore Watch History'                         => null,
        'Restore Watch History After Renames'           => null,
        'Retime Embedded Subtitles'                     => Triggerable::NeedsAJudgment,
        'Retime Subtitle Files'                         => Triggerable::NeedsAJudgment,
        'Save Posters'                                  => null,
        'Save Watch History'                            => Triggerable::WorksOnAFixedTarget,
        'Scan & Update'                                 => Triggerable::Yes,
        'Set Audio Languages in Media Manager'          => Triggerable::Yes,
        'Set Episode Order in Media Servers'            => null,
        'Set File Titles from Media Titles'             => Triggerable::Yes,
        'Set Languages of Undetermined Subtitle Files'  => Triggerable::Yes,
        'Set Languages of Undetermined Subtitle Tracks' => Triggerable::Yes,
        'Shorten Long Paths for Windows'                        => Triggerable::Yes,
        'Show Custom Format Score'                      => Triggerable::Yes,
        'Split Multi-Episode Files'                     => Triggerable::NeedsAJudgment,
        'Sync Title Tags'                               => Triggerable::WorksOnAFixedTarget,
        'Trim Embedded Subtitles to Video Duration'     => Triggerable::Yes,
        'Unlock Titles and Summaries in Media Servers'   => Triggerable::UndoesAChoice,
        'Update Library Statistics'                     => null,
        'Upload Files'                                  => null,
        'Upload Subtitles'                              => null,
        'Write .plexmatch Files'                        => Triggerable::Yes,
        'Write Artwork Files'                           => Triggerable::Yes,
        'Write NFO Files'                               => Triggerable::Yes,
        'Write ReplayGain Tags'                         => Triggerable::Yes,
    ];

    public function testEveryTaskGivesTheAnswerThisListHolds(): void
    {
        $answers = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $answers[$definition->getLabel()] = $definition->triggerable()?->name;
        }
        ksort($answers, SORT_STRING | SORT_FLAG_CASE);
        $expected = array_map(static fn(?Triggerable $answer): ?string => $answer?->name, self::ANSWERS);
        ksort($expected, SORT_STRING | SORT_FLAG_CASE);

        self::assertSame(
            $expected,
            $answers,
            'A task was added, renamed, or changed its triggerable answer. Read docs/TASK_ENGINE.md "Starting a task from a trigger", answer for the task, and list it here.',
        );
    }

    public function testATriggerOffersExactlyTheTasksThatAnswerYes(): void
    {
        $offered = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            if ($definition->triggerRefusal() === null) {
                $offered[] = $definition->getLabel();
            }
        }
        sort($offered, SORT_STRING | SORT_FLAG_CASE);
        $yes = array_keys(array_filter(self::ANSWERS, static fn(?Triggerable $answer): bool => $answer === Triggerable::Yes));
        sort($yes, SORT_STRING | SORT_FLAG_CASE);

        self::assertSame($yes, $offered);
    }

    public function testARefusalNamesTheTaskAndItsReason(): void
    {
        $definition = (new TaskRegistry())->get('e4fe9391');

        self::assertNotNull($definition);
        self::assertSame(
            'A trigger cannot start Retime Subtitle Files, because it changes each file by a judgment a person makes about that file, such as how far to move its subtitles or where to split it.',
            $definition->triggerRefusal(),
        );
    }

    /**
     * A task that works on a fixed target is refused with a sentence that names that target, in
     * the words Run Task shows for it, because "the whole library" is not true of a task that
     * works on the media servers or on the trash folders.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function fixedTargetRefusals(): iterable
    {
        $sentence = static fn(string $label, string $target): string => 'A trigger cannot start ' . $label . ', because it works on ' . $target . ' and not on the files that just changed, so every call from another app would do all of its work again.';

        yield 'Re-read Release Facts' => ['05b7ea32', $sentence('Re-read Release Facts', 'every library')];
        yield 'Rebuild Music Credits' => ['e6bac94b', $sentence('Rebuild Music Credits', 'every music library')];
        yield 'Rebuild Title Metadata' => ['ea85805a', $sentence('Rebuild Title Metadata', 'every title')];
        yield 'Rebuild File Added Dates' => ['a37d48ec', $sentence('Rebuild File Added Dates', 'the files of each media server turned on or off')];
        yield 'Sync Title Tags' => ['15411cb5', $sentence('Sync Title Tags', 'every tag mapping')];
        yield 'Save Watch History' => ['eaed39c0', $sentence('Save Watch History', 'the media servers')];
        yield 'Find Unrecorded Trash Files' => ['ee46c31f', $sentence('Find Unrecorded Trash Files', 'every trash folder')];
        yield 'Fetch Other Orders' => ['6e993606', $sentence('Fetch Other Orders', 'every series of the library')];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fixedTargetRefusals')]
    public function testATaskThatWorksOnAFixedTargetIsRefusedWithThatTarget(string $taskKey, string $expected): void
    {
        $definition = (new TaskRegistry())->get($taskKey);

        self::assertNotNull($definition);
        self::assertSame($expected, $definition->triggerRefusal());
    }

    /**
     * A task with a fixed target reads no path from a trigger, so it answers WorksOnAFixedTarget,
     * and a task that answers WorksOnAFixedTarget names its target, so its refusal names it too.
     * A new task of either kind fails here until it gives both.
     */
    public function testEveryTaskWithAFixedTargetIsRefusedForItAndNamesIt(): void
    {
        $withTarget = [];
        $withAnswer = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            if ($definition->fixedTarget() !== '') {
                $withTarget[] = $definition->getLabel();
            }
            if ($definition->triggerable() === Triggerable::WorksOnAFixedTarget) {
                $withAnswer[] = $definition->getLabel();
            }
        }
        sort($withTarget);
        sort($withAnswer);

        self::assertSame($withTarget, $withAnswer);
        self::assertCount(10, $withAnswer);
    }

    /** A script that gives the answer names no target, so its refusal says what such a target is. */
    public function testATaskThatWorksOnAFixedTargetButNamesNoneIsRefusedWithExamples(): void
    {
        $definition = new TaskDefinition('a1b2c3d4', self::class, 'Made Up Task', '', true, false, 1, TaskDefinition::SCOPE_USER, [], [], triggerable: Triggerable::WorksOnAFixedTarget);

        self::assertSame(
            'A trigger cannot start Made Up Task, because it works on a fixed set, such as every title or every trash folder, and not on the files that just changed, so every call from another app would do all of its work again.',
            $definition->triggerRefusal(),
        );
    }

    public function testATaskNoOtherAppMayStartIsRefused(): void
    {
        $definition = (new TaskRegistry())->get('61183c70');

        self::assertNotNull($definition);
        self::assertSame('A trigger cannot start ' . $definition->getLabel() . ', because no other app may start it.', $definition->triggerRefusal());
    }

    public function testADefinitionThatGivesNoAnswerIsRefusedRatherThanOffered(): void
    {
        $definition = new TaskDefinition('a1b2c3d4', self::class, 'Made Up Task', '', true, false, 1, TaskDefinition::SCOPE_USER, [], []);

        self::assertNull($definition->triggerable());
        self::assertSame('A trigger cannot start Made Up Task, because it does not say whether a trigger may start it.', $definition->triggerRefusal());
    }
}
