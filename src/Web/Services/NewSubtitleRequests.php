<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRecord;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerOffer;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAccess;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestState;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\AskSubtitleManagerSystemTask;
use App\Web\Services\Files\SubtitleCompareReader;

/**
 * Starts the requests a person makes of a subtitle manager from New Subtitles and Edit Subtitles:
 * Delete and Blacklist and Ask Bazarr to Sync.
 *
 * Only a subtitle file that waits on the page, has no request on its way, and that Bazarr's
 * trigger listed or a subtitle manager's history holds is asked about, as
 * {@see SubtitleManagerOffer} says, and only while a subtitle manager connection is turned on.
 * Delete and Blacklist of a subtitle someone uploaded in the subtitle manager is refused with the
 * reason, because a blacklist entry keeps nothing from being downloaded again that came from no
 * provider. Each request is written
 * as waiting, so its row says so at once, and one run of Ask the Subtitle Manager sends them from
 * the worker. A launch that fails ends the requests at once with the reason, so no row waits for a
 * run that never starts.
 */
readonly class NewSubtitleRequests
{
    public function __construct(
        private SubtitleChecks $checks,
        private SubtitleManagerRequestRepository $requests,
        private SubtitleDownloadReader $reader,
        private SubtitleDownloadRepository $downloads,
        private TaskHandler $taskHandler,
        private TaskRegistry $taskRegistry,
        private NewSubtitlesNotifier $notifier,
        private ResultHandler $resultHandler,
        private SubtitleCompareReader $compareReader,
        private ByteFormatter $bytes,
        private WritePolicy $writePolicy,
    ) {}

    /** Whether a subtitle manager connection is turned on, which the buttons of a row need. */
    public function available(): bool
    {
        return $this->reader->hasReader();
    }

    /**
     * Writes a waiting request of this action for each of these rows that offers it, and starts
     * the run that sends them.
     *
     * The sentence the page shows says that Tabularr is asking, because the run that sends the
     * requests ends later, and names the connections the run asks, as the toast of a request
     * that fails names them. The page keeps the request ids with the line, so it says what
     * happened when the run ends.
     *
     * @param list<int> $newSubtitleIds
     * @return Result<array{message: string, requests: list<int>}> the sentence the page shows, and the requests it waits for
     */
    public function ask(array $newSubtitleIds, SubtitleManagerRequestAction $action): Result
    {
        if (!$this->available()) {
            return Result::invalidArgumentFailure('No subtitle manager connection is turned on, so there is nothing to ask. Add Bazarr on the ' . NameMark::of(SettingsPath::Connections->value) . ' page.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $listings = $this->checks->listingsByIds($newSubtitleIds)->log($this->resultHandler, __METHOD__);
        if ($listings->isFailure()) {
            return $listings;
        }
        $fileOfRow = [];
        foreach ($listings->getValue() as $listing) {
            $fileOfRow[$listing->id] = $listing->mediaFileId;
        }
        $latest = $this->requests->latestOf($fileOfRow)->log($this->resultHandler, __METHOD__);
        $waiting = $latest->isSuccess() ? array_keys(array_filter($latest->getValue(), static fn($request): bool => $request->waits())) : [];
        $known = $this->downloads->knownOfRows(array_keys($fileOfRow))->log($this->resultHandler, __METHOD__);
        $records = $known->isSuccess() ? $known->getValue() : [];
        $files = [];
        $refusal = '';
        foreach ($listings->getValue() as $listing) {
            $record = $records[$listing->id] ?? null;
            if (!SubtitleManagerOffer::offers($listing, $record) || in_array($listing->id, $waiting, true)) {
                continue;
            }
            if ($action === SubtitleManagerRequestAction::Reject && !SubtitleManagerOffer::offersReject($listing, $record)) {
                $refusal = SubtitleManagerOffer::UPLOAD_NOT_BLACKLISTED;
                continue;
            }
            $refused = SubtitleManagerRequestAccess::refusal($this->writePolicy, $listing->filePath);
            if ($refused !== '') {
                $refusal = $refused;
                continue;
            }
            $files[$listing->id] = $listing->mediaFileId;
        }
        if ($files === [] && $refusal !== '') {
            return Result::invalidArgumentFailure($refusal, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if ($files === []) {
            return Result::invalidArgumentFailure(NameMark::fromStars("None of these subtitles is a file in Bazarr's history that waits on the *New Subtitles* page without a request on its way."), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $now = time();
        $added = $this->requests->add($action, $files, $now)->log($this->resultHandler, __METHOD__);
        if ($added->isFailure()) {
            return $added;
        }
        $ids = $added->getValue();
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(AskSubtitleManagerSystemTask::class),
            'options'        => [AskSubtitleManagerSystemTask::OPTION_REQUESTS => AskSubtitleManagerSystemTask::optionOf($ids)],
            'target_paths'   => [],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure() || Cast::toInt(Cast::toStringKeyedArray($launched->getValue())['job_id'] ?? 0) < 1) {
            foreach ($ids as $id) {
                $this->requests->end($id, SubtitleManagerRequestState::Failed, NameMark::fromStars('*Ask the Subtitle Manager* could not be started. ') . ReaderMessage::of($launched), $now)->log($this->resultHandler, __METHOD__);
            }
            $this->notifier->changed();

            return Result::runtimeFailure(NameMark::fromStars('*Ask the Subtitle Manager* could not be started. ') . ReaderMessage::of($launched))->withCategory(LogCategory::forClass(self::class));
        }
        $this->notifier->changed();
        $count = count($ids);
        $asking = 'Tabularr is asking ' . $this->managersOf(array_keys($files), $records);

        return Result::successWithArray(['message' => match ($action) {
            SubtitleManagerRequestAction::Reject => $asking . ' to delete and blacklist ' . CountFormatter::withNoun($count, 'subtitle', 'subtitles') . ' and to search for ' . ($count === 1 ? 'another' : 'others') . '.',
            SubtitleManagerRequestAction::Resync => $asking . ' to sync ' . CountFormatter::withNoun($count, 'subtitle', 'subtitles') . ' with the sound of ' . ($count === 1 ? 'its video' : 'their videos') . ', which takes about a minute for each.',
        }, 'requests' => array_values($ids)], 'Requests sent to the subtitle manager.', LogLevel::Info);
    }

    /**
     * The names of the connections the run asks about these rows, as the run picks each one, or
     * the type of subtitle manager the history names when no connection can be read. The names
     * come from the database alone, so the page's request never waits on a subtitle manager that
     * answers late.
     *
     * @param list<int>                             $rowIds
     * @param array<int, SubtitleDownloadRecord> $records
     */
    private function managersOf(array $rowIds, array $records): string
    {
        $names = [];
        foreach ($rowIds as $rowId) {
            $target = $this->reader->connectionOf($rowId)->log($this->resultHandler, __METHOD__);
            $found = $target->isSuccess() ? $target->getValue() : [];
            $names[$found === [] ? SubtitleManagerOffer::managerName($records[$rowId] ?? null) : $found['connection']->name] = true;
        }

        return ListWords::joined(array_map(strval(...), array_keys($names)));
    }

    /**
     * What the compare dialog draws for a sync a request asked for: the subtitle as it was before
     * the sync, which the request kept, beside the subtitle file as it is now.
     *
     * @return array{before: array<string, mixed>|null, after: array<string, mixed>|null, task: string, diff: mixed, mediainfo: null, parts: list<array<string, mixed>>, part: int, error: string, key: string}
     */
    public function compare(int $requestId): array
    {
        $compare = ['before' => null, 'after' => null, 'task' => '', 'diff' => null, 'mediainfo' => null, 'parts' => [], 'part' => 0, 'error' => '', 'key' => 'subtitle-manager-' . $requestId];
        $found = $this->requests->byIds([$requestId])->log($this->resultHandler, __METHOD__);
        $request = $found->isSuccess() ? ($found->getValue()[0] ?? null) : null;
        $kept = $request === null ? null : $this->requests->before($request->id)->log($this->resultHandler, __METHOD__);
        $before = $kept !== null && $kept->isSuccess() ? $kept->getValue() : [];
        if ($request === null || !isset($before['text'], $before['extension'])) {
            $compare['error'] = 'Tabularr kept no copy of this subtitle from before the sync, so there is nothing to compare.';

            return $compare;
        }
        $listings = $this->checks->listingsByIds([$request->newSubtitleId])->log($this->resultHandler, __METHOD__);
        $listing = $listings->isSuccess() ? ($listings->getValue()[0] ?? null) : null;
        if ($listing === null) {
            $compare['error'] = NameMark::fromStars('The subtitle is no longer on the *New Subtitles* page, so there is nothing to compare.');

            return $compare;
        }
        $kept = $this->downloads->knownOfRows([$listing->id])->log($this->resultHandler, __METHOD__);
        $manager = SubtitleManagerOffer::managerName($kept->isSuccess() ? ($kept->getValue()[$listing->id] ?? null) : null);
        $compare['before'] = ['filename' => $listing->fileName, 'is_live' => false, 'in_trash' => false, 'state_label' => 'Before ' . $manager . "'s sync", 'file_size_label' => $this->bytes->format(strlen($before['text'])), 'file_mtime_label' => ''];
        $compare['after'] = ['filename' => $listing->fileName, 'is_live' => true, 'state_label' => 'After ' . $manager . "'s sync", 'file_size_label' => '', 'file_mtime_label' => ''];
        $diff = $this->compareReader->compareTextWithFile($before['text'], $before['extension'], $listing->filePath)->log($this->resultHandler, __METHOD__);
        if ($diff->isFailure()) {
            $compare['error'] = ReaderMessage::of($diff);

            return $compare;
        }
        $compare['diff'] = $diff->getValue();

        return $compare;
    }
}
