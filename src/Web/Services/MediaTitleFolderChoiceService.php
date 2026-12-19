<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\TitleFolderReport;

/**
 * Marks and unmarks the titles behind a Find Renamed Title Folders's rows as keeping their folder
 * names on purpose.
 *
 * A mark stores the folder name and the media manager's id the run recorded on the row, so it
 * holds what the user saw rather than what a fresh read would say.
 */
final readonly class MediaTitleFolderChoiceService
{
    public function __construct(
        private TaskJobRepository $jobs,
        private TaskRegistry $tasks,
        private TaskResultRepository $results,
        private MediaTitleFolderChoiceRepository $keeps,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Keeps the folder names of the titles the run's rows stand for, and answers the sentence
     * the results bar shows.
     *
     * @param list<int> $mediaFileIds
     * @return Result<string>
     */
    public function keep(int $jobId, array $mediaFileIds): Result
    {
        $refusal = $this->refusal($jobId);
        if ($refusal !== null) {
            return $refusal;
        }
        $rows = $this->results->getResultsForJob($jobId, $mediaFileIds)->log($this->resultHandler, __METHOD__);
        $titles = $this->keeps->titleIdsForFiles($mediaFileIds)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure() || $titles->isFailure()) {
            return Result::databaseFailure('Could not read the selected rows')->withFailureReason(MessageAudience::Reader);
        }
        $titleIds = $titles->getValue();

        $kept = [];
        $now = DbClock::now();
        foreach ($rows->getValue() as $fileId => $row) {
            $values = is_array($row) && is_array($row['file_values'] ?? null) ? $row['file_values'] : [];
            $folder = Cast::toString($values[TitleFolderReport::RESULT_FOLDER] ?? '');
            $titleId = $titleIds[$fileId] ?? null;
            if ($folder === '' || $titleId === null || isset($kept[$titleId])) {
                continue;
            }
            $managerId = Cast::toString($values[TitleFolderReport::RESULT_MANAGER_ID] ?? '');
            $saved = $this->keeps->keep($titleId, $folder, $managerId, $now)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return Result::databaseFailure('Could not keep the folder names')->withFailureReason(MessageAudience::Reader);
            }
            $kept[$titleId] = true;
        }

        if ($kept === []) {
            return Result::successWithString('No selected row is a folder this report listed.', 'No folder name kept.', LogLevel::Debug);
        }

        return Result::successWithString(
            CountFormatter::withNoun(count($kept), 'folder name is', 'folder names are') . ' kept on purpose.',
            'Kept folder names.',
            LogLevel::Debug,
        );
    }

    /**
     * Removes the marks of the titles the selected rows belong to.
     *
     * @param list<int> $mediaFileIds
     * @return Result<string>
     */
    public function forget(int $jobId, array $mediaFileIds): Result
    {
        $refusal = $this->refusal($jobId);
        if ($refusal !== null) {
            return $refusal;
        }
        $titles = $this->keeps->titleIdsForFiles($mediaFileIds)->log($this->resultHandler, __METHOD__);
        if ($titles->isFailure()) {
            return Result::databaseFailure('Could not read the selected rows')->withFailureReason(MessageAudience::Reader);
        }

        $titleIds = array_values(array_unique($titles->getValue()));
        foreach ($titleIds as $titleId) {
            if ($this->keeps->forget($titleId)->log($this->resultHandler, __METHOD__)->isFailure()) {
                return Result::databaseFailure('Could not stop keeping the folder names')->withFailureReason(MessageAudience::Reader);
            }
        }

        return Result::successWithString(
            CountFormatter::withNoun(count($titleIds), 'folder name is', 'folder names are') . ' no longer kept.',
            'Forgot kept folder names.',
            LogLevel::Debug,
        );
    }

    /**
     * The refusal of a run that is not a Find Renamed Title Folders, or null for one that is.
     *
     * @return Result<never>|null
     */
    private function refusal(int $jobId): ?Result
    {
        $job = $this->jobs->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure() || $job->getValue()->taskKey !== $this->tasks->keyFor(TitleFolderReport::class)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('The rows are not from a *Find Renamed Title Folders*'), LogLevel::Notice);
        }

        return null;
    }

}
