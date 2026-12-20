<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\SubtitleApply\ChangedFilesNote;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Api\V1\Queries\JobFileQuery;
use App\Web\Api\V1\Queries\JobFileRecord;
use App\Web\Api\V1\Queries\KeysetOrder;

/**
 * What Edit Subtitles reads of a run it started once the run has ended: the sentence its toast says
 * about the files the run left because they changed after the dialog read them, and the files whose
 * edits the run saved, so the dialog keeps the cues of every other one.
 *
 * Edit, Clean, and Fix Subtitle Files write a file only while its size and modified time are what
 * the dialog read, and give a file that changed {@see ChangedFilesNote::REASON} with its file name.
 * A skipped file of the run whose reason is that one is named, so the person knows which files to
 * open again. It is not final, so a controller test can replace it.
 */
readonly class SubtitleChangedFiles
{
    /** The most saved files one answer names. A person opens each file they edit, so no run comes near it. */
    private const int SAVED_READ = 10_000;

    public function __construct(private JobFileQuery $jobFiles) {}

    /**
     * The sentence about the files this run left because they changed, or an empty string when it
     * left none.
     *
     * @return Result<string>
     */
    public function sentence(int $jobId): Result
    {
        $skipped = $this->files($jobId, JobFileState::Skipped, SettingsRegistry::SUBTITLE_TRASH_WAITS_READ_FILES);
        if ($skipped->isFailure()) {
            return $skipped;
        }
        $names = [];
        foreach ($skipped->getValue() as $file) {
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

    /**
     * Each file this run wrote in its place or into Staged Files, by its ID and its path. A file it
     * left, failed on, or never reached is not among them, and neither is any file of a run that
     * ended before it wrote one.
     *
     * @return Result<list<array{id: int, path: string}>>
     */
    public function saved(int $jobId): Result
    {
        $saved = [];
        foreach ([JobFileState::Changed, JobFileState::Staged] as $state) {
            $files = $this->files($jobId, $state, self::SAVED_READ);
            if ($files->isFailure()) {
                return $files;
            }
            foreach ($files->getValue() as $file) {
                $saved[] = ['id' => $file->fileId ?? 0, 'path' => $file->path ?? ''];
            }
        }

        return Result::successWithArray($saved, NameMark::fromStars('Read the files whose edits *Edit Subtitles* saved.'), LogLevel::Debug);
    }

    /** @return Result<list<JobFileRecord>> the run's files in this state, in the order it listed them */
    private function files(int $jobId, JobFileState $state, int $most): Result
    {
        $order = KeysetOrder::build(new SortSpec([['field' => 'position', 'descending' => false]]), JobFileQuery::SORT_EXPRESSIONS, 'l.seq', null);
        if (!$order instanceof KeysetOrder) {
            return Result::logicFailure('The files of the run cannot be ordered.');
        }
        $page = $this->jobFiles->page($jobId, $state, $order, $most);

        return $page->isFailure() ? $page : Result::successWithArray(array_column($page->getValue(), 'record'), 'Read the files of the run.', LogLevel::Debug);
    }
}
