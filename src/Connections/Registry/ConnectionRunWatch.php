<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * The connections one run of a task over files could not read, kept while the run is open.
 *
 * A task that moves, renames, copies, or deletes files tells Sonarr, Radarr, or Lidarr about each
 * change through services several layers below it, file by file. The run opens this watch when it
 * starts and closes it when it ends, and in between every request to a media manager that fails
 * adds the connection here, with the kind of failure, and a connection that failed, or that the
 * connection monitor holds unavailable, is asked nothing more in the run. The run's closing line
 * then leads with the one sentence {@see ConnectionsNotRead} words for them.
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
    private ?ConnectionsNotRead $notRead = null;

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
    ) {}

    /** Opens a run, which starts with every connection read. */
    public function begin(): void
    {
        if ($this->open++ === 0) {
            $this->notRead = $this->reach->notRead();
            $this->askable = [];
        }
    }

    /** Closes the run, after which nothing is kept. */
    public function end(): void
    {
        if ($this->open > 0 && --$this->open === 0) {
            $this->notRead = null;
            $this->askable = [];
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
        }
    }

    /**
     * Whether the open run may ask the connection by this config key: not after a request to it
     * failed in the run, and not while the connection monitor holds it unavailable, which adds it
     * as left out. Every connection may be asked while no run is open.
     *
     * The answer changes when a request of the run fails, so it is read again after each request.
     *
     * @phpstan-impure
     */
    public function mayAsk(string $key): bool
    {
        $connection = $this->notRead === null ? null : $this->registry->getConnection($key);
        if ($this->notRead === null || $connection === null) {
            return true;
        }
        if ($this->notRead->has($connection->name !== '' ? $connection->name : $connection->id)) {
            return false;
        }
        if (isset($this->askable[$key])) {
            return true;
        }
        if ($this->reach->heldUnavailable($connection, $this->notRead)) {
            return false;
        }
        $this->askable[$key] = true;

        return true;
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
        return $this->notRead?->sentences(
            $one !== '' ? $one : 'it was not told about the changes',
            $many !== '' ? $many : 'they were not told about the changes',
        ) ?? '';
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
