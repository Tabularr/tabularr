<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyWithBacklog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\MediaServer\Notify\RequestPacer;
use App\MediaServer\Notify\RescanConnections;
use App\MediaServer\SeriesWriters\SeriesWriterClaim;
use App\MediaServer\SeriesWriters\SeriesWriters;
use Override;
use Throwable;

/**
 * Asks the media servers to read the NFO files that runs of Write NFO Files wrote, once each run is over.
 *
 * A pass sends one request at most, through {@see RequestPacer::paceNow()}, so it waits for neither the gap
 * between two requests to a server nor another process's request. Each server is asked once per title, and
 * where its reader held a title for the end of a ledger, which is one run of Write NFO Files, once more after
 * the last title of the ledger, for one library scan of each whole library in place of each title the server
 * reaches only through its whole library. A
 * server that does not answer is left alone for five minutes and asked again, and after a day a warning
 * names it and what it was not asked. A series another task holds in {@see SeriesWriters} is asked once
 * that task lets it go, with the same day and the same warning.
 *
 * @phpstan-type Pending = array{server: string, title: string, connections: list<string>, last?: true}
 */
final class NfoReadDuty implements BackgroundDuty, DutyWithBacklog
{
    private const int TICK_SECONDS = 15;

    /** How long a server that did not answer, or a held series, is left alone. */
    private const int AGAIN_SECONDS = 300;

    /** How long either is asked about at all. */
    private const int GIVE_UP_SECONDS = 86400;

    /** The name a claim of this duty carries, which another task names when it waits. */
    private const string CLAIM = 'Write NFO Files';

    private ?float $lastLook = null;

    /**
     * @var list<array{ledger: NfoReadLedger, titles: array<string, array{id: int, kind: string, folder: string, files: list<string>}>, pending: array<int, Pending>, held: list<Pending>}>
     */
    private array $owed = [];

    /** @var array<string, array{first: float, next: float, reason: string}> by server */
    private array $away = [];

    /** @var array<string, array{first: float, next: float, reason: string}> by series folder */
    private array $held = [];

    public function __construct(
        private readonly NfoReadLedgers $ledgers,
        private readonly NfoReadServers $servers,
        private readonly RequestPacer $pacer,
        private readonly SeriesWriters $writers,
        private readonly Config $config,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
    ) {}

    /** Whether a media server still owes a read of the NFO files written for it. */
    #[Override]
    public function hasBacklog(): bool
    {
        return $this->owed !== [];
    }

    #[Override]
    public function name(): string
    {
        return 'nfo-reads';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        $now = $this->clock->now();
        if ($this->lastLook === null) {
            return 0;
        }
        $next = $this->lastLook + self::TICK_SECONDS;
        foreach ($this->owed as $owed) {
            foreach ($owed['pending'] as $pending) {
                $next = min($next, max($now + 1, $this->away[$pending['server']]['next'] ?? $now, $this->held[$pending['title']]['next'] ?? $now));
            }
        }

        return max(0, (int) ceil($next - $now));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        // A server that does not answer holds none of the runs that come after.
        if ($this->lastLook === null || $this->clock->now() - $this->lastLook >= self::TICK_SECONDS) {
            $this->lastLook = $this->clock->now();
            $this->look();
        }

        return $this->askOne() ? Result::success() : Result::noOp();
    }

    /** The files stay, so the next runner asks what this one did not. */
    #[Override]
    public function shutdown(): void
    {
        foreach ($this->owed as $owed) {
            $owed['ledger']->release();
        }
        $this->owed = [];
    }

    private function look(): void
    {
        $keys = null;
        foreach ($this->ledgers->over() as $ledger) {
            ['titles' => $titles, 'settled' => $settled] = $ledger->contents();
            /** @var array<string, Pending> $pending */
            $pending = [];
            foreach ($titles as $titlePath => $title) {
                $titlePath = (string) $titlePath;
                foreach ($this->servers->covering($titlePath) as $connection) {
                    if (isset($settled[NfoReadLedger::key($connection->id, $titlePath)])) {
                        continue;
                    }
                    $keys ??= $this->servers->keys();
                    $server = $this->servers->serverOf($connection, $keys);
                    $pending[$server . "\0" . $titlePath] ??= ['server' => $server, 'title' => $titlePath, 'connections' => []];
                    $pending[$server . "\0" . $titlePath]['connections'][] = $connection->id;
                }
            }
            if ($pending === []) {
                $ledger->finish();
                continue;
            }
            // After every title, each server is asked once for what its reader held for the end.
            foreach ($pending as $one) {
                $pending["\0last\0" . $one['server']] ??= ['server' => $one['server'], 'title' => '', 'connections' => [], 'last' => true];
                $pending["\0last\0" . $one['server']]['connections'] = array_values(array_unique([...$pending["\0last\0" . $one['server']]['connections'], ...$one['connections']]));
            }
            $this->logger->verbose(sprintf('Media servers are owed %s to read NFO files.', CountFormatter::withNoun(count($pending), 'request', 'requests')), LogCategory::forClass(self::class));
            $this->owed[] = ['ledger' => $ledger, 'titles' => $titles, 'pending' => array_values($pending), 'held' => []];
        }
    }

    /** Whether a request left. */
    private function askOne(): bool
    {
        $now = $this->clock->now();
        foreach ($this->owed as $l => $owed) {
            foreach ($owed['pending'] as $p => $pending) {
                if (($this->away[$pending['server']]['next'] ?? 0.0) > $now || ($this->held[$pending['title']]['next'] ?? 0.0) > $now) {
                    continue;
                }
                if (isset($pending['last'])) {
                    if (array_any($owed['pending'], static fn(array $other): bool => !isset($other['last']) && $other['server'] === $pending['server'])) {
                        continue;
                    }
                    // A server none of whose titles was held for the end is asked nothing more.
                    if (!array_any($owed['held'], static fn(array $held): bool => $held['server'] === $pending['server'])) {
                        $this->settle($l, $p);
                        continue;
                    }
                    $ran = $this->pacer->paceNow($pending['server'], $this->config->settingInt('library.media_server_notify_gap_ms'), function () use ($l, $p, $pending, $now): void {
                        $this->askLast($l, $p, $pending, $now);
                    });
                    $this->tidy();

                    return $ran;
                }
                $title = $owed['titles'][$pending['title']];
                $claim = $title['kind'] === MediaKind::Series->value ? $this->claim($pending['title'], $now) : null;
                if ($claim === false) {
                    continue;
                }
                try {
                    $ran = $this->pacer->paceNow($pending['server'], $this->config->settingInt('library.media_server_notify_gap_ms'), function () use ($l, $p, $pending, $title, $now): void {
                        $this->ask($l, $p, $pending, $title, $now);
                    });
                } finally {
                    $claim?->release();
                }
                $this->tidy();

                return $ran;
            }
        }
        $this->tidy();

        return false;
    }

    /**
     * Holds the series while its server is asked, or false where another task holds it. A claim that
     * cannot be noted is no hold, as it holds nothing for the other tasks either.
     */
    private function claim(string $titlePath, float $now): SeriesWriterClaim|false|null
    {
        $opened = $this->writers->open(self::CLAIM);
        if ($opened->isFailure()) {
            return null;
        }
        $claim = $opened->getValue();
        $taken = $this->writers->take($claim, [$titlePath]);
        if ($taken->isSuccess()) {
            unset($this->held[$titlePath]);

            return $claim;
        }
        $claim->release();
        if (!$taken->isRuntimeFailure()) {
            return null;
        }
        $first = $this->held[$titlePath]['first'] ?? $now;
        $this->held[$titlePath] = ['first' => $first, 'next' => $now + self::AGAIN_SECONDS, 'reason' => $taken->getMessage()];
        if ($now - $first >= self::GIVE_UP_SECONDS) {
            $this->logger->warning(sprintf('No media server was asked to read the NFO files of %s, because another task held the series for a day: %s Refresh the series in each server to have it read them.', LogText::path($titlePath), $taken->getMessage()), LogCategory::forClass(self::class));
            $this->settleTitle($titlePath);
            unset($this->held[$titlePath]);
        }

        return false;
    }

    /**
     * @param Pending $pending
     * @param array{id: int, kind: string, folder: string, files: list<string>} $title
     */
    private function ask(int $l, int $p, array $pending, array $title, float $now): void
    {
        $connection = $this->servers->connection($pending['connections'][0]);
        $reader = $connection === null ? null : $this->servers->readerFor($connection);
        $kind = MediaKind::tryFrom($title['kind']);
        if ($connection === null || $reader === null || $kind === null) {
            $this->settle($l, $p);

            return;
        }
        $items = $this->servers->items($title['id'], $connection->id);
        try {
            $answer = $items->isFailure() ? $items : $reader->read($connection, $this->servers->baseUrl($connection), new NfoReadTitle($title['id'], $kind, $title['folder'], $title['files'], $items->getValue()));
        } catch (Throwable $e) {
            $answer = Result::runtimeFailure($e->getMessage());
        }
        if ($answer->isSuccess()) {
            unset($this->away[$pending['server']]);
            if ($answer->getValue() === NfoReadAnswer::Held) {
                // Settled once the request held for the end of the ledger has gone, so a runner
                // that stops before then asks about the title again.
                $this->owed[$l]['held'][] = $pending;
                unset($this->owed[$l]['pending'][$p]);

                return;
            }
            if ($answer->getValue() === NfoReadAnswer::NotRead) {
                $this->logger->verbose(RescanConnections::nameOf($connection) . ' was not asked to read the NFO files of ' . LogText::name($pending['title']) . ', because no library of it that holds the title reads NFO files.', LogCategory::forClass(self::class));
            } else {
                $this->logger->debug(RescanConnections::nameOf($connection) . ' was asked to read the NFO files of ' . LogText::name($pending['title']) . '.', LogCategory::forClass(self::class));
            }
            $this->settle($l, $p);

            return;
        }
        $first = $this->away[$pending['server']]['first'] ?? $now;
        $this->away[$pending['server']] = ['first' => $first, 'next' => $now + self::AGAIN_SECONDS, 'reason' => $answer->getMessage()];
        $this->logger->verbose(RescanConnections::nameOf($connection) . ' did not answer, so it is asked to read the NFO files again in five minutes: ' . $answer->getMessage(), LogCategory::forClass(self::class));
        if ($now - $first >= self::GIVE_UP_SECONDS) {
            $this->giveUp($pending['server'], RescanConnections::nameOf($connection), $answer->getMessage());
        }
    }

    /**
     * Asks each reader of the server's connections for what it held for the end of the ledger.
     *
     * @param Pending $pending
     */
    private function askLast(int $l, int $p, array $pending, float $now): void
    {
        foreach ($pending['connections'] as $connectionId) {
            $connection = $this->servers->connection($connectionId);
            $reader = $connection === null ? null : $this->servers->readerFor($connection);
            if ($connection === null || $reader === null) {
                continue;
            }
            try {
                $sent = $reader->afterLedger($connection, $this->servers->baseUrl($connection));
            } catch (Throwable $e) {
                $sent = Result::runtimeFailure($e->getMessage());
            }
            if ($sent->isFailure()) {
                $first = $this->away[$pending['server']]['first'] ?? $now;
                $this->away[$pending['server']] = ['first' => $first, 'next' => $now + self::AGAIN_SECONDS, 'reason' => $sent->getMessage()];
                $this->logger->verbose(RescanConnections::nameOf($connection) . ' did not answer, so it is asked again in five minutes: ' . $sent->getMessage(), LogCategory::forClass(self::class));
                if ($now - $first >= self::GIVE_UP_SECONDS) {
                    $this->giveUp($pending['server'], RescanConnections::nameOf($connection), $sent->getMessage());
                }

                return;
            }
        }
        unset($this->away[$pending['server']]);
        $kept = [];
        foreach ($this->owed[$l]['held'] as $held) {
            if ($held['server'] !== $pending['server']) {
                $kept[] = $held;
                continue;
            }
            foreach ($held['connections'] as $connectionId) {
                $this->owed[$l]['ledger']->settled($connectionId, $held['title']);
            }
        }
        $this->owed[$l]['held'] = $kept;
        $this->settle($l, $p);
    }

    /** A server that did not answer for a day is named, and asked no more about these runs. */
    private function giveUp(string $server, string $name, string $reason): void
    {
        $count = 0;
        foreach ($this->owed as $l => $owed) {
            foreach ($owed['pending'] as $p => $pending) {
                if ($pending['server'] === $server) {
                    $count += isset($pending['last']) ? 0 : 1;
                    $this->settle($l, $p);
                }
            }
        }
        unset($this->away[$server]);
        $this->logger->warning(sprintf(
            '%s did not answer for a day, so it was not asked to read the NFO files Tabularr wrote for %s. A metadata refresh of each of those titles in it reads them. %s',
            LogText::name($name),
            CountFormatter::withNoun($count, 'title', 'titles'),
            $reason,
        ), LogCategory::forClass(self::class));
    }

    private function settleTitle(string $titlePath): void
    {
        foreach ($this->owed as $l => $owed) {
            foreach ($owed['pending'] as $p => $pending) {
                if ($pending['title'] === $titlePath) {
                    $this->settle($l, $p);
                }
            }
        }
    }

    private function settle(int $l, int $p): void
    {
        $pending = $this->owed[$l]['pending'][$p] ?? null;
        if ($pending === null) {
            return;
        }
        foreach (isset($pending['last']) ? [] : $pending['connections'] as $connectionId) {
            $this->owed[$l]['ledger']->settled($connectionId, $pending['title']);
        }
        unset($this->owed[$l]['pending'][$p]);
    }

    /** A ledger with nothing left goes. */
    private function tidy(): void
    {
        $left = [];
        foreach ($this->owed as $owed) {
            if ($owed['pending'] === []) {
                $owed['ledger']->finish();
            } else {
                $left[] = $owed;
            }
        }
        $this->owed = $left;
    }
}
