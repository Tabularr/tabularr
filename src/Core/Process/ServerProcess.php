<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Lifecycle\LaunchId;
use App\Core\Utils\ProcessUtils;

/**
 * The web server process a background runner belongs to: its pid, and its start mark when
 * the host can read one.
 *
 * The runner ends when this process has ended, and a starting server takes over a lease
 * whose server has ended, so a runner never outlives the server that started it. A runner
 * recycles into a successor that belongs to the same server, so the identity travels in the
 * environment rather than being read from the parent. docs/PROCESS_LIFECYCLE.md "A runner
 * belongs to one server" has the account.
 */
final readonly class ServerProcess
{
    /** The environment variable carrying the server's pid to the runner it launches. */
    public const string PID_ENV = 'BACKGROUND_SERVER_PID';

    /** The environment variable carrying the server's start mark, empty when unread. */
    public const string START_MARK_ENV = 'BACKGROUND_SERVER_START';

    /** The SAPIs whose process is the web server itself, with every request inside it. */
    private const array SERVER_SAPIS = ['frankenphp', 'cli-server'];

    /**
     * @param string $startMark {@see ProcessUtils::startMarkOf()} for the pid, or '' when
     *        the host could not read it, which leaves the pid as the only evidence.
     */
    public function __construct(
        public int $pid,
        public string $startMark,
    ) {}

    /**
     * The server this process is, or the one it belongs to, or null when neither is known.
     *
     * A server SAPI names its own process. Any other process names the server in its
     * environment, which a runner and the task workers it spawns inherit. A CLI that no
     * server started belongs to none, and the runner it launches never ends on its own.
     *
     * @param \Closure(int): ?string|null $startMarkOf Defaults to {@see ProcessUtils::startMarkBySpawning()}.
     */
    public static function current(string $sapi = PHP_SAPI, ?\Closure $startMarkOf = null): ?self
    {
        if (!in_array($sapi, self::SERVER_SAPIS, true)) {
            return self::fromEnvironment();
        }
        $pid = getmypid();
        if ($pid === false || $pid < 1) {
            return null;
        }

        return new self($pid, ($startMarkOf ?? ProcessUtils::startMarkBySpawning(...))($pid) ?? '');
    }

    /**
     * The pid of the server this process is, or the one it belongs to, or null when neither is
     * known. It is {@see current()} without the start mark, which costs a spawn on some hosts.
     *
     * A server and the background runner it started give the same answer, so a file the
     * server's threads write keyed by it is one the runner reads as its server's.
     */
    public static function currentPid(string $sapi = PHP_SAPI): ?int
    {
        if (!in_array($sapi, self::SERVER_SAPIS, true)) {
            return self::fromEnvironment()?->pid;
        }
        $pid = getmypid();

        return $pid === false || $pid < 1 ? null : $pid;
    }

    /**
     * Names the launch of the server this process is or belongs to: the supervisor's launch id,
     * or `pid:` and the server's pid when nothing supervises the server.
     *
     * A server and the background runner it started give the same answer, and a restart gives
     * a new one. A pid alone repeats after a container restart, where each launch starts a
     * fresh pid namespace and the server gets the pid it had before.
     */
    public static function launchKey(string $sapi = PHP_SAPI): string
    {
        $launchId = LaunchId::current();
        if ($launchId !== '') {
            return $launchId;
        }

        return 'pid:' . (self::currentPid($sapi) ?? (int) getmypid());
    }

    /** The server named in this process's environment, or null when none is. */
    public static function fromEnvironment(): ?self
    {
        $pid = trim((string) getenv(self::PID_ENV));
        if ($pid === '' || !ctype_digit($pid) || (int) $pid < 1) {
            return null;
        }

        return new self((int) $pid, trim((string) getenv(self::START_MARK_ENV)));
    }

    /**
     * The variables that hand this server to a child process.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        return [
            self::PID_ENV        => (string) $this->pid,
            self::START_MARK_ENV => $this->startMark,
        ];
    }

    /**
     * This server with its start mark read now, when it has none and the pid still runs.
     *
     * A server whose SAPI cannot read its own mark, as `php -S` without FFI on Windows,
     * hands over the pid alone. The runner reads the mark at once, while the server that
     * just spawned it still runs, so a later process given the same pid reads as another.
     *
     * @param \Closure(int): ?bool $isAlive
     * @param \Closure(int): ?string $startMarkOf
     */
    public function withStartMarkRead(\Closure $isAlive, \Closure $startMarkOf): self
    {
        if ($this->startMark !== '' || $isAlive($this->pid) !== true) {
            return $this;
        }
        $mark = $startMarkOf($this->pid);

        return $mark === null || $mark === '' ? $this : new self($this->pid, $mark);
    }

    /**
     * Whether this server has ended: its pid runs no process, or runs one that started at
     * another time. Null when these probes cannot tell.
     *
     * A running pid whose mark these probes cannot read is null, so a caller may ask a probe
     * that starts a program, as macOS needs. Only a mark that differs proves the pid was
     * given to another process, and a server that recorded no mark is judged by its pid.
     *
     * @param \Closure(int): ?bool $isAlive
     * @param \Closure(int): ?string $startMarkOf
     */
    public function hasEnded(\Closure $isAlive, \Closure $startMarkOf): ?bool
    {
        $alive = $isAlive($this->pid);
        if ($alive !== true) {
            return $alive === null ? null : true;
        }
        if ($this->startMark === '') {
            return false;
        }
        $mark = $startMarkOf($this->pid);

        return $mark === null || $mark === '' ? null : $mark !== $this->startMark;
    }
}
