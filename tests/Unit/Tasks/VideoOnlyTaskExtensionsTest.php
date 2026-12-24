<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Config\Cli\RunOptions;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Audio\RemoveAudioTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A task that works on video files lists only video files, because its run filter, the
 * Required Extensions of its Run Options, names only video extensions. With an empty filter a
 * run on a folder hands the task every file in it, so Remove Audio Tracks tried to remove the
 * audio from the .nfo files beside the videos.
 *
 * Every built-in task a person can run is sorted here, either as one that reads video files
 * only or as one that takes other files with the reason why, so a new task fails the first
 * test until someone decides which it is. A disc image counts as a video, because it holds a
 * whole film or episode and the media managers hold it as one.
 */
final class VideoOnlyTaskExtensionsTest extends TestCase
{
    /** The keys of the tasks that read or rewrite the tracks of a video, and nothing else. */
    private const array VIDEO_ONLY = [
        'a0c5135a' => 'Add AC3 Track from DTS or TrueHD',
        'e14e526a' => 'Add Blank Forced Subtitle Tracks',
        'ee4009d0' => 'Add Stereo AAC Track',
        'b8e4abd5' => 'Add SRT Tracks from ASS or VTT Subtitles',
        '2cb5ac23' => 'Add SRT Tracks from Image-Based Subtitles',
        'e3d29fdc' => 'Convert Image-Based Subtitles to SRT Files',
        'fe2ebb3f' => 'Convert Image-Based Subtitles to SRT Tracks',
        '1bc47f76' => 'Mark Commentary Tracks',
        'cf3a9da4' => 'Set Languages of Undetermined Audio Tracks',
        '9c14f09e' => 'Add Locking Tags',
        '5184af5c' => 'Add Release Group Tags',
        'ae01d58d' => 'Add Streaming Service Tags',
        'f87fd7d4' => 'Check Browser Stream Skips',
        'f85b4440' => 'Check Keyframe Gaps',
        '0c099b81' => 'Check Video Integrity',
        '0efa4f47' => 'Check Video Truncation',
        'd306d14d' => 'Clean Embedded Subtitles',
        '56e572fc' => 'Convert Dolby Vision Profile 7 to 8.1',
        '5ae46524' => 'Convert ASS Subtitles to SRT Tracks',
        '38fe7369' => 'Add SRT Files from Image-Based Subtitles',
        '4f522198' => 'Convert VTT Subtitles to SRT Tracks',
        '4c0462e8' => 'Convert to MKV',
        'e40c0c9c' => 'Convert to MP4',
        'c89a360c' => 'Edit Tracks',
        '22da6dcb' => 'Embed Subtitles',
        '180b9ff0' => 'Extract Audio',
        'df956d14' => 'Extract Subtitles',
        'f3dfaf96' => 'Extract Video',
        'fb40e011' => 'Find Abnormal Episode Bitrate',
        'b7aeb8e3' => 'Find Abnormal Episode Duration',
        '3c52d11c' => 'Find Abnormal Episode Size',
        '3fbf06e9' => 'Find Audio Start Offsets',
        'b055f6c7' => 'Find Duplicate Episode Files',
        'b54ea11e' => 'Find Duplicate Movie Files',
        'f75a07c5' => 'Find Interlaced Videos',
        'ee821e77' => 'Find Low Bitrate for Resolution',
        'e6079b05' => 'Find Mixed Audio Language',
        '7d7227cb' => 'Find Mixed Release Groups',
        '5b39c7e4' => 'Find Mixed Resolution',
        'c3c0d7e8' => 'Find Mixed Streaming Platforms',
        '4ae5171c' => 'Find Mixed Video Quality',
        'cdcdeb71' => 'Find Renamed Title Folders',
        'ced1521b' => 'Find Tracks Longer Than Video',
        '15b5854f' => 'Find Untracked Episode Files',
        'c15d4521' => 'Find Upgradable Format Score',
        '2e9d5a3e' => 'Find Video Start Offsets',
        '44b898bb' => 'Fix AAC 5.1 Channel Layout',
        '5eb1adbc' => 'Fix ASS Black Screen',
        '0add3a7e' => 'Fix Audio Sync Delay',
        '2b024fe0' => 'Fix Embedded Subtitles',
        '03f0ea67' => 'Fix IsStreamable',
        '5819ec84' => 'Join Video Parts',
        '1cd7fc9a' => 'Move Episodes into Season Folders',
        '3294319a' => 'Name Tracks from MediaInfo',
        '20c92dd9' => 'Lock Titles and Summaries in Media Servers',
        '229f8faa' => 'Rebuild Frame Count Metadata',
        'aaaae92c' => 'Rebuild Track Size Metadata',
        '7338df0c' => 'Remove .plexmatch Files',
        'f57a4307' => 'Remove ASS Tags from Embedded SRT',
        '57ce6efd' => 'Remove Audio Tracks',
        '3bb18fdb' => 'Remove Audio in Other Languages',
        '8b800b18' => 'Remove Dolby Vision Layer',
        'c4b90b07' => 'Remove Image Tracks',
        '8ee24614' => 'Remove Subtitle Tracks',
        '5cf91dee' => 'Remove Subtitles in Other Languages',
        '247a092a' => 'Remove Words from Track Titles',
        '48523bc2' => 'Remux',
        '3b3ffe32' => 'Rename Files to Episode Order',
        '8721b91f' => 'Repair Duration Mismatch',
        '0714303e' => 'Repair Files Missing Audio or Video',
        'b3fc5052' => 'Retime Embedded Subtitles',
        '1d5e6e3f' => 'Set Audio Languages in Media Manager',
        '49e33208' => 'Set File Titles from Media Titles',
        'de89cee9' => 'Set Languages of Undetermined Subtitle Tracks',
        '4517b819' => 'Show Custom Format Score',
        '0dd0c39e' => 'Split Multi-Episode Files',
        'bc92b037' => 'Trim Embedded Subtitles to Video Duration',
        'b6201732' => 'Edit Embedded Subtitles',
        'c0729c4a' => 'Edit Subtitle Tracks in Staged Files',
        'f716a4f8' => 'Unlock Titles and Summaries in Media Servers',
        '1708a5da' => 'Write .plexmatch Files',
    ];

    /** The keys of the tasks that take files other than videos, each with the reason it does. */
    private const array TAKES_OTHER_FILES = [
        '484d8c6c' => 'Accept Staged Output installs whatever output a task staged, a subtitle or an audio file among them.',
        '3fc27da9' => 'Add Titles Back to Media Manager works on a title, which any of its files names.',
        'eb7dd9e5' => 'Ask Connections to Rescan asks about the folder of any file.',
        '1a61c5be' => 'Check Actual Subtitle Language reads subtitle files as well as the subtitles inside a video.',
        '874df7b5' => 'Check Files Against Checksums finds damage in any file whose checksum was recorded, an audio track or a subtitle as well as a video.',
        '1ef99d2f' => 'Record File Checksums records the checksum of video, audio, disc image, and subtitle files, because damage can strike any of them.',
        '4b48ea81' => 'Clean Subtitle Files works on subtitle files.',
        'a5f62764' => 'Convert Subtitle Files works on subtitle files.',
        '24498c2a' => 'Copy Files copies any file a plan names.',
        '47b73511' => 'Cover Burned-in Subtitles works on subtitle files.',
        'b03d51b3' => 'Delete Title removes a title with every file of it.',
        '364c2758' => 'Edit Subtitle Files works on subtitle files.',
        '67054a09' => 'Embed Cover Art in Music Files works on music files.',
        'dca621c0' => 'Fix Subtitle Files works on subtitle files.',
        '70f261a3' => 'Import Files imports any file a plan names.',
        'f40cb90c' => 'List Library File History lists the history of any file.',
        '61183c70' => 'Move Files moves any file a plan names.',
        'cb0081ea' => 'Move to Trash moves any file to the trash.',
        '49f1f2b8' => 'Remove ASS Tags from SRT Files works on subtitle files.',
        'cc2632c1' => 'Remove Empty Title Folders works on folders, which it lists itself.',
        'c68ca265' => 'Remove Release Leftover Files moves a release\'s text, link, program, and checksum files to the trash, and videos only when they are samples.',
        'ee3206ea' => 'Rename Files renames any file a plan names.',
        'cff71ed8' => 'Rename Files in Media Manager renames a video with its sidecar files, whose run lists are the rename tasks\' own rule.',
        '007417ad' => 'Rename Subtitle Files works on subtitle files.',
        'b5c1ca5e' => 'Rename Temporary Episode Titles renames a video with its sidecar files, whose run lists are the rename tasks\' own rule.',
        '79c42c09' => 'Rename Title Folders to Match Media Manager works on a title folder, which any of its files names.',
        'dc7f9e6d' => 'Rename Title Folders from Template works on a title folder, which any of its files names.',
        'fa5b0d84' => 'Rename from MediaInfo renames a video with its sidecar files, whose run lists are the rename tasks\' own rule.',
        'edf12298' => 'Rename from Template renames any file of the library, music among them.',
        'd40f1014' => 'Replace Special Characters in Filenames renames any file.',
        'e4fe9391' => 'Retime Subtitle Files works on subtitle files.',
        'f9075c79' => 'Set Languages of Undetermined Subtitle Files works on subtitle files.',
        '278169b7' => 'Write ReplayGain Tags works on music files.',
        '180674e4' => 'Shorten Long Paths for Windows shortens the name of any file.',
        'b985d9d8' => 'Upload Files uploads any file.',
        '8dd9d4f9' => 'Upload Subtitles uploads subtitle files.',
        'bb911f39' => 'Write Artwork Files writes a title\'s artwork, which any of its files names, music among them.',
        '7587aec0' => 'Write NFO Files writes an NFO file for a video or a music file.',
    ];

    public function testEveryTaskAPersonRunsIsSortedAsVideoOnlyOrNot(): void
    {
        $unsorted = [];
        $runnable = [];
        foreach ((new TaskRegistry())->builtIn() as $key => $definition) {
            if ($definition->isSystemTask()) {
                continue;
            }
            $runnable[] = $key;
            if (!isset(self::VIDEO_ONLY[$key]) && !isset(self::TAKES_OTHER_FILES[$key])) {
                $unsorted[] = $key . ' ' . $definition->getLabel();
            }
        }

        self::assertSame([], $unsorted, 'Each of these tasks is listed here as video-only or as one that takes other files, with the reason.');
        self::assertSame([], array_values(array_intersect(array_keys(self::VIDEO_ONLY), array_keys(self::TAKES_OTHER_FILES))), 'A task is in one list.');
        self::assertSame([], array_values(array_diff([...array_keys(self::VIDEO_ONLY), ...array_keys(self::TAKES_OTHER_FILES)], $runnable)), 'A key here names a task a person runs.');
    }

    /** @return iterable<string, array{string}> */
    public static function videoOnlyTasks(): iterable
    {
        foreach (self::VIDEO_ONLY as $key => $label) {
            yield $label => [$key];
        }
    }

    #[DataProvider('videoOnlyTasks')]
    public function testAVideoOnlyTaskTakesOnlyVideoFiles(string $key): void
    {
        $definition = (new TaskRegistry())->get($key);
        self::assertInstanceOf(TaskDefinition::class, $definition);
        self::assertSame(self::VIDEO_ONLY[$key], $definition->getLabel(), 'The key names the task its label says.');

        $extensions = self::runFilter($definition);
        $video = [...ExtensionGroupDefaults::BUILT_IN_GROUPS['video'], ...ExtensionGroupDefaults::BUILT_IN_GROUPS['disc']];

        self::assertNotSame([], $extensions, $definition->getLabel() . ' takes every file, because its Required Extensions is empty.');
        self::assertSame([], array_values(array_diff($extensions, $video)), $definition->getLabel() . ' takes files that are not videos.');
        self::assertNotContains('nfo', $extensions);
    }

    public function testRemoveAudioTracksTakesTheVideosAndNotTheNfoBesideThem(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(RemoveAudioTracks::class));
        self::assertInstanceOf(TaskDefinition::class, $definition);
        self::assertSame(RemoveAudioTracks::class, $definition->getClassName());

        $extensions = self::runFilter($definition);

        self::assertContains('mkv', $extensions);
        self::assertContains('avi', $extensions, 'An AVI is listed, so its result says to convert it to MKV first.');
        self::assertNotContains('nfo', $extensions);
        self::assertNotContains('srt', $extensions);
        self::assertNotContains('jpg', $extensions);
    }

    /**
     * The extensions a run of the task takes when nobody changes its Run Options, with each
     * `@group` expanded as a run expands it, through the built-in groups.
     *
     * @return list<string>
     */
    private static function runFilter(TaskDefinition $definition): array
    {
        $raw = MasterOptions::resolveDefaults($definition->getDefaultOptions(), new RunOptions([]))['include_extensions'] ?? [];
        self::assertIsArray($raw);

        return ExtensionListParser::parse(implode(',', array_map(static fn(mixed $extension): string => is_scalar($extension) ? (string) $extension : '', $raw)), ExtensionGroupDefaults::BUILT_IN_GROUPS);
    }
}
