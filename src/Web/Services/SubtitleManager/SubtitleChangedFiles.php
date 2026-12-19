<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\SubtitleApply\ChangedFilesNote;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Api\V1\Queries\JobFileQuery;
use App\Web\Api\V1\Queries\KeysetOrder;

/**
 * What Edit Subtitles says in a toast when a run it started has ended and left files because they
 * changed after the dialog read them.
 *
 * Edit, Clean, and Fix Subtitle Files write a file only while its size and modified time are what
 * the dialog read, and give a file that changed {@see ChangedFilesNote::REASON} with its file name.
 * A skipped file of the run whose reason is that one is named, so the person knows which files to
 * open again. It is not final, so a controller test can replace it.
 */
readonly class SubtitleChangedFiles
{
    public function __construct(private JobFileQuery $jobFiles) {}

    /**
     * The sentence about the files this run left because they changed, or an empty string when it
     * left none.
     *
     * @return Result<string>
     */
    public function sentence(int $jobId): Result
    {
        $order = KeysetOrder::build(new SortSpec([['field' => 'position', 'descending' => false]]), JobFileQuery::SORT_EXPRESSIONS, 'l.seq', null);
        if (!$order instanceof KeysetOrder) {
            return Result::logicFailure('The files of the run cannot be ordered.');
        }
        $page = $this->jobFiles->page($jobId, JobFileState::Skipped, $order, SettingsRegistry::SUBTITLE_TRASH_WAITS_READ_FILES);
        if ($page->isFailure()) {
            return $page;
        }
        $names = [];
        foreach ($page->getValue() as $entry) {
            $file = $entry['record'];
            if ($file->path === null) {
                continue;
            }
            $name = PathNormalizer::baseName($file->path);
            if (trim((string) $file->summary) === ChangedFilesNote::reasonFor($name)) {
                $names[] = $name;
            }
        }

        return Result::successWithString(ChangedFilesNote::of($names), NameMark::fromStars('Read the files that changed after *Edit Subtitles* read them.'), LogLevel::Debug);
    }
}
