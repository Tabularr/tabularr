<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionReach;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * Fetch Other Orders over the whole library: every series whose episode orders TMDB or TVDB were
 * never fetched gets them, so a library Tabularr scanned before every series held every order
 * catches up once. A scan fetches the orders of each series it finds, so a new install needs no run.
 * The first start after an update from a version whose scans did not fetch every order starts it by
 * itself, through {@see FetchOtherOrdersOwed} and {@see FetchOtherOrdersCatchUpDuty}. A run that
 * reaches its end with an answer for every series, whoever started it, settles that, so it is not
 * started by itself again. A series TMDB or TVDB has not answered for yet keeps the owed run owed,
 * and the task asks it again by itself after the wait of an owed fetch,
 * {@see SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS}, until every series has had an
 * answer. A provider that says it holds no such series or order has answered.
 *
 * Only what Tabularr does not hold is asked for: a series whose orders were fetched costs no
 * request, and a run that stops partway, at its time limit or when a provider ends it, leaves the
 * rest for the next run. Each page of series reads its records in one call and its orders in
 * another, so the requests run at the provider client's concurrency.
 *
 * A provider that did not answer, or refused the key, is named with why in the sentence that
 * leads the message, through {@see \App\Connections\Registry\ConnectionsNotRead}, and one the
 * connection monitor holds unavailable is not asked. Either leaves the run completed with errors.
 */
#[ReadsConnections]
final readonly class FetchOtherOrdersSystemTask implements ExecutableTask
{
    /** The series one page reads, whose records and orders each go out in one call. */
    public const int PAGE = 50;

    /** What the run does about one provider it could not read, and about several. */
    public const string NOT_READ_ONE = 'the next run asks it again';
    public const string NOT_READ_MANY = 'the next run asks them again';

    /** What the run an update owed does about one provider it could not read, and about several. */
    public const string ASKED_AGAIN_ONE = 'Tabularr asks for the orders it offers again by itself after a wait';
    public const string ASKED_AGAIN_MANY = 'Tabularr asks for the orders they offer again by itself after a wait';

    public function __construct(
        private EpisodeOrderFetch $fetch,
        private TaskDeadline $deadline,
        private ResultHandler $resultHandler,
        private ConnectionReach $reach,
        private FetchOtherOrdersOwed $owed,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return $this->fetch->available()
            ? Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::invalidArgumentFailure('Neither TMDB nor TVDB is connected, so there are no orders to fetch. Add one under ' . NameMark::of(SettingsPath::Connections->value) . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $schemes = array_values(array_filter([ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb], $this->fetch->availableFor(...)));
        $missing = array_map($this->fetch->countMissing(...), $schemes);
        $total = array_sum($missing);
        $seen = 0;
        /** @var array<int, true> $fetched the series whose orders were kept, each once though both providers answered */
        $fetched = [];
        $requests = 0;
        $providers = [];
        $problems = [];
        $notRead = $this->reach->notRead();
        /** @var array<string, true> $unread the providers the run could not read, by label */
        $unread = [];
        foreach ($schemes as $index => $scheme) {
            // A provider the connection monitor holds unavailable is not asked, because no
            // request can succeed, and the message says since when and why.
            $connection = $this->fetch->connectionFor($scheme);
            if ($connection !== null && $this->reach->heldUnavailable($connection, $notRead)) {
                $unread[self::providerLabel($scheme)] = true;
                continue;
            }
            $after = 0;
            $seenHere = 0;
            while (true) {
                if ($reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null) {
                    break 2;
                }
                $page = $this->fetch->fetchMissingPage($scheme, $after, self::PAGE)->log($this->resultHandler, __METHOD__);
                if ($page->isFailure()) {
                    $problems[] = ReaderMessage::of($page);
                    break;
                }
                $done = $page->getValue();
                if ($done['last'] === 0) {
                    break;
                }
                $after = $done['last'];
                $seen += $done['series'];
                $seenHere += $done['series'];
                $fetched += array_fill_keys($done['fetched'], true);
                $requests += $done['requests'];
                if ($done['fetched'] !== []) {
                    $providers[self::providerLabel($scheme)] = true;
                }
                $reporter->emit('running', $total > 0 ? min(99, intdiv(100 * $seen, $total)) : 0, self::progress(self::providerLabel($scheme), $seenHere, $missing[$index] ?? 0), null, 'info');
                // A provider that ended the run, or answered nothing on a page, is named once.
                if ($done['failure'] !== null && ($done['stopped'] || $done['fetched'] === []) && $connection !== null) {
                    $notRead->failed($connection, $done['failure']);
                    $unread[self::providerLabel($scheme)] = true;
                    break;
                }
                if ($done['stopped']) {
                    $problems[] = self::providerLabel($scheme) . ' ended the run before Tabularr had asked about them all, so the next run asks for the rest.';
                    break;
                }
            }
        }
        // The series it did not reach have no orders yet, so the next run asks only for those.
        $stopped = $this->deadline->runLimitStop('Fetch Other Orders', $fetched !== [] ? 'it fetched the orders of ' . CountFormatter::withNoun(count($fetched), 'series', 'series') : '');
        if ($stopped !== null) {
            return $stopped;
        }
        $waiting = [];
        foreach ($schemes as $scheme) {
            $count = $this->fetch->countAwaiting($scheme);
            if ($count > 0) {
                $waiting[self::providerLabel($scheme)] = $count;
            }
        }
        // The run an update owed is done once every series has had an answer, or a person stopped
        // the run. Otherwise it stays owed and asks the rest again after a wait.
        $owed = $this->owed->owed()->log($this->resultHandler, __METHOD__);
        $again = $waiting !== [] && !$reporter->isCancelRequested() && $owed->isSuccess() && $owed->getValue();
        if ($again) {
            $this->owed->askAgainAt(DbClock::fromTimestamp(time() + SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS * 3600))->log($this->resultHandler, __METHOD__);
        } else {
            $this->owed->settle()->log($this->resultHandler, __METHOD__);
        }
        // The providers that did not answer lead, so the part of the line the Tasks row shows
        // before it is cut names them, with what Tabularr does about them. The sentence that counts
        // the series still waiting says it again only for a provider the lead does not name.
        $lead = $again ? $notRead->sentences(self::ASKED_AGAIN_ONE, self::ASKED_AGAIN_MANY) : $notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY);
        $named = array_diff_key($waiting, $unread) === [];
        $message = implode(' ', array_filter([$lead, self::sentence(count($fetched), $requests, array_keys($providers), $problems, $notRead->isEmpty() && $waiting === []), self::waitingSentence($waiting, $again, $named)], static fn(string $part): bool => $part !== ''));
        $errors = $problems !== [] || !$notRead->isEmpty() || $waiting !== [];
        // The series fetched are the run's count, which the results bar shows. A run that fetched
        // nothing while a provider did not answer counts nothing, because "No changes needed" would
        // hide the series it could not ask about.
        $count = $fetched === [] && $errors ? null : SystemTaskCount::all(count($fetched), 'series', 'series', 'fetched');
        // A series that waits for a provider the lead names is part of that provider's outage.
        $onlyOutages = $problems === [] && $named ? $this->reach->onlyOutages($notRead) : null;
        $outcome = new SystemTaskOutcome($message, $fetched !== [] || $errors, $errors, count: $count, onlyOutages: $onlyOutages);

        return Result::successWithObject($outcome, $outcome->terminalMessage())
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many series still wait for an answer from each provider, such as "2 series still wait for
     * an answer from TMDB and 1 from TVDB", and who asks them again: the task by itself, where an
     * update owes the run, and otherwise a later run. The count alone when the sentence before it
     * names every such provider with what Tabularr does about it, and '' when none waits.
     *
     * @param array<string, int> $waiting The series that wait, by provider.
     * @param bool $named Whether the sentence before names every provider in `$waiting` and says who asks again.
     */
    public static function waitingSentence(array $waiting, bool $byItself, bool $named = false): string
    {
        if ($waiting === []) {
            return '';
        }
        $parts = [];
        // The results bar counts series, so the line counts what each provider still owes in other words.
        $owes = [];
        foreach ($waiting as $provider => $count) {
            $owes[] = $provider . ' still owes ' . CountFormatter::format($count) . ' more';
        }
        $owing = implode(' and ', $owes);
        if ($named) {
            return $owing . '.';
        }
        $their = array_sum($waiting) === 1 ? 'its' : 'their';

        return $owing . ($byItself
            ? ', so Tabularr asks for ' . $their . ' episode orders again by itself after a wait.'
            : NameMark::fromStars(', so a later run of *Fetch Other Orders* asks for ') . $their . ' episode orders again.');
    }

    /**
     * The progress line, such as "Asking TVDB for the orders of 150 of 10,900 series…", which counts
     * the series of the provider it asks now, because the run asks one provider after the other.
     */
    public static function progress(string $provider, int $at, int $of): string
    {
        return 'Asking ' . $provider . ' for the orders of ' . CountFormatter::format($at) . ' of ' . CountFormatter::withNoun(max($at, $of), 'series', 'series') . '…';
    }

    /**
     * The closing sentence: how many series got their orders, each counted once though both
     * providers answered for it, and from which providers, with how many requests, or that every
     * series holds its orders already, and each problem once.
     *
     * @param list<string> $providers
     * @param list<string> $problems
     * @param bool $allRead Whether every provider was read, without which a run that fetched
     *                      nothing cannot say that every series holds its orders, and the
     *                      sentence before this one says why nothing was fetched.
     */
    public static function sentence(int $fetched, int $requests, array $providers, array $problems, bool $allRead = true): string
    {
        $first = match (true) {
            $fetched > 0 => 'Tabularr asked ' . ListWords::joined($providers) . ' for the episode orders in ' . CountFormatter::withNoun($requests, 'request', 'requests') . '.',
            $allRead => 'Every series holds the episode orders its metadata providers offer, so nothing was fetched.',
            default => '',
        };

        return implode(' ', array_filter([$first, ...array_values(array_unique($problems))], static fn(string $sentence): bool => $sentence !== ''));
    }

    private static function providerLabel(ExternalIdScheme $scheme): string
    {
        return $scheme === ExternalIdScheme::Tmdb ? 'TMDB' : 'TVDB';
    }
}
