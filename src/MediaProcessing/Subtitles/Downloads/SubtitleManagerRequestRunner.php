<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionsNotRead;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Files\FileExtension;
use App\Core\Files\FileStamp;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Scanner\EdgeHashReader;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleRewrite;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Timing\DialogueCues;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingComparison;

/**
 * Sends the requests the New Subtitles page made of a subtitle manager, one after another, and
 * records how each ended. A task runs it, because Bazarr 1.5 searches for the next subtitle
 * inside a blacklist request and a sync takes about a minute, which no page request waits for.
 *
 * Delete and Blacklist asks {@see SubtitleRejection}. Bazarr refuses a subtitle it has not
 * indexed yet, which it does in the seconds after a download, so a refusal is asked once more
 * after {@see SettingsRegistry::SUBTITLE_REJECTION_RETRY_SECONDS}. Bazarr deletes the file
 * itself, so a request has done what it asked for when the file is gone, and then the file's row
 * is marked gone from disk, which takes it off New Subtitles. The next subtitle Bazarr downloads
 * comes back to the page through the trigger. Bazarr 1.5 can save that next subtitle at the same
 * name inside the request, so the file is compared with the one the request was made for, and
 * a file of another size, time, or file number at the name means Bazarr did it too. The request
 * is then never sent again, because the history's newest download at that name is the new one.
 *
 * Ask Bazarr to Sync keeps the subtitle as it is, asks {@see SubtitleResync}, and reads the sync's
 * progress every {@see SettingsRegistry::SUBTITLE_RESYNC_POLL_SECONDS} seconds for at most
 * {@see SettingsRegistry::SUBTITLE_RESYNC_WAIT_SECONDS}. Bazarr calls no trigger after a sync, so
 * Tabularr compares the file before and after it itself: the subtitle's lines are lined up with
 * {@see SubtitleTimingComparison}, which says what moved as Basic Sync names it, and the new
 * version is recorded as Tabularr's own rewrites are, so the row follows it and waits again.
 *
 * Each request ends done or failed with a whole sentence, and every open page hears of it as soon
 * as it ends. The toast of a failed request names its subtitle, as {@see SubtitleRequestName} words
 * it, so two failures at once are told apart, while the row's alert says "the subtitle", because
 * the row already shows which subtitle it is. Every open page also hears of the whole run when
 * it ends, so the line New Subtitles showed when the requests were asked says what happened. A subtitle manager that was not reached is worded as the
 * Test button words it, and the request the client sent stays in the client's line on the Events
 * page. The run counts a failed request the subtitle manager declined apart from the
 * others: Bazarr answered with its own reason, such as a subtitle its history does not list, a
 * refusal in its own words ({@see SubtitleManagerRefusal}), or a sync that changed nothing, and
 * the row says why, so Ask the Subtitle Manager ends with a warning rather than a failure. A
 * subtitle manager that does not answer, a refused API key, and what Tabularr itself refused are
 * failures.
 *
 * A subtitle manager that does not answer or refuses the API key goes into the run's
 * {@see ConnectionsNotRead}, which the task's message names first, and the requests after it are
 * not sent to it. One the connection monitor holds unavailable is not asked at all.
 */
class SubtitleManagerRequestRunner
{
    /** How many answers in a row Bazarr may miss while a sync runs, as when it restarts, before the wait gives up. */
    private const int MISSED_ANSWERS = 3;

    public function __construct(
        private readonly SubtitleManagerRequestRepository $requests,
        private readonly SubtitleDownloadReader $reader,
        private readonly SubtitleRejections $rejections,
        private readonly SubtitleResyncs $resyncs,
        private readonly MediaFileLifecycleRepository $lifecycle,
        private readonly EdgeHashReader $edgeHashes,
        private readonly SubtitleChecks $checks,
        private readonly NewSubtitlesNotifier $notifier,
        private readonly CueListLoader $cues,
        private readonly WritePolicy $writePolicy,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly ConnectionReach $reach,
        private readonly SubtitleRequestNames $names,
    ) {}

    /**
     * Sends each of these requests and records how it ended.
     *
     * @param list<int> $requestIds
     * @param callable(int): bool $wait waits this many seconds, and answers false when the run is to stop
     * @return Result<array{done: int, failed: int, declined: int, stopped: bool, notRead: ConnectionsNotRead, onlyOutages: ?OnlyConnectionOutages}> `onlyOutages` is the run's problem when every request that did not end done failed for a subtitle manager that gave it nothing to read, as {@see ConnectionReach::onlyOutages()} answers it
     */
    public function run(array $requestIds, callable $wait): Result
    {
        $notRead = $this->reach->notRead();
        $requests = $this->requests->byIds($requestIds)->log($this->resultHandler, __METHOD__);
        if ($requests->isFailure()) {
            return $requests;
        }
        $done = 0;
        $failed = 0;
        $unreached = 0;
        $declined = 0;
        $stopped = false;
        $sent = [];
        $names = [];
        $messages = [];
        $action = SubtitleManagerRequestAction::Reject;
        foreach ($requests->getValue() as $request) {
            if (!$request->waits()) {
                continue;
            }
            $sent[] = $request->id;
            $action = $request->action;
            $name = $this->names->nameOf($request->newSubtitleId);
            if ($stopped) {
                $unsent = SubtitleRequestSentence::named('The task stopped before it sent this request.', $name, 'The task stopped before it sent the request about ' . $name . '.');
                $messages[] = $unsent->row;
                $this->end($request, SubtitleManagerRequestState::Failed, $unsent);
                $failed++;
                continue;
            }
            $target = $this->target($request, $name);
            if (is_array($target)) {
                $names[$target['connection']->name] = true;
            }
            [$state, $message, $offset, $speed, $stop, $byManager] = $request->action === SubtitleManagerRequestAction::Reject
                ? $this->reject($request, $target, $wait, $notRead, $name)
                : $this->resync($request, $target, $wait, $notRead, $name);
            $this->end($request, $state, $message, $offset, $speed);
            $messages[] = $message->row;
            match (true) {
                $state === SubtitleManagerRequestState::Done => $done++,
                $byManager => $declined++,
                default => $failed++,
            };
            if ($state !== SubtitleManagerRequestState::Done && !$byManager && is_array($target) && $notRead->has($target['connection']->id)) {
                $unreached++;
            }
            $stopped = $stop;
        }
        if ($sent !== []) {
            $this->notifier->requestsEnded($sent, self::endedSentence($action, array_keys($names), $done, count($sent), $messages), $done === count($sent));
        }

        return Result::successWithArray(['done' => $done, 'failed' => $failed, 'declined' => $declined, 'stopped' => $stopped, 'notRead' => $notRead, 'onlyOutages' => $declined === 0 && $failed > 0 && $failed === $unreached ? $this->reach->onlyOutages($notRead) : null], 'Sent the requests to the subtitle manager.', LogLevel::Debug);
    }

    /**
     * How a Delete and Blacklist ended: its state and sentences, no offset or speed, never a stop,
     * and whether the subtitle manager declined it.
     *
     * @param array{connection: Connection, lookup: SubtitleDownloadLookup, path: string}|SubtitleRequestSentence $target
     * @param callable(int): bool $wait
     * @param string $name the subtitle's name for the toast, or ''
     * @return array{SubtitleManagerRequestState, SubtitleRequestSentence, null, null, false, bool}
     */
    private function reject(SubtitleManagerRequest $request, array|SubtitleRequestSentence $target, callable $wait, ConnectionsNotRead $notRead, string $name): array
    {
        if ($target instanceof SubtitleRequestSentence) {
            return [SubtitleManagerRequestState::Failed, $target, null, null, false, false];
        }
        ['connection' => $connection, 'lookup' => $lookup, 'path' => $path] = $target;
        $unsent = $this->unsent($connection, $notRead, $name);
        if ($unsent !== null) {
            return [SubtitleManagerRequestState::Failed, $unsent, null, null, false, false];
        }
        $rejection = $this->rejections->forType($connection->type);
        if ($rejection === null) {
            return [SubtitleManagerRequestState::Failed, SubtitleRequestSentence::named($connection->name . ' cannot blacklist a subtitle.', $name, $connection->name . ' cannot blacklist a subtitle, so Tabularr did not send the request about ' . $name . '.'), null, null, false, false];
        }
        // The file as it is before the request, because Bazarr 1.5 can save the next subtitle it
        // finds at the same name inside the request, and that file is not the one asked about.
        $chosen = FileStamp::of($path);
        $answer = $rejection->reject($connection, $lookup)->log($this->resultHandler, __METHOD__);
        // Asked again only while the chosen file is still there: the history's newest download at
        // that name is otherwise the other subtitle, which a second request would delete too. A
        // subtitle manager that did not answer is not asked again.
        if ($answer->isFailure() && !self::unreached($connection, $answer, $notRead) && $this->isStill($path, $chosen) && $wait(SettingsRegistry::SUBTITLE_REJECTION_RETRY_SECONDS)) {
            $answer = $rejection->reject($connection, $lookup)->log($this->resultHandler, __METHOD__);
            self::unreached($connection, $answer, $notRead);
        }
        if ($answer->isSuccess() && $answer->getValue() !== SubtitleDownloadOutcome::Found) {
            return [SubtitleManagerRequestState::Failed, self::notListed($connection, $answer->getValue(), 'blacklist', $name), null, null, false, true];
        }
        // Bazarr 1.5 searches for the next subtitle inside the request, which can take longer
        // than Tabularr waits, so a file that is gone or replaced means Bazarr did it.
        if ($this->isStill($path, $chosen)) {
            return [SubtitleManagerRequestState::Failed, $answer->isFailure()
                ? SubtitleRequestSentence::named($connection->name . ' did not delete and blacklist the subtitle. ' . self::why($connection, $answer), $name, $connection->name . ' did not delete and blacklist ' . $name . '. ' . self::why($connection, $answer))
                : SubtitleRequestSentence::named($connection->name . ' blacklisted the subtitle but did not delete its file, so the file is still beside the video.', $name, $connection->name . ' blacklisted ' . $name . ' but did not delete it, so the file is still beside the video.'), null, null, false, $answer->isSuccess() || self::declined($answer)];
        }
        // The other subtitle now at the name is the row's next content, which the hook Bazarr
        // calls for it, or the next scan, records, so the row is not marked gone.
        if ($this->fileExists($path)) {
            return [SubtitleManagerRequestState::Done, SubtitleRequestSentence::same($connection->name . NameMark::fromStars(' deleted the subtitle, keeps it from being downloaded again, and saved another one at its name, which *New Subtitles* lists in its place.')), null, null, false, false];
        }
        $gone = $this->lifecycle->softDeleteFile($request->mediaFileId, DbClock::now(), DeleteReason::MISSING)->log($this->resultHandler, __METHOD__);
        if ($gone->isFailure()) {
            $this->logger->warning('Tabularr could not record that ' . LogText::name($connection->name) . ' deleted ' . LogText::path($path) . ', so the next scan records it.', LogCategory::forClass(self::class));
        }

        return [SubtitleManagerRequestState::Done, SubtitleRequestSentence::same($connection->name . NameMark::fromStars(' deleted the subtitle, keeps it from being downloaded again, and searches for another one, which *New Subtitles* lists when ') . $connection->name . ' downloads it.'), null, null, false, false];
    }

    /**
     * @param array{connection: Connection, lookup: SubtitleDownloadLookup, path: string}|SubtitleRequestSentence $target
     * @param callable(int): bool $wait
     * @param string $name the subtitle's name for the toast, or ''
     * @return array{SubtitleManagerRequestState, SubtitleRequestSentence, int|null, SubtitleSpeed|null, bool, bool} the state, the sentences, the offset and speed, whether the run stops, and whether the subtitle manager declined
     */
    private function resync(SubtitleManagerRequest $request, array|SubtitleRequestSentence $target, callable $wait, ConnectionsNotRead $notRead, string $name): array
    {
        if ($target instanceof SubtitleRequestSentence) {
            return [SubtitleManagerRequestState::Failed, $target, null, null, false, false];
        }
        ['connection' => $connection, 'lookup' => $lookup, 'path' => $path] = $target;
        $unsent = $this->unsent($connection, $notRead, $name);
        if ($unsent !== null) {
            return [SubtitleManagerRequestState::Failed, $unsent, null, null, false, false];
        }
        $resync = $this->resyncs->forType($connection->type);
        if ($resync === null) {
            return [SubtitleManagerRequestState::Failed, SubtitleRequestSentence::named($connection->name . ' cannot sync a subtitle.', $name, $connection->name . ' cannot sync a subtitle, so Tabularr did not send the request about ' . $name . '.'), null, null, false, false];
        }
        $before = @file_get_contents(WindowsLongPath::forPhp($path));
        if ($before === false) {
            return [SubtitleManagerRequestState::Failed, SubtitleRequestSentence::named('Tabularr could not read the subtitle file, so it did not ask ' . $connection->name . ' to sync it.', $name, 'Tabularr could not read ' . $name . ', so Tabularr did not ask ' . $connection->name . ' to sync it.'), null, null, false, false];
        }
        $extension = strtolower(FileExtension::of($path));
        $this->requests->keepBefore($request->id, $before, $extension)->log($this->resultHandler, __METHOD__);
        $ticket = $resync->resync($connection, $lookup)->log($this->resultHandler, __METHOD__);
        if ($ticket->isFailure()) {
            self::unreached($connection, $ticket, $notRead);
            return [SubtitleManagerRequestState::Failed, SubtitleRequestSentence::named($connection->name . ' did not take the sync. ' . self::why($connection, $ticket), $name, $connection->name . ' did not take the sync of ' . $name . '. ' . self::why($connection, $ticket)), null, null, false, self::declined($ticket)];
        }
        if (!$ticket->getValue()->asked()) {
            return [SubtitleManagerRequestState::Failed, self::notListed($connection, $ticket->getValue()->outcome, 'sync', $name), null, null, false, true];
        }

        $waited = 0;
        $missed = 0;
        $progress = null;
        while ($waited < SettingsRegistry::SUBTITLE_RESYNC_WAIT_SECONDS) {
            if (!$wait(SettingsRegistry::SUBTITLE_RESYNC_POLL_SECONDS)) {
                return [SubtitleManagerRequestState::Failed, SubtitleRequestSentence::named('The task stopped while ' . $connection->name . ' synced the subtitle, so Tabularr does not know what the sync changed.', $name, 'The task stopped while ' . $connection->name . ' synced ' . $name . ', so Tabularr does not know what the sync changed.'), null, null, true, false];
            }
            $waited += SettingsRegistry::SUBTITLE_RESYNC_POLL_SECONDS;
            $read = $resync->progress($connection, $lookup, $ticket->getValue())->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                if (++$missed >= self::MISSED_ANSWERS) {
                    self::unreached($connection, $read, $notRead);

                    return [SubtitleManagerRequestState::Failed, SubtitleRequestSentence::named($connection->name . ' stopped answering while it synced the subtitle. ' . self::why($connection, $read), $name, $connection->name . ' stopped answering while it synced ' . $name . '. ' . self::why($connection, $read)), null, null, false, false];
                }
                continue;
            }
            $missed = 0;
            if ($read->getValue()->ended) {
                $progress = $read->getValue();
                break;
            }
        }
        if ($progress === null) {
            $within = ' within ' . DurationFormatter::words(SettingsRegistry::SUBTITLE_RESYNC_WAIT_SECONDS) . '. Its sync may still end later, and the next scan reads the subtitle then.';

            return [SubtitleManagerRequestState::Failed, SubtitleRequestSentence::named($connection->name . ' did not finish the sync' . $within, $name, $connection->name . ' did not finish the sync of ' . $name . $within), null, null, false, false];
        }

        $after = @file_get_contents(WindowsLongPath::forPhp($path));
        if ($progress->shift === null || $after === false || $after === $before) {
            $ownLog = ' ' . $connection->name . '\'s own log says why, which is often that ffsubsync could not read the video\'s sound.';

            return [SubtitleManagerRequestState::Failed, $progress->shift === null
                ? SubtitleRequestSentence::named($connection->name . '\'s sync ended without changing the subtitle.' . $ownLog, $name, $connection->name . '\'s sync ended without changing ' . $name . '.' . $ownLog)
                : SubtitleRequestSentence::named($connection->name . '\'s sync found that the subtitle already lines up with the video\'s sound, and left it as it was.', $name, $connection->name . '\'s sync found that ' . $name . ' already lines up with the video\'s sound, and left it as it was.'), null, null, false, true];
        }
        $this->recordRewrite($request, $path);
        [$offset, $speed] = $this->moved($before, $after, $extension);

        return [SubtitleManagerRequestState::Done, SubtitleRequestSentence::same(self::movedSentence($connection->name, $offset, $speed)), $offset, $speed, false, false];
    }

    /**
     * The connection to ask, the lookup of the subtitle, and its path, or the sentences that say
     * why the request cannot be sent.
     *
     * @param string $name the subtitle's name for the toast, or ''
     * @return array{connection: Connection, lookup: SubtitleDownloadLookup, path: string}|SubtitleRequestSentence
     */
    private function target(SubtitleManagerRequest $request, string $name): array|SubtitleRequestSentence
    {
        $target = $this->reader->targetOf($request->newSubtitleId)->log($this->resultHandler, __METHOD__);
        if ($target->isFailure()) {
            return SubtitleRequestSentence::same('Tabularr could not read the subtitle\'s row. ' . ReaderMessage::of($target));
        }
        $found = $target->getValue();
        if ($found === []) {
            return SubtitleRequestSentence::named('No subtitle manager connection that is turned on and answers holds this subtitle, so the request was not sent.', $name, 'No subtitle manager that is turned on and answers lists ' . $name . ', so the request was not sent.');
        }
        if ($found['path'] === '' || !$this->fileExists($found['path'])) {
            return SubtitleRequestSentence::named('The subtitle file is no longer at its path, so the request was not sent.', $name, ucfirst($name) . ' is no longer at its path, so the request was not sent.');
        }
        // Library Access set to Read Only after the request was asked still stops it. The toast
        // keeps the refusal's own words after the name, so it keeps its button to the switch.
        $refusal = SubtitleManagerRequestAccess::refusal($this->writePolicy, $found['path']);
        if ($refusal !== '') {
            return SubtitleRequestSentence::named($refusal, $name, 'Tabularr did not send the request about ' . $name . '. ' . $refusal);
        }

        return $found;
    }

    /**
     * Why a request to this subtitle manager is not sent, or null when it is: the subtitle manager
     * did not answer an earlier request of the run, or the connection monitor holds it unavailable.
     * The person pressed a button for this one request, so a held subtitle manager's sentence says
     * that the request was not sent, since when the subtitle manager has been unavailable, as the
     * Connections page of Settings shows it, and what the person can do.
     */
    private function unsent(Connection $connection, ConnectionsNotRead $notRead, string $name): ?SubtitleRequestSentence
    {
        // A subtitle manager left out for an earlier request is still the one the monitor holds,
        // so its later requests say so too, rather than that it did not answer, which it was never asked.
        if ($notRead->wasLeftOut($connection->id) || !$notRead->has($connection->id) && $this->reach->heldUnavailable($connection, $notRead)) {
            $since = rtrim($notRead->briefly($connection->id), '.');
            $because = ' was not sent, because ' . ($since !== '' ? $since : $connection->name . ' is unavailable')
                . '. Check ' . $connection->name . NameMark::fromStars(' on the *Connections* page of *Settings*, and try again once it is available.');

            return SubtitleRequestSentence::named('The request' . $because, $name, 'The request about ' . $name . $because);
        }
        if ($notRead->has($connection->id)) {
            return SubtitleRequestSentence::named($connection->name . ' did not answer an earlier request of this run, so Tabularr did not send this one.', $name, $connection->name . ' did not answer an earlier request of this run, so Tabularr did not send the request about ' . $name . '.');
        }

        return null;
    }

    /**
     * Whether a failed answer means the subtitle manager did not answer or refused the API key,
     * which adds it to the run's connections not read, rather than an answer about this one
     * subtitle.
     *
     * @param Result<mixed> $answer
     */
    private static function unreached(Connection $connection, Result $answer, ConnectionsNotRead $notRead): bool
    {
        $failure = $answer->isFailure() ? ConnectionFailure::of($answer) : null;
        if ($failure === null || $failure->answered() && $failure !== ConnectionFailure::CredentialRefused) {
            return false;
        }
        $notRead->failed($connection, $failure);

        return true;
    }

    /**
     * Why a request failed, as a person reads it. A subtitle manager that was not reached, or
     * that refused the API key, is the sentence the Test button words for the connection, because
     * the failure's own message ends with the request the client sent, which the client already
     * logged for the Events page. Any other failure, such as the subtitle manager declining in
     * its own words, is its own message.
     *
     * @param Result<mixed> $answer
     */
    private static function why(Connection $connection, Result $answer): string
    {
        $failure = ConnectionFailure::of($answer);
        if ($failure === null || $failure->answered() && $failure !== ConnectionFailure::CredentialRefused) {
            return ReaderMessage::of($answer);
        }

        return $failure->sentence($connection->name, ConnectionFailure::addressOf($connection), ConnectionFailure::credentialOf($connection->type));
    }

    /**
     * What the line New Subtitles showed when the requests were asked says once the run ended:
     * the request's own sentence when the run sent one that did what it asked, nothing when that
     * one did not, because its toast said why, and otherwise how many of them did what was asked,
     * by the connections' names, because each row says how its own request ended.
     *
     * @param list<string> $names    the connections the run asked
     * @param list<string> $messages each request's sentence, in the order they ended
     */
    public static function endedSentence(SubtitleManagerRequestAction $action, array $names, int $done, int $total, array $messages): string
    {
        if ($total === 1 && count($messages) === 1) {
            return $done === 1 ? $messages[0] : '';
        }
        $who = $names === [] ? 'The subtitle manager' : ListWords::joined($names);
        $subtitles = CountFormatter::withNoun($total, 'subtitle', 'subtitles');
        [$did, $didNot] = $action === SubtitleManagerRequestAction::Reject
            ? ['deleted and blacklisted', 'did not delete and blacklist']
            : ['synced', 'did not sync'];

        return match (true) {
            $done === $total => $who . ' ' . $did . ' ' . $subtitles . '.',
            $done === 0 => $who . ' ' . $didNot . ' ' . $subtitles . '. The row of each subtitle says why.',
            default => $who . ' ' . $did . ' ' . CountFormatter::format($done) . ' of ' . $subtitles . '. The row of each other subtitle says why.',
        };
    }

    /**
     * Whether a failed answer is the subtitle manager declining in its own words, as
     * {@see SubtitleManagerRefusal} marks it, rather than no answer or a refused API key.
     *
     * @param Result<mixed> $answer
     */
    private static function declined(Result $answer): bool
    {
        return $answer->isFailure() && $answer->getFailureReason() === SubtitleManagerRefusal::Declined;
    }

    private static function notListed(Connection $connection, SubtitleDownloadOutcome $outcome, string $verb, string $name): SubtitleRequestSentence
    {
        $differ = ' for a video whose IDs differ from those of the Sonarr or the Radarr it follows, so Tabularr did not ask it to ' . $verb . ' the subtitle.';
        $nothing = ', so ' . $connection->name . ' has nothing to ' . $verb . '.';

        return $outcome === SubtitleDownloadOutcome::OtherIds
            ? SubtitleRequestSentence::named($connection->name . ' lists this subtitle' . $differ, $name, $connection->name . ' lists ' . $name . $differ)
            : SubtitleRequestSentence::named($connection->name . '\'s history lists no download of this subtitle' . $nothing, $name, $connection->name . '\'s history lists no download of ' . $name . $nothing);
    }

    /**
     * Records the version the sync wrote at the same path as Tabularr's own rewrites are, so the
     * New Subtitles row follows it with the state it has, and the request follows it too, so the
     * row keeps saying what the sync moved. Tabularr asked for the sync, so it is Tabularr's work,
     * which never puts a checked subtitle back.
     */
    private function recordRewrite(SubtitleManagerRequest $request, string $path): void
    {
        $registered = $this->lifecycle->registerProducedFile($request->mediaFileId, $path, DbClock::now(), $this->edgeHashes->forFile($path))->log($this->resultHandler, __METHOD__);
        if ($registered->isFailure()) {
            return;
        }
        $newFileId = $registered->getValue()['new_media_file_id'];
        $this->checks->subtitleRewritten($request->mediaFileId, $newFileId, SubtitleRewrite::ByTabularr)->log($this->resultHandler, __METHOD__);
        $this->requests->followFile($request->id, $newFileId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * What the sync moved, as Basic Sync names a change that lines the subtitle before the sync
     * up with the subtitle after it, or nulls when the comparison is not sure.
     *
     * @return array{int|null, SubtitleSpeed|null}
     */
    private function moved(string $before, string $after, string $extension): array
    {
        $old = $this->cues->fromText($before, $extension, 'before')->log($this->resultHandler, __METHOD__);
        $new = $this->cues->fromText($after, $extension, 'after')->log($this->resultHandler, __METHOD__);
        if ($old->isFailure() || $new->isFailure()) {
            return [null, null];
        }
        $match = SubtitleTimingComparison::compare(DialogueCues::of($old->getValue()), DialogueCues::of($new->getValue()));

        return $match->found ? [$match->offsetMs, $match->speed] : [null, null];
    }

    /** What a finished sync says it moved, such as "Bazarr's sync moved it 1.3 seconds later." */
    public static function movedSentence(string $service, ?int $offsetMs, ?SubtitleSpeed $speed): string
    {
        if ($offsetMs === null || $speed === null) {
            return $service . '\'s sync changed the subtitle\'s timing. Compare shows how.';
        }
        $moved = abs($offsetMs) < SubtitleSyncShift::UNNOTICED_MS ? '' : 'moved it ' . DurationFormatter::offsetWords($offsetMs) . ($offsetMs > 0 ? ' later' : ' earlier');
        $sped = $speed === SubtitleSpeed::None ? '' : 'changed its speed from ' . $speed->label() . ' frames a second';

        return match (true) {
            $moved !== '' && $sped !== '' => $service . '\'s sync ' . $sped . ' and ' . $moved . '.',
            $sped !== '' => $service . '\'s sync ' . $sped . '.',
            $moved !== '' => $service . '\'s sync ' . $moved . '.',
            default => $service . '\'s sync changed the subtitle\'s timing by less than a frame.',
        };
    }

    /**
     * Records how the request ended with the row's sentence, and raises the toast of a failed
     * one with the toast's, which names the subtitle.
     */
    private function end(SubtitleManagerRequest $request, SubtitleManagerRequestState $state, SubtitleRequestSentence $sentence, ?int $offsetMs = null, ?SubtitleSpeed $speed = null): void
    {
        $this->requests->end($request->id, $state, $sentence->row, time(), $offsetMs, $speed)->log($this->resultHandler, __METHOD__);
        $this->notifier->changed();
        if ($state === SubtitleManagerRequestState::Failed) {
            $this->notifier->requestFailed($sentence->toast);
        }
    }

    /**
     * Whether the file at the path is still the one the stamp was taken of, so no other file took
     * its name. The subtitle manager deletes or replaces the file from another computer, often
     * over a network mount, whose `stat()` can still answer with the file it cached, so the file
     * is opened to ask.
     */
    private function isStill(string $path, ?FileStamp $chosen): bool
    {
        return $chosen === null ? $this->fileExists($path) : $chosen->matches(FileStamp::ofOpened($path));
    }

    /**
     * Whether a file is at the path, asked by opening it, as {@see isStill()} says why. A file
     * that is there but cannot be opened is asked with `is_file()`, which the failed open made
     * the mount look up again.
     */
    private function fileExists(string $path): bool
    {
        if (FileStamp::ofOpened($path) !== null) {
            return true;
        }
        clearstatcache(true, WindowsLongPath::forPhp($path));

        return is_file(WindowsLongPath::forPhp($path));
    }
}
