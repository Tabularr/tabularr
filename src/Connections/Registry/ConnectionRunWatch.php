<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;

/**
 * The connections one run of a task over files could not read, kept while the run is open.
 *
 * A task that moves, renames, copies, or deletes files tells Sonarr, Radarr, or Lidarr about each
 * change through services several layers below it, file by file. The run opens this watch when it
 * starts and closes it when it ends, and in between every request to a media manager that fails
 * adds the connection here, with the kind of failure, and a connection that failed, or that the
 * connection monitor holds unavailable, is asked nothing more until the connection monitor sees it
 * answer again, so a run does not wait on a dead service file by file and a run of many hours that
 * met a short outage tells the service about the files after it. The run reads the monitor's state
 * at most every {@see self::RECHECK_SECONDS} seconds for each such connection, and the monitor asks
 * each connection about every five minutes. The run's closing line then leads with the one sentence
 * {@see ConnectionsNotRead} words for the connections still down, and for one that answered again
 * names the titles the run did not ask it about.
 *
 * Only a failure that every later request would meet counts: a connection that could not be
 * reached, and one that refused the API key. An error the service answered for one title, or an
 * answer Tabularr could not read, is that title's, and the file's own line says it, so the run
 * goes on asking the connection about the other files.
 *
 * While no run is open, as for a page or an action outside a task, the watch keeps nothing and
 * every connection may be asked, so nothing outside a run changes.
 */
class ConnectionRunWatch
{
    /** The fewest seconds between two reads of the monitor's state for one connection the run holds down. */
    public const int RECHECK_SECONDS = 30;

    /** The most titles a sentence names before it counts the rest. */
    private const int NAMED = 5;

    private ?ConnectionsNotRead $notRead = null;

    /**
     * When the run found each connection it holds down to be so, as a DbClock time, by config key,
     * and when it reads the monitor's state for it next, as a monotonic time.
     *
     * @var array<string, array{since: string, next: float}>
     */
    private array $down = [];

    /**
     * The titles the run did not ask each connection about, by config key, then by the name a
     * sentence gives them, and the connections that answered again in the run.
     *
     * @var array<string, array<string, true>>
     */
    private array $untold = [];

    /** @var array<string, string> the names of the connections that answered again, by config key */
    private array $answeredAgain = [];

    /** How many runs are open, which is one at most in a process that runs one task at a time. */
    private int $open = 0;

    /**
     * The config keys of the connections the open run found the monitor does not hold, so each is
     * looked up once a run rather than once a file.
     *
     * @var array<string, true>
     */
    private array $askable = [];

    public function __construct(
        private readonly ConnectionReach $reach,
        private readonly ConnectionRegistry $registry,
        private readonly MonotonicClock $clock = new SystemMonotonicClock(),
    ) {}

    /** Opens a run, which starts with every connection read. */
    public function begin(): void
    {
        if ($this->open++ === 0) {
            $this->notRead = $this->reach->notRead();
            $this->askable = [];
            $this->down = [];
            $this->untold = [];
            $this->answeredAgain = [];
        }
    }

    /** Closes the run, after which nothing is kept. */
    public function end(): void
    {
        if ($this->open > 0 && --$this->open === 0) {
            $this->notRead = null;
            $this->askable = [];
            $this->down = [];
            $this->untold = [];
            $this->answeredAgain = [];
        }
    }

    /** The connections the open run could not read, or null while no run is open. */
    public function notRead(): ?ConnectionsNotRead
    {
        return $this->notRead;
    }

    /**
     * Adds a connection a request of the open run failed to reach or to read, by the connection's
     * config key, or does nothing while no run is open or for a key no connection has.
     */
    public function failed(string $key, ConnectionFailure $failure): void
    {
        if ($failure->answered() && $failure !== ConnectionFailure::CredentialRefused) {
            return;
        }
        $connection = $this->notRead === null ? null : $this->registry->getConnection($key);
        if ($connection !== null) {
            $this->notRead?->failed($connection, $failure);
            $this->heldDown($key);
            // A connection that fails again after it answered is named as one still down.
            unset($this->answeredAgain[$key]);
        }
    }

    /**
     * Whether the open run may ask the connection by this config key about `$about`, a title the
     * closing line names by its folder: not after a request to it failed in the run, and not while
     * the connection monitor holds it unavailable, which adds it as left out, until the monitor
     * sees it answer after that. A title it may not ask about is kept for the closing line. Every
     * connection may be asked while no run is open.
     *
     * The answer changes when a request of the run fails, so it is read again after each request.
     *
     * @phpstan-impure
     */
    public function mayAsk(string $key, string $about = ''): bool
    {
        $connection = $this->notRead === null ? null : $this->registry->getConnection($key);
        if ($this->notRead === null || $connection === null) {
            return true;
        }
        $name = $connection->name !== '' ? $connection->name : $connection->id;
        if ($this->notRead->has($name)) {
            if ($this->answersAgain($key, $connection)) {
                $this->notRead->answeredAgain($name);
                $this->answeredAgain[$key] = $name;
                unset($this->down[$key]);
                $this->askable[$key] = true;

                return $this->told($key, $about);
            }

            return $this->untold($key, $about);
        }
        if (isset($this->askable[$key])) {
            return $this->told($key, $about);
        }
        if ($this->reach->heldUnavailable($connection, $this->notRead)) {
            $this->heldDown($key);

            return $this->untold($key, $about);
        }
        $this->askable[$key] = true;

        return $this->told($key, $about);
    }

    /** Takes a title the run asks the connection about after all out of the closing line, and says it may. */
    private function told(string $key, string $about): bool
    {
        unset($this->untold[$key][trim($about)]);

        return true;
    }

    /** Keeps when the run found the connection down, the first time it did since it last answered. */
    private function heldDown(string $key): void
    {
        unset($this->askable[$key]);
        $this->down[$key] ??= ['since' => DbClock::now(), 'next' => $this->clock->now() + self::RECHECK_SECONDS];
    }

    /**
     * Whether the monitor saw a connection the run holds down answer since the run found it so,
     * read at most every {@see self::RECHECK_SECONDS} seconds.
     */
    private function answersAgain(string $key, Connection $connection): bool
    {
        $down = $this->down[$key] ?? null;
        if ($down === null || $this->clock->now() < $down['next']) {
            return false;
        }
        $this->down[$key]['next'] = $this->clock->now() + self::RECHECK_SECONDS;

        return $this->reach->answeredSince($connection, $down['since']);
    }

    /** Whether the connection by this name is one the open run could not read. */
    public function couldNotRead(string $name): bool
    {
        return $this->notRead?->has($name) ?? false;
    }

    /** Adds the connections a lane of the open run could not read, from the lane's closing summary. */
    public function absorb(mixed $saved): void
    {
        $this->notRead?->absorb($saved, fn(string $key): ?Connection => $key === '' ? null : $this->registry->getConnection($key));
    }

    /**
     * Whether every connection the open run could not read is one the monitor holds unavailable.
     * False for a run that read them all, and for one with a connection that answered again,
     * because such a run left out titles of a connection that is available.
     */
    public function namesOnlyUnavailable(): bool
    {
        return $this->notRead !== null && $this->answeredAgain === [] && $this->reach->namesOnlyUnavailable($this->notRead);
    }

    /** Keeps a title the run does not ask the connection about, and says it may not. */
    private function untold(string $key, string $about): bool
    {
        if (trim($about) !== '') {
            $this->untold[$key][trim($about)] = true;
        }

        return false;
    }

    /**
     * The sentences that lead the open run's closing line, such as "Lab Sonarr did not answer, so it
     * was not told about the changes." followed by why, or '' when every connection the run asked
     * answered and none was left out. `$one` and `$many` say what the run did about one connection
     * and several, as {@see ConnectionsNotRead::sentences()} takes them, and a run that changed files
     * leaves them out.
     */
    public function sentences(string $one = '', string $many = ''): string
    {
        $lead = $this->notRead?->sentences(
            $one !== '' ? $one : 'it was not told about the changes',
            $many !== '' ? $many : 'they were not told about the changes',
        ) ?? '';

        return trim($lead . ' ' . implode(' ', array_map($this->answeredAgainSentence(...), array_keys($this->answeredAgain))));
    }

    /**
     * The sentence for a connection that did not answer for part of the run and answered again,
     * which names the titles the run did not ask it about, such as "Lab Sonarr did not answer for
     * part of the run, so the run did not ask it about Alpha (2020) and Beta (2021), and asked it
     * about the rest once it answered again."
     */
    private function answeredAgainSentence(string $key): string
    {
        $name = $this->answeredAgain[$key];
        $titles = array_map(strval(...), array_keys($this->untold[$key] ?? []));
        if ($titles === []) {
            return sprintf('%s did not answer for part of the run, and the run asked it again once it answered.', $name);
        }
        $more = count($titles) - self::NAMED;
        $named = $more > 0 ? [...array_slice($titles, 0, self::NAMED), CountFormatter::withNoun($more, 'more title', 'more titles')] : $titles;

        return sprintf(
            '%s did not answer for part of the run, so the run did not ask it about %s, and asked it about the rest once it answered again.',
            $name,
            ListWords::joined($named),
        );
    }

    /**
     * The sentence the open run's row gives a connection it did not ask, such as "Lab Sonarr did not
     * answer." or "Lab Sonarr has been unavailable since 2026-12-10 16:46:39.", or '' for one it
     * may ask.
     */
    public function briefly(string $key): string
    {
        $notRead = $this->notRead;
        $connection = $notRead === null ? null : $this->registry->getConnection($key);
        if ($notRead === null || $connection === null) {
            return '';
        }

        return $notRead->briefly($connection->name !== '' ? $connection->name : $connection->id);
    }
}
