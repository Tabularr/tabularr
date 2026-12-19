<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Core\Process\ExternalTool;
use App\Core\Utils\NameMark;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Extraction\AbstractTrackExtractionTask;

/** Extracts video tracks to one Matroska file without audio, subtitles or cover art. */
#[Task(
    key: 'f3dfaf96',
    label: 'Extract Video',
    writesFiles: true,
    schedulable: Schedulable::RepeatsEveryRun,
    triggerable : Triggerable::Yes,
    description: 'Video tracks are extracted from video files to a separate file without audio or subtitles.',
    icon: 'fa-file-video',
    category: 'convert',
    changeVerb: 'extracted',
    mutatesFiles: false,
    offersUndo: false,
    hiddenSharedOptions: ['update_version_tag'],
    toolsFor: [
        'A file it extracts tracks from' => [ExternalTool::MkvMerge],
    ],
    defaults: [
        // A run on a folder never hands it the subtitles and images beside the videos.
        'include_extensions' => ['@video'],
        'skip_processed' => false,
        'destination_folder' => self::DEFAULT_DESTINATION_FOLDER,
        'chapters' => self::DEFAULT_CHAPTERS,
        'overwrite_existing' => self::DEFAULT_OVERWRITE_EXISTING,
    ],
    optionsSchema: [
        [...self::DESTINATION_FIELD, 'description' => 'The extracted file is written to this folder, which must be outside every library. Leave blank to write it beside the video with a leading dot.', 'warning' => 'A file with a leading dot is left out of the ' . NameMark::OPEN . 'Media Table' . NameMark::CLOSE . ' and of scans, and a blank folder needs ' . NameMark::OPEN . 'Skip Hidden Paths' . NameMark::CLOSE . ' on.'],
        ['key' => 'chapters', 'type' => 'checkbox', 'label' => 'Keep Chapters', 'description' => "The video file keeps the source's chapters."],
        self::OVERWRITE_FIELD,
    ],
)]
class ExtractVideo extends AbstractTrackExtractionTask
{
    protected const bool VIDEO = true;
}
