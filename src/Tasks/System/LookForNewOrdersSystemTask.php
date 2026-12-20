<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\ShowRefresh;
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
 * Look for New Orders, from the Set Episode Order in Media Servers dialog: for each series, Tabularr fetches
 * its orders from TMDB and TVDB again and asks the run's media server to refresh it, which is when Plex
 * adds an order TMDB offers, and forgets what the dialog read of it, so the dialog reads it from the
 * server again.
 *
 * It runs as a job rather than in the web request, because each series asks TMDB, TVDB, and the server,
 * and a dialog of twenty series would hold a web worker while every other page waited for one.
 * Each series is a progress line the dialog shows over Mercure, and the closing sentence says what
 * was done.
 *
 * A provider or the media server that does not answer is named once at the start of that sentence
 * with why, and is not asked again for the series after it. One the connection monitor holds
 * unavailable is not asked at all, and the sentence says since when. The run then ends Completed
 * with errors, because what the others answered was still done.
 */
#[ReadsConnections]
final readonly class LookForNewOrdersSystemTask implements ExecutableTask
{
    /** The one media server connection, by row id. */
    public const string OPTION_CONNECTION = 'connection_ids';

    /** The series, by title id. */
    public const string OPTION_SERIES = 'series';

    /** What the run did about one connection that did not answer, after "so". */
    public const string NOT_READ_ONE = 'Tabularr did not look for new orders there';

    /** What the run did about several connections that did not answer, after "so". */
    public const string NOT_READ_MANY = 'Tabularr did not look for new orders there';

    public function __construct(
        private OrderServerFactory $servers,
        private ConnectionRegistry $connections,
        private ConnectionRepository $repository,
        private EpisodeOrderFetch $fetch,
        private ShowRefresh $refresh,
        private TaskDeadline $deadline,
        private ResultHandler $resultHandler,
        private ConnectionReach $reach,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $asked = $this->asked($context)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return Result::invalidArgumentFailure(ReaderMessage::of($asked), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $asked = $this->asked($context)->log($this->resultHandler, __METHOD__);
        if ($asked->isFailure()) {
            return $asked;
        }
        [$connection, $titleIds] = $asked->getValue();
        $allowed = $connection->allows(ConnectionChange::EpisodeOrders);
        $available = $this->fetch->available();
        $notRead = $this->reach->notRead();
        foreach ([ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb] as $scheme) {
            $provider = $this->fetch->connectionFor($scheme);
            if ($provider !== null) {
                $this->reach->heldUnavailable($provider, $notRead);
            }
        }
        $serverHeld = $this->reach->heldUnavailable($connection, $notRead);
        $fetched = 0;
        $refreshed = 0;
        $notHeld = 0;
        $problems = [];
        $providers = [];
        foreach ($titleIds as $index => $titleId) {
            if ($reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null) {
                break;
            }
            $reporter->emit('running', intdiv(100 * $index, count($titleIds)), self::progress($index + 1, count($titleIds)), null, 'info');
            if ($available) {
                $got = $this->fetch->fetch($titleId, $notRead)->log($this->resultHandler, __METHOD__);
                $fetched += $got->isSuccess() && $got->getValue() !== [] ? 1 : 0;
                foreach ($got->isSuccess() ? $got->getValue() : [] as $provider) {
                    $providers[$provider] = true;
                }
                $problems[] = $got->isFailure() ? ReaderMessage::of($got) : '';
            }
            if ($serverHeld || $notRead->has($connection->name)) {
                continue;
            }
            $done = $allowed
                ? $this->refresh->refresh($connection, $titleId)->log($this->resultHandler, __METHOD__)
                : $this->refresh->forget($connection, [$titleId])->log($this->resultHandler, __METHOD__);
            $refreshed += $allowed && $done->isSuccess() ? 1 : 0;
            $failure = $done->isFailure() ? ConnectionFailure::of($done) : null;
            if ($failure !== null) {
                // The server is named once at the start of the message and not asked again.
                $notRead->failed($connection, $failure);
                continue;
            }
            if (ShowRefresh::isNotHeld($done)) {
                // Counted and said once below, because the server's own sentence names one series.
                $notHeld++;
                continue;
            }
            $problems[] = $done->isFailure() ? ReaderMessage::of($done) : '';
        }
        if ($notHeld > 0) {
            $problems[] = self::notHeld(OrderServer::labelOf($connection), $notHeld, count($titleIds));
        }
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }
        $problems = array_values(array_unique(array_filter($problems, static fn(string $problem): bool => $problem !== '')));
        $serverRead = !$notRead->has($connection->name);
        $message = trim($notRead->sentences(self::NOT_READ_ONE, self::NOT_READ_MANY) . ' '
            . self::sentence(OrderServer::labelOf($connection), $fetched, $refreshed, $allowed, $problems, array_keys($providers), $serverRead));
        $withErrors = $problems !== [] || !$notRead->isEmpty();

        // The series whose orders were fetched again are the run's count, which the results bar shows.
        $outcome = new SystemTaskOutcome($message, $fetched > 0 || $refreshed > 0 || $withErrors, $withErrors, count: SystemTaskCount::all($fetched, 'series', 'series', 'fetched again'), onlyUnavailableConnections: $problems === [] && $this->reach->namesOnlyUnavailable($notRead));

        return Result::successWithObject($outcome, $outcome->terminalMessage())
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many of the run's shows the server does not hold, as "Plex does not hold 2 of the 3
     * shows.", which counts them in the word the run's line uses for what the server refreshes,
     * because the results bar counts the series in "series".
     */
    public static function notHeld(string $label, int $notHeld, int $asked): string
    {
        return match (true) {
            $asked <= 1 => $label . ' does not hold the show.',
            $notHeld >= $asked => $label . ' holds none of the ' . CountFormatter::format($asked) . ' shows.',
            default => $label . ' does not hold ' . CountFormatter::format($notHeld) . ' of the ' . CountFormatter::format($asked) . ' shows.',
        };
    }

    /** The progress line of the series a run is at, such as "Looking for new orders of 3 of 20 series…". */
    public static function progress(int $at, int $of): string
    {
        return 'Looking for new orders of ' . CountFormatter::format($at) . ' of ' . CountFormatter::format($of) . ' series…';
    }

    /**
     * The line under the task's name: which providers answered again, what became of the refresh
     * the media server was asked for, and each problem once. How many series were fetched again is
     * the run's count, which the results bar shows. A connection that allows the refresh but got none means the server did not take
     * the request, and the problems after it say why.
     *
     * @param string $label The name of the server's type, such as Plex or Jellyfin, which the dialog's
     *                      Read Again button names too.
     * @param list<string> $problems
     * @param list<string> $providers The names of the providers that answered, such as TMDB and TVDB.
     * @param bool $serverRead Whether the server was asked, which it was not when it did not answer or
     *                         the connection monitor held it unavailable, which the sentence before
     *                         this one says already.
     */
    public static function sentence(string $label, int $fetched, int $refreshed, bool $allowed, array $problems, array $providers = [], bool $serverRead = true): string
    {
        $sentences = [];
        if ($fetched > 0) {
            $from = $providers === [] ? 'their metadata providers' : ListWords::joined($providers);
            $sentences[] = 'The orders came from ' . $from . '.';
        }
        $sentences[] = match (true) {
            !$serverRead && $refreshed === 0 => '',
            $refreshed > 0 => 'Tabularr asked ' . $label . ' for a metadata refresh of ' . ($refreshed === 1 ? 'one show' : CountFormatter::format($refreshed) . ' shows')
                . '. ' . $label . ' takes a few seconds for each one, so an order it adds after that shows when you press Read Again from ' . $label . ' or open the dialog again.',
            $allowed => $label . ' did not take the request for a metadata refresh of the show.',
            default  => 'Tabularr did not ask ' . $label . ' for a metadata refresh of the show, because Allow Setting Episode Orders is off in its connection.',
        };

        return implode(' ', array_filter([...$sentences, ...$problems], static fn(string $sentence): bool => $sentence !== ''));
    }

    /** @return Result<array{Connection, list<int>}> */
    private function asked(TaskExecutionContext $context): Result
    {
        $config = $context->getConfig();
        $rowId = Cast::toUniquePositiveIntList($config[self::OPTION_CONNECTION] ?? null)[0] ?? 0;
        $row = $this->repository->resolveById($rowId);
        if ($row->isFailure()) {
            return $row;
        }
        $connection = $this->connections->getConnection($row->getValue()['config_key'] ?? '');
        if ($connection === null || !array_any($this->servers->connections(), static fn(Connection $of): bool => $of->id === $connection->id)) {
            return self::refused('The media server is off, deleted, or has no episode orders.');
        }
        $titleIds = Cast::toUniquePositiveIntList($config[self::OPTION_SERIES] ?? null);

        return $titleIds === [] ? self::refused('No series was chosen.') : Result::successWithArray([$connection, $titleIds]);
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
