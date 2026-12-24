<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Contracts\Schedulable;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every task's answer to whether a person's own schedule may run it, held as a list by name,
 * so a new task has to answer and a changed answer is a reviewed diff.
 *
 * A schedule runs its task unattended, over and over, so a wrong Yes offers a task that changes
 * the same files on every run, and a wrong refusal hides one a person needs. The evidence for
 * each answer is in the private notes, verify/fix-schedule-tasks-2026-11-28. See
 * docs/TASK_ENGINE.md "Scheduling a task".
 */
final class TaskScheduleInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /** Each task's answer, keyed by its label. */
    private const array ANSWERS = [
        'Accept Staged Output'                         => Schedulable::NeedsAPlan,
        'Add AC3 Track from DTS or TrueHD'             => Schedulable::Yes,
        'Add Blank Forced Subtitle Tracks'             => Schedulable::Yes,
        'Add Stereo AAC Track'                         => Schedulable::Yes,
        'Add SRT Tracks from ASS or VTT Subtitles'                => Schedulable::Yes,
        'Add SRT Tracks from Image-Based Subtitles'     => Schedulable::Yes,
        'Convert Image-Based Subtitles to SRT Files'    => Schedulable::Yes,
        'Convert Image-Based Subtitles to SRT Tracks'   => Schedulable::Yes,
        'Mark Commentary Tracks'                       => Schedulable::Yes,
        'Set Languages of Undetermined Audio Tracks'   => Schedulable::Yes,
        'Add Locking Tags'                             => Schedulable::Yes,
        'Add Release Group Tags'                       => Schedulable::Yes,
        'Add Streaming Service Tags'                   => Schedulable::Yes,
        'Add Titles Back to Media Manager'             => Schedulable::UndoesAChoice,
        'Ask Connections to Rescan'                    => Schedulable::Yes,
        'Ask the Subtitle Manager'                     => Schedulable::NeedsItsDialog,
        'Back Up Database'                             => Schedulable::Yes,
        'Change Media Location'                        => Schedulable::RepairAfterAChange,
        'Check Browser Stream Skips'                   => Schedulable::Yes,
        'Check for Updates'                            => Schedulable::Yes,
        'Check Keyframe Gaps'                          => Schedulable::Yes,
        'Check Actual Subtitle Language'                     => Schedulable::Yes,
        'Check Files Against Checksums'                => Schedulable::Yes,
        'Check Video Integrity'                        => Schedulable::Yes,
        'Check Video Truncation'                       => Schedulable::Yes,
        'Clean Embedded Subtitles'                     => Schedulable::Yes,
        'Clean Subtitle Files'                         => Schedulable::Yes,
        'Clean Up After Media Manager Upgrades'        => Schedulable::StartedByTabularr,
        'Clean Up Tabularr Data'                       => Schedulable::Yes,
        'Clear Connection Data'                        => Schedulable::StartedByTabularr,
        'Compress Update Backups'                      => Schedulable::StartedByTabularr,
        'Convert ASS Subtitles to SRT Tracks'                  => Schedulable::Yes,
        'Add SRT Files from Image-Based Subtitles' => Schedulable::Yes,
        'Convert VTT Subtitles to SRT Tracks'                  => Schedulable::Yes,
        'Convert Subtitle Files'                       => Schedulable::Yes,
        'Convert to MKV'                               => Schedulable::Yes,
        'Convert to MP4'                               => Schedulable::Yes,
        'Convert Dolby Vision Profile 7 to 8.1'        => Schedulable::Yes,
        'Remove Dolby Vision Layer'                    => Schedulable::Yes,
        'Copy Files'                                   => Schedulable::NeedsAPlan,
        'Cover Burned-in Subtitles'                    => Schedulable::NeedsAJudgment,
        'Deep Scan & Update'                           => Schedulable::Yes,
        'Delete Provider Details'                      => Schedulable::StartedByTabularr,
        'Delete Title'                                 => Schedulable::RemovesPickedFiles,
        'Edit Tracks'                                  => Schedulable::Yes,
        'Embed Cover Art in Music Files'               => Schedulable::Yes,
        'Embed Subtitles'                              => Schedulable::Yes,
        'Empty Trash'                                  => Schedulable::NeedsItsDialog,
        'Export Library List'                          => Schedulable::Yes,
        'Export Support Database'                      => Schedulable::OneOffAction,
        'Export Support Logs'                          => Schedulable::OneOffAction,
        'Export Table View as CSV'                          => Schedulable::NeedsItsDialog,
        'Extract Audio'                                => Schedulable::RepeatsEveryRun,
        'Extract Subtitles'                            => Schedulable::Yes,
        'Extract Video'                                => Schedulable::RepeatsEveryRun,
        'Fetch Other Orders'                           => Schedulable::Yes,
        'Find Abnormal Episode Bitrate'                => Schedulable::Yes,
        'Find Abnormal Episode Duration'               => Schedulable::Yes,
        'Find Abnormal Episode Size'                   => Schedulable::Yes,
        'Find Audio Start Offsets'                     => Schedulable::Yes,
        'Find Mixed Audio Language'                    => Schedulable::Yes,
        'Find Mixed Release Groups'                    => Schedulable::Yes,
        'Find Mixed Resolution'                        => Schedulable::Yes,
        'Find Mixed Streaming Platforms'               => Schedulable::Yes,
        'Find Mixed Video Quality'                     => Schedulable::Yes,
        'Find Renamed Title Folders'                   => Schedulable::Yes,
        'Find Tracks Longer Than Video'                => Schedulable::Yes,
        'Find Duplicate Episode Files'                 => Schedulable::Yes,
        'Find Duplicate Movie Files'                   => Schedulable::Yes,
        'Find Interlaced Videos'                       => Schedulable::Yes,
        'Find Low Bitrate for Resolution'              => Schedulable::Yes,
        'Find Unrecorded Trash Files'                  => Schedulable::Yes,
        'Find Untracked Episode Files'                 => Schedulable::Yes,
        'Find Upgradable Format Score'                 => Schedulable::Yes,
        'Find Video Start Offsets'                     => Schedulable::Yes,
        'Finish Media Server Reads'                    => Schedulable::StartedByTabularr,
        'Finish Restores'                              => Schedulable::StartedByTabularr,
        'Finish Stopped Renames'                       => Schedulable::StartedByTabularr,
        'Fix AAC 5.1 Channel Layout'                   => Schedulable::Yes,
        'Fix ASS Black Screen'                         => Schedulable::Yes,
        'Fix Audio Sync Delay'                              => Schedulable::Yes,
        'Fix Embedded Subtitles'                       => Schedulable::Yes,
        'Fix IsStreamable'                             => Schedulable::Yes,
        'Fix Subtitle Files'                           => Schedulable::Yes,
        'Edit Embedded Subtitles'                      => Schedulable::NeedsAPlan,
        'Edit Subtitle Files'                          => Schedulable::NeedsAPlan,
        'Edit Subtitle Tracks in Staged Files'         => Schedulable::NeedsAPlan,
        'Get Latest from All Emby Libraries'           => Schedulable::Yes,
        'Get Latest from All Jellyfin Libraries'       => Schedulable::Yes,
        'Get Latest from All Plex Libraries'           => Schedulable::Yes,
        'Get Latest from Emby'                         => Schedulable::Yes,
        'Get Latest from Jellyfin'                     => Schedulable::Yes,
        'Get Latest from Media Managers'               => Schedulable::Yes,
        'Get Latest from NFO Files'                    => Schedulable::Yes,
        'Get Latest from Plex'                         => Schedulable::Yes,
        'Get Latest from TVDB'                      => Schedulable::Yes,
        'Get Latest from TMDB'                         => Schedulable::Yes,
        'Get Recent Changes from Managers and Servers' => Schedulable::Yes,
        'Get Recent Changes from Metadata Providers'   => Schedulable::Yes,
        'Import Files'                                 => Schedulable::NeedsAPlan,
        'Install External Tools'                       => Schedulable::OneOffAction,
        'Install Update'                               => Schedulable::OneOffAction,
        'Join Video Parts'                             => Schedulable::NeedsAJudgment,
        'Library Scan'                                 => Schedulable::Yes,
        'List Library File History'                    => Schedulable::Yes,
        'Lock Titles and Summaries in Media Servers'    => Schedulable::Yes,
        'Look for New Orders'                          => Schedulable::NeedsItsDialog,
        'Mark New Subtitles as Checked'                => Schedulable::NeedsItsDialog,
        'Matcher Calibration'                          => Schedulable::OneOffAction,
        'Measure Folder Sizes'                         => Schedulable::Yes,
        'Move Episodes into Season Folders'            => Schedulable::Yes,
        'Move Files'                                   => Schedulable::NeedsAPlan,
        'Move to Trash'                                => Schedulable::RemovesPickedFiles,
        'Name Tracks from MediaInfo'                   => Schedulable::Yes,
        'Optimize Databases'                           => Schedulable::Yes,
        'Prune History and Logs'                       => Schedulable::Yes,
        'Purge Scanned Data'                           => Schedulable::NeedsItsDialog,
        'Re-read Absolute Numbers'                     => Schedulable::RepairAfterAChange,
        'Re-read MediaInfo'                            => Schedulable::RepairAfterAChange,
        'Re-read Release Facts'                        => Schedulable::RepairAfterAChange,
        'Read Audio for Subtitle Checks'               => Schedulable::StartedByTabularr,
        'Read Detailed MediaInfo'                      => Schedulable::Yes,
        'Read Missing MediaInfo'                       => Schedulable::Yes,
        'Read New Subtitles'                           => Schedulable::StartedByTabularr,
        'Rebuild Episode Matches'                      => Schedulable::StartedByTabularr,
        'Rebuild File Added Dates'                     => Schedulable::StartedByTabularr,
        'Rebuild Frame Count Metadata'                 => Schedulable::Yes,
        'Rebuild Music Credits'                        => Schedulable::RepairAfterAChange,
        'Rebuild Title Metadata'                       => Schedulable::RepairAfterAChange,
        'Rebuild Track Size Metadata'                  => Schedulable::Yes,
        'Record File Checksums'                        => Schedulable::Yes,
        'Record Trash Drives'                          => Schedulable::StartedByTabularr,
        'Record Trash Moves'                           => Schedulable::StartedByTabularr,
        'Remove .plexmatch Files'                      => Schedulable::UndoesAChoice,
        'Remove ASS Tags from Embedded SRT'            => Schedulable::Yes,
        'Remove ASS Tags from SRT Files'               => Schedulable::Yes,
        'Remove Audio in Other Languages'              => Schedulable::Yes,
        'Remove Audio Tracks'                          => Schedulable::Yes,
        'Remove Empty Title Folders'                   => Schedulable::Yes,
        'Remove Image Tracks'                          => Schedulable::Yes,
        'Remove Release Leftover Files'                => Schedulable::NeedsAJudgment,
        'Remove Subtitle Tracks'                       => Schedulable::Yes,
        'Remove Subtitles in Other Languages'          => Schedulable::Yes,
        'Remove Words from Track Titles'               => Schedulable::Yes,
        'Remux'                                        => Schedulable::RepeatsEveryRun,
        'Rename Files'                                 => Schedulable::NeedsAPlan,
        'Rename Files in Media Manager'                => Schedulable::Yes,
        'Rename from MediaInfo'                        => Schedulable::Yes,
        'Rename from Template'                         => Schedulable::Yes,
        'Rename Subtitle Files'                        => Schedulable::NeedsAPlan,
        'Rename Temporary Episode Titles'              => Schedulable::Yes,
        'Rename Title Folders from Template'           => Schedulable::Yes,
        'Rename Title Folders to Match Media Manager'  => Schedulable::Yes,
        'Rename Files to Episode Order'                      => Schedulable::Yes,
        'Repair Duration Mismatch'                     => Schedulable::Yes,
        'Repair Files Missing Audio or Video'          => Schedulable::Yes,
        'Replace Special Characters in Filenames'      => Schedulable::Yes,
        'Restore Backup Copy'                          => Schedulable::NeedsItsDialog,
        'Restore File Version'                         => Schedulable::NeedsItsDialog,
        'Restore Watch History'                        => Schedulable::NeedsItsDialog,
        'Restore Watch History After Renames'          => Schedulable::StartedByTabularr,
        'Retime Embedded Subtitles'                    => Schedulable::NeedsAJudgment,
        'Retime Subtitle Files'                        => Schedulable::NeedsAJudgment,
        'Save Posters'                                 => Schedulable::StartedByTabularr,
        'Save Watch History'                           => Schedulable::Yes,
        'Scan & Update'                                => Schedulable::Yes,
        'Set Audio Languages in Media Manager'         => Schedulable::Yes,
        'Set Episode Order in Media Servers'           => Schedulable::NeedsItsDialog,
        'Set File Titles from Media Titles'            => Schedulable::Yes,
        'Set Languages of Undetermined Subtitle Files' => Schedulable::Yes,
        'Set Languages of Undetermined Subtitle Tracks' => Schedulable::Yes,
        'Shorten Long Paths for Windows'                       => Schedulable::Yes,
        'Show Custom Format Score'                     => Schedulable::Yes,
        'Split Multi-Episode Files'                    => Schedulable::NeedsAJudgment,
        'Sync Title Tags'                              => Schedulable::Yes,
        'Trim Embedded Subtitles to Video Duration'    => Schedulable::Yes,
        'Unlock Titles and Summaries in Media Servers'  => Schedulable::UndoesAChoice,
        'Update Library Statistics'                    => Schedulable::Yes,
        'Upload Files'                                 => Schedulable::NeedsAPlan,
        'Upload Subtitles'                             => Schedulable::NeedsAPlan,
        'Write .plexmatch Files'                       => Schedulable::Yes,
        'Write Artwork Files'                          => Schedulable::Yes,
        'Write NFO Files'                              => Schedulable::Yes,
        'Write ReplayGain Tags'                        => Schedulable::Yes,
    ];

    public function testEveryTaskGivesTheAnswerThisListHolds(): void
    {
        $answers = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $answers[$definition->getLabel()] = $definition->schedulable();
        }
        ksort($answers, SORT_STRING | SORT_FLAG_CASE);
        $expected = self::ANSWERS;
        ksort($expected, SORT_STRING | SORT_FLAG_CASE);

        self::assertSame(
            array_map(static fn(Schedulable $answer): string => $answer->name, $expected),
            array_map(static fn(?Schedulable $answer): string => $answer->name ?? 'no answer', $answers),
            'A task was added, renamed, or changed its schedulable answer. Read docs/TASK_ENGINE.md "Scheduling a task", answer for the task, and list it here.',
        );
    }

    public function testEveryUserTaskDeclaresSchedulableInItsSource(): void
    {
        $scanner = new TaskClassScanner();
        $missing = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\Tasks\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute !== null && $attribute->schedulable === null) {
                $missing[] = $class;
            }
        }

        self::assertSame([], $missing, 'These tasks do not declare schedulable, which says whether a schedule may run them: ' . implode(', ', $missing));
    }

    public function testATaskThatNeedsAPlanOrRemovesWhatAPersonPicksIsNeverOffered(): void
    {
        $offered = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            if (($definition->requiresPlan() || $definition->removesFiles()) && $definition->scheduleRefusal() === null) {
                $offered[] = $definition->getLabel();
            }
        }

        self::assertSame([], $offered);
    }

    public function testARefusalNamesTheTaskAndItsReason(): void
    {
        $definition = (new TaskRegistry())->get('e4fe9391');

        self::assertNotNull($definition);
        self::assertSame(
            'Retime Subtitle Files cannot run on a schedule, because it changes each file by a judgment a person makes about that file, such as how far to move its subtitles.',
            $definition->scheduleRefusal(),
        );
    }

    public function testADefinitionThatGivesNoAnswerIsRefusedRatherThanOffered(): void
    {
        $definition = new TaskDefinition('a1b2c3d4', self::class, 'Made Up Task', '', true, false, 1, TaskDefinition::SCOPE_USER, [], []);

        self::assertNull($definition->schedulable());
        self::assertSame('Made Up Task cannot run on a schedule, because it does not say whether running it again is safe.', $definition->scheduleRefusal());
    }

    public function testEveryReasonEndsTheSentenceItIsWrittenFor(): void
    {
        foreach (Schedulable::cases() as $answer) {
            $because = $answer->because();
            if ($answer === Schedulable::Yes) {
                self::assertSame('', $because);
                continue;
            }
            self::assertMatchesRegularExpression('/^[a-zT][^.]*[a-z]$/', $because, $answer->name . ' must read as the end of "cannot run on a schedule, because".');
        }
    }
}
