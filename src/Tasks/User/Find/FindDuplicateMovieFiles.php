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

/**
 * Finds films that more than one video file holds. A file of another edition, such as a director's
 * cut beside the theatrical cut, is another film to a person and is set apart while Compare Across
 * Editions is off, which it is by default.
 */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Duplicate', 'not_match' => 'No duplicate', 'none' => 'No duplicates', 'noun' => 'duplicate', 'nouns' => 'duplicates'],
    key          : 'b54ea11e',
    label        : 'Find Duplicate Movie Files',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists movie files whose film another video file holds too, in the same edition, resolution, and dynamic range.',
    icon         : 'fa-masks-theater',
    category     : 'find',
    defaults     : [
        'check_file_use'                   => false,
        'skip_processed'                   => false,
        'include_extensions'               => self::VIDEO_EXTENSIONS,
        'compare_across_editions'          => self::DEFAULT_COMPARE_ACROSS_EDITIONS,
        'compare_across_resolutions'       => self::DEFAULT_COMPARE_ACROSS_RESOLUTIONS,
        'compare_across_dynamic_ranges'    => self::DEFAULT_COMPARE_ACROSS_DYNAMIC_RANGES,
    ],
    optionsSchema: [
        [
            'key'         => 'compare_across_editions',
            'type'        => 'checkbox',
            'label'       => 'Compare Across Editions',
            'description' => "Files of different editions, such as a director's cut and the theatrical cut, are compared, so either can be listed as a duplicate. When this is off, such a file is another film to watch and is not listed. The edition comes from the file name, Radarr, or a media server.",
            'folded'      => true,
        ],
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
class FindDuplicateMovieFiles extends AbstractDuplicateVideoFinder
{
    /** Off, so a director's cut beside the theatrical cut is another film, as the task's name lists only duplicates. */
    public const bool DEFAULT_COMPARE_ACROSS_EDITIONS = false;

    #[SkipReason(when: 'The file is in a series, music, or other library, and only a movie library holds films.')]
    private const string NOT_MOVIE = 'This task checks movie files only';

    #[SkipReason(when: "The file is one of the film's extras, such as a trailer or a featurette, which is never a copy of the film.", blocked: true)]
    private const string EXTRA = 'The file is an extra, not the film';

    #[SkipReason(when: 'Every other file of the film is another edition, or a version at another resolution or dynamic range, and *Compare Across Editions*, *Compare Across Resolutions*, and *Compare Across Dynamic Ranges* are off, so each is set apart.')]
    private const string ONLY_EDITIONS_OR_VERSIONS = 'Every other file of this film is another edition or a version';

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    #[\Override]
    protected function mediaKind(): MediaKind
    {
        return MediaKind::Movie;
    }

    #[\Override]
    protected function unit(): string
    {
        return 'film';
    }

    #[\Override]
    protected function copies(string $path): Result
    {
        return $this->videoCopies->ofMovieFile($path, self::VIDEO_EXTENSIONS);
    }

    #[\Override]
    protected function copySearch(SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return $this->videoCopies->movieSearch(self::VIDEO_EXTENSIONS, $allocator);
    }

    #[\Override]
    protected function otherKindReason(): TaskSkip
    {
        return TaskSkip::of(self::NOT_MOVIE);
    }

    #[\Override]
    protected function notPlacedReason(): TaskSkip
    {
        return TaskSkip::of(self::EXTRA);
    }

    #[\Override]
    protected function setsEditionsApart(): bool
    {
        return !$this->option('compare_across_editions', self::DEFAULT_COMPARE_ACROSS_EDITIONS);
    }

    #[\Override]
    protected function onlyVersionsReason(): TaskSkip
    {
        return TaskSkip::of(self::ONLY_EDITIONS_OR_VERSIONS);
    }
}
