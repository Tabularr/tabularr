<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEffect;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Web\Views\TaskMonitorRowViewTest;

/**
 * Every task that writes an output offers a preview of it from its row in the task monitor.
 *
 * Each such task is listed with the route its row takes to that preview, and each route names
 * the row view test that renders it, so a new task that writes files, or a route that loses its
 * control, fails here. A task that writes no file a person could look at, because it removes
 * files, says why instead.
 */
final class TaskOutputPreviewInventoryTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /**
     * How a row opens the preview of what its task wrote, with the row view tests that render it.
     *
     * The replacement route opens the new version that took the file's place from the Files menu,
     * and while that version waits in Staged Files the staged player opens it from the same menu.
     * The in-place route opens the file, which keeps its path, from its Current file entry. The
     * subtitle-file route serves a row that is a subtitle file, whose Current file entry opens the
     * new text beside the original in the trash and Compare. The subtitle-copies route opens each
     * subtitle track the run took out, named by its track, beside the version of the video the run
     * wrote. The added route opens each file the run made from the row's file from an Added entry.
     * The parts route opens each part a split or a join wrote. The moved route opens the file at
     * its new place. The written route opens, from a real run's row, each .plexmatch or NFO file the
     * run wrote, read only, by the event that recorded its path. The nfo-compare route opens, from a
     * dry run's row of Write NFO Files, the NFO file in Compare, as it is and as the run would write it.
     */
    private const array ROUTES = [
        'replacement'     => ['testAcceptedReplacementAppearsOnceInTheFilesMenu', 'testStagedOutputsArePreviewedFromTheFilesMenu'],
        'in-place'        => ['testALiveFileWithNothingElseGetsAPlainPreviewButton'],
        'subtitle-file'   => ['testARewrittenSubtitleWhoseOriginalIsKeptOffersCompareBesideTheLogAndInTheMenu'],
        'subtitle-copies' => ['testEachTracksOriginalAppearsOnceWithItsTrack', 'testAcceptedReplacementAppearsOnceInTheFilesMenu'],
        'added'           => ['testAnAddedFileIsPreviewedFromTheFilesMenu'],
        'parts'           => ['testAcceptedSplitOutputsHavePreviewControls'],
        'moved'           => ['testARenameIsOneStringAndItsFilesAreInTheMenu'],
        'nfo-compare'     => ['testARowOfTheNfoDryRunOffersItsCompare'],
        'written'         => ['testAWrittenFileIsViewedFromTheFilesMenu'],
    ];

    /** The route of each task that writes an output, keyed by its class's short name. */
    private const array PREVIEWS = [
        'AcceptStagedOutput'           => 'replacement',
        'AddAc3TrackFromDtsOrTrueHd'   => 'replacement',
        'AddBlankForcedSubtitleTracks' => 'replacement',
        'AddSrtTrackFromAssOrVtt'      => 'replacement',
        'AddSrtTrackFromImageBasedSubtitles' => 'replacement',
        'ConvertImageBasedSubtitlesToSrtTracks' => 'replacement',
        'AddStereoAacTrack'            => 'replacement',
        'MarkCommentaryTracks'         => 'in-place',
        'SetUndeterminedAudioLanguages' => 'in-place',
        'CleanEmbeddedSubtitles'       => 'subtitle-copies',
        'CleanSubtitleFiles'           => 'subtitle-file',
        'CleanTrackTitles'             => 'in-place',
        'ConvertAssToSrt'              => 'subtitle-copies',
        'ConvertSubtitles'             => 'subtitle-file',
        'ConvertToMkv'                 => 'replacement',
        'ConvertToMp4'                 => 'replacement',
        'ConvertDolbyVisionProfile7To81' => 'replacement',
        'RemoveDolbyVisionLayer'       => 'replacement',
        'ConvertVttToSrt'              => 'subtitle-copies',
        'CopyFiles'                    => 'added',
        'AddSrtFilesFromImageBasedSubtitles' => 'added',
        'ConvertImageBasedSubtitlesToSrtFiles' => 'replacement',
        'CoverBurnedInSubtitles'       => 'replacement',
        'EditTracks'                   => 'in-place',
        'EmbedCoverArtInMusicFiles'    => 'replacement',
        'EmbedSubtitles'               => 'replacement',
        'ExportArtwork'                => 'added',
        'ExtractAudio'                 => 'added',
        'ExtractSubtitles'             => 'added',
        'ExtractVideo'                 => 'added',
        'FixAssSubtitlePlayback'       => 'replacement',
        'FixAudioDelay'                => 'replacement',
        'FixEmbeddedSubtitles'         => 'subtitle-copies',
        'FixIncompatibleAac'           => 'replacement',
        'FixIsStreamable'              => 'replacement',
        'FixSubtitleFiles'             => 'subtitle-file',
        'EditEmbeddedSubtitles'        => 'replacement',
        'EditSubtitleFiles'            => 'subtitle-file',
        'EditSubtitleTracksInStagedFiles' => 'added',
        'ImportFiles'                  => 'moved',
        'JoinVideoParts'               => 'parts',
        'MoveEpisodesIntoSeasonFolders' => 'moved',
        'MoveFiles'                    => 'moved',
        'NameTracksFromMediaInfo'      => 'in-place',
        'RebuildFrameCountMetadata'    => 'replacement',
        'RebuildTrackSizeMetadata'     => 'in-place',
        'RemoveAssTagsFromEmbeddedSrt' => 'subtitle-copies',
        'RemoveAssTagsFromSrtFiles'    => 'subtitle-file',
        'RemoveAudioTracks'            => 'replacement',
        'RemoveImageTracks'            => 'replacement',
        'RemoveNonEnglishAudio'        => 'replacement',
        'RemoveNonEnglishSubtitles'    => 'replacement',
        'RemoveSubtitleTracks'         => 'replacement',
        'RepairDurationMismatch'       => 'replacement',
        'RepairUnreadableContainers'   => 'replacement',
        'Remux'                        => 'replacement',
        'SetFileTitlesFromMediaTitles' => 'in-place',
        'SetLanguagesOfUndeterminedSubtitleTracks' => 'in-place',
        'SplitMultiEpisodeFile'        => 'parts',
        'SyncEmbeddedSubtitles'        => 'subtitle-copies',
        'SyncSubtitleFiles'            => 'subtitle-file',
        'TrimSubtitlesToVideoDuration' => 'subtitle-copies',
        'UploadFiles'                  => 'in-place',
        'UploadSubtitles'              => 'in-place',
        'WriteNfoFiles'                => 'written',
        'WriteReplayGainTags'          => 'replacement',
        'WritePlexmatchFiles'          => 'written',
    ];

    /** The tasks that write no file a person could look at, each with the reason. */
    private const array NOTHING_TO_PREVIEW = [
        'DeleteTitle'          => "It moves a title's files to the trash and writes none.",
        'MoveToTrash'          => 'It moves files to the trash and writes none.',
        'RemovePlexmatchFiles' => 'It removes .plexmatch files and writes none.',
        'RemoveEmptyTitleFolders' => 'It removes folders that hold no file and writes none.',
        'RemoveReleaseLeftoverFiles' => 'It moves files to the trash and writes none.',
    ];

    /** Every task that writes files has a preview route or a reason it has none, and no other task is listed. */
    public function testEveryTaskThatWritesAnOutputOffersAPreview(): void
    {
        $writes = [];
        foreach ($this->definitions() as $name => $definition) {
            if (in_array($definition->effect(), [TaskEffect::Modifies, TaskEffect::RemovesFiles, TaskEffect::AddsFiles, TaskEffect::Irreversible], true)) {
                $writes[] = $name;
            }
        }
        sort($writes);
        $listed = array_merge(array_keys(self::PREVIEWS), array_keys(self::NOTHING_TO_PREVIEW));
        sort($listed);

        self::assertSame($writes, $listed, 'A task that writes files has no preview route here. Give its row a preview, then list how it opens.');
    }

    /** Each route is one a row view test renders, so a route that lost its control fails there. */
    public function testEachRouteIsRenderedByARowViewTest(): void
    {
        $routes = self::routes();
        foreach (self::PREVIEWS as $task => $route) {
            self::assertArrayHasKey($route, $routes, $task . ' takes a route no row view test renders.');
        }
        foreach ($routes as $route => $tests) {
            foreach ($tests as $test) {
                self::assertTrue(method_exists(TaskMonitorRowViewTest::class, $test), 'The ' . $route . ' route names ' . $test . ', which TaskMonitorRowViewTest does not have.');
            }
        }
    }

    /**
     * The routes under a general type, because PHPStan otherwise follows the loops above through
     * every entry of the constant list, and with nine routes that analysis never ends.
     *
     * @return array<string, list<string>>
     */
    private static function routes(): array
    {
        return self::ROUTES;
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
