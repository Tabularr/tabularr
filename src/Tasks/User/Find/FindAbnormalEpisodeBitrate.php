<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Core\Process\ExternalTool;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;

/** @return Result<null> */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Abnormal', 'related' => 'Season peer', 'not_match' => 'Normal'],
    key          : 'fb40e011',
    label        : 'Find Abnormal Episode Bitrate',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists episode files whose bitrate differs from the season average beyond the configured limit.',
    icon         : 'fa-gauge',
    category     : 'find',
    defaults     : [
        'check_file_use'    => false,
        'skip_processed'    => false,
        'include_extensions'      => ['@video'],
        'write_log_file'           => false,
        'exclude_paths'     => SpecialsPathFilter::EXCLUDE_PATHS,
        'deviation_ratio'   => self::DEFAULT_DEVIATION_RATIO,
        'flag_larger_too'   => self::DEFAULT_FLAG_LARGER_TOO,
        'min_season_size'   => self::DEFAULT_MIN_SEASON_SIZE,
    ],
    optionsSchema: [
        [
            'key'         => 'deviation_ratio',
            'type'        => 'number',
            'label'       => 'Deviation from Season Average',
            'description' => 'An episode is flagged when its bitrate differs from the season average by more than this share of that average. At 0.5, a low bitrate is flagged when it is under half the average.',
            'min'         => 0,
            'step'        => 0.05,
            'unit'        => 'of the average',
        ],
        [
            'key'         => 'flag_larger_too',
            'type'        => 'checkbox',
            'label'       => 'Flag Higher Bitrates Too',
            'description' => 'Episodes whose bitrate is above the season average are flagged as well as those below it. When this is off, only low-bitrate episodes are flagged.',
        ],
        [
            'key'         => 'min_season_size',
            'type'        => 'number',
            'label'       => 'Minimum Season Episodes',
            'description' => 'A season is skipped when the run selects fewer of its episodes than this, because an average of one or two episodes says nothing about either.',
            'min'         => 1,
            'unit'        => 'episodes',
        ],
    ],
    resultColumns: [
        ['key' => 'average_bitrate', 'label' => 'Season Avg Bitrate', 'type' => 'bitrate', 'scope' => 'group'],
        ['key' => 'average_filesize', 'label' => 'Season Avg Size', 'type' => 'bytes', 'scope' => 'group'],
        ['key' => 'average_duration', 'label' => 'Season Avg Duration', 'type' => 'seconds', 'scope' => 'group'],
        ['key' => 'deviation_pct', 'label' => 'Bitrate Deviation %', 'type' => 'decimal', 'scope' => 'file'],
    ],
    resultLayout: [
        ['column' => 'general.overall_bit_rate'],
        ['result' => 'average_bitrate'],
        ['result' => 'deviation_pct'],
        ['column' => 'general.file_size'],
        ['result' => 'average_filesize'],
        ['column' => 'general.duration'],
        ['result' => 'average_duration'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A file with no stored media information, or one changed since it was read' => [ExternalTool::MediaInfo],
        'A file MediaInfo reads no tracks from' => [ExternalTool::Ffprobe],
    ],
)]
final class FindAbnormalEpisodeBitrate extends AbstractEpisodeMetricFinder
{
    /** @return 'bitrate' */
    #[\Override]
    protected function comparisonMetric(): string
    {
        return 'bitrate';
    }
}
