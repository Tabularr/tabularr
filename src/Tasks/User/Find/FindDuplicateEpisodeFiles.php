<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Model\MediaKind;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;

/** Finds episodes that more than one video file holds. */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Duplicate', 'not_match' => 'No duplicate', 'none' => 'No duplicates', 'noun' => 'duplicate', 'nouns' => 'duplicates'],
    key          : 'b055f6c7',
    label        : 'Find Duplicate Episode Files',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists episode files whose episode another video file holds too, at the same resolution and dynamic range.',
    icon         : 'fa-clone',
    category     : 'find',
    defaults     : [
        'check_file_use'                   => false,
        'skip_processed'                   => false,
        'include_extensions'               => self::VIDEO_EXTENSIONS,
        'compare_across_resolutions'       => self::DEFAULT_COMPARE_ACROSS_RESOLUTIONS,
        'compare_across_dynamic_ranges'    => self::DEFAULT_COMPARE_ACROSS_DYNAMIC_RANGES,
    ],
    optionsSchema: [
        [
            'key'         => 'compare_across_resolutions',
            'type'        => 'checkbox',
            'label'       => 'Compare Across Resolutions',
            'description' => self::COMPARE_RESOLUTIONS_DESCRIPTION,
            'folded'      => true,
        ],
        [
            'key'         => 'compare_across_dynamic_ranges',
            'type'        => 'checkbox',
            'label'       => 'Compare Across Dynamic Ranges',
            'description' => self::COMPARE_RANGES_DESCRIPTION,
            'folded'      => true,
        ],
    ],
    resultColumns: [
        ['key' => self::RESULT_DUPLICATES, 'label' => 'Duplicate Files', 'type' => 'text', 'scope' => 'file'],
        ['key' => self::RESULT_PICTURE, 'label' => 'Picture', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout: [
        ['column' => 'title.title'],
        ['column' => 'entry.volume_plus_entry'],
        ['result' => self::RESULT_DUPLICATES],
        ['result' => self::RESULT_PICTURE],
        ['column' => 'general.file_size'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A file with no stored media information, or one changed since it was read' => [ExternalTool::MediaInfo],
        'A file MediaInfo reads no tracks from' => [ExternalTool::Ffprobe],
    ],
)]
class FindDuplicateEpisodeFiles extends AbstractDuplicateVideoFinder
{
    #[SkipReason(when: 'The file is in a movie, music, or other library, and only a series library holds episodes.')]
    private const string NOT_SERIES = 'This task checks episode files only';

    #[SkipReason(when: 'The library placed the file on no episode, because its name gives none and no media manager or media server placed it, so there is no episode to compare.', blocked: true)]
    private const string NO_EPISODE = 'The file is on no episode';

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    #[\Override]
    protected function mediaKind(): MediaKind
    {
        return MediaKind::Series;
    }

    #[\Override]
    protected function unit(): string
    {
        return 'episode';
    }

    #[\Override]
    protected function copies(string $path): Result
    {
        return $this->videoCopies->ofEpisodeFile($path, self::VIDEO_EXTENSIONS);
    }

    #[\Override]
    protected function copySearch(SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return $this->videoCopies->episodeSearch(self::VIDEO_EXTENSIONS, $allocator);
    }

    #[\Override]
    protected function otherKindReason(): TaskSkip
    {
        return TaskSkip::of(self::NOT_SERIES);
    }

    #[\Override]
    protected function notPlacedReason(): TaskSkip
    {
        return TaskSkip::of(self::NO_EPISODE);
    }
}
