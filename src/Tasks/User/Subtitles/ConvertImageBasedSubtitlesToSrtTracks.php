<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Cli\FinishedOutput;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\ValueCatalog;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\SubtitleTrackAddition;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\SkipNote;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;

/**
 * Add SRT Tracks from Image-Based Subtitles with each SRT track in the place of the image-based
 * track it was read from, so no original track is left behind.
 *
 * The run reads each image-based track as {@see AddSrtTrackFromImageBasedSubtitles} does, and the
 * new copy of the video holds the text in that track's place, with its language, its title, and its
 * flags, as Convert ASS Subtitles to SRT Tracks replaces an ASS track. The copy waits in Staged
 * Files whatever Finished Output says, because Tesseract misreads some cues, and the original goes
 * to the trash only once a person accepts it. A track the run could not read as text, such as one
 * tagged undetermined, stays as it is.
 */
#[Task(
    key             : 'fe2ebb3f',
    label           : 'Convert Image-Based Subtitles to SRT Tracks',
    writesFiles     : true,
    schedulable     : Schedulable::Yes,
    triggerable     : Triggerable::Yes,
    stagesOutput    : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It reads each image-based track as text with the model of its language and puts the text in the track\'s place, so its options hold every choice a person could change.',
    ]),
    description     : 'The PGS, VobSub, and DVB subtitle tracks inside a video are read as text, and each becomes an SRT track in the place of the image-based track. The video waits in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ' for a person to check the new tracks.',
    changeVerb      : 'converted',
    icon            : 'fa-glasses',
    category        : 'subtitles',
    defaults        : [
        'include_extensions' => ContainerFormat::EXTENSIONS,
        'languages'          => AddSrtFilesFromImageBasedSubtitles::DEFAULT_LANGUAGES,
        // Every video waits for a person whatever the run says, as the Add task declares.
        FinishedOutput::OPTION => 'always-wait',
    ],
    optionsSchema   : [
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Track Languages to Convert',
            'description' => AddSrtFilesFromImageBasedSubtitles::LANGUAGES_DESCRIPTION,
            'heading'     => 'Tracks',
        ],
    ],
    mutatesFiles    : true,
    leavesDiscTreesWhole: true,
    notice          : [
        'message' => 'The video waits for you to accept it, and until then its copy takes the video\'s disk space a second time.',
        'type' => 'info',
    ],
    requiredTools   : [ExternalTool::Tesseract],
    toolsFor        : [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        AddSrtFilesFromImageBasedSubtitles::VOBSUB_OUTSIDE_MKV => [ExternalTool::Ffmpeg, ExternalTool::MkvExtract],
        AddSrtFilesFromImageBasedSubtitles::DVB_TRACK => [ExternalTool::Ffmpeg],
    ],
    models          : [TaskModel::TesseractEnglish],
    removesTracks   : true,
    searchTerms     : ['OCR', 'Tesseract', 'SUP', 'bitmap'],
)]
class ConvertImageBasedSubtitlesToSrtTracks extends AddSrtTrackFromImageBasedSubtitles
{
    #[\Override]
    protected function keepsTheImageBasedTracks(): bool
    {
        return false;
    }

    /** Writes the copy with each SRT track's text in the place of the image-based track it was read from. */
    #[\Override]
    protected function writeTracks(TaskRunFile $taskRunFile, array $additions): Result
    {
        $rewrites = array_map(static fn(SubtitleTrackAddition $addition) => $addition->after->withContent($addition->contentPath), $additions);
        return $this->trackRewriter->rewrite($taskRunFile, $rewrites)->log($this->resultHandler, __METHOD__);
    }

    #[\Override]
    protected function report(array $planned, array $read, array $notes, bool $dryRun): FileReport
    {
        $noun = static fn(int $count): string => CountFormatter::withNoun($count, 'image-based subtitle track', 'image-based subtitle tracks');
        if ($dryRun) {
            $report = FileReport::summary('Would convert ' . $noun(count($planned)) . ' to SRT');
            foreach ($planned as $entry) {
                $report = $report->withDetail(FileReportDetail::text(ImageBasedTrackReader::trackName($entry['track']) . ' would become an SRT track, read with the ' . $entry['model']->language . ' model.'));
            }
        } else {
            $report = FileReport::summary('Converted ' . $noun(count($read)) . ' to SRT');
            foreach ($read as $entry) {
                $report = $report->withDetail(FileReportDetail::text(ImageBasedTrackReader::trackName($entry['track']) . ' became an SRT track, which holds ' . CountFormatter::withNoun($entry['cues'], 'cue', 'cues') . '.'
                    . ($entry['unread'] > 0 ? ' Tesseract read no text in ' . CountFormatter::withNoun($entry['unread'], 'cue, which is', 'cues, which are') . ' left out.' : '')));
            }
        }
        foreach (SkipNote::details($notes) as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }
}
