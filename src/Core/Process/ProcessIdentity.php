<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Utils\ProcessUtils;

/**
 * A process as it is stored: its pid and its start mark, so a later process that is given
 * the same pid is never taken for it.
 *
 * Pids repeat after a reboot, after a container restart, on another machine after a restore,
 * and soon on Windows. Every stored pid that the app later signals, waits for, or lets block
 * other work is kept with its mark from {@see ProcessUtils::startMarkBySpawning()}. An empty
 * mark means it could not be read when the pid was stored, and such a process is never
 * confirmed. docs/PROCESS_LIFECYCLE.md "Stored processes" has the rules.
 */
final readonly class ProcessIdentity
{
    /** The mark stored for a process this version of the app did not start, which no process gives. */
    public const string EARLIER_VERSION_MARK = 'earlier-version';

    /**
     * @param string $startMark The pid's start mark when it was stored, or '' when it could not be read.
     */
    public function __construct(
        public int $pid,
        public string $startMark,
    ) {}

    /** No process, as a run that has no worker yet stores it. */
    public static function none(): self
    {
        return new self(0, '');
    }

    /**
     * The process that has `$pid` now, with its mark read now. A pid below 1 is {@see none()}.
     *
     * @param ?\Closure(int): ?string $startMarkOf Defaults to {@see ProcessUtils::startMarkBySpawning()},
     *        which starts a program only on macOS and on Windows without FFI.
     */
    public static function of(int $pid, ?\Closure $startMarkOf = null): self
    {
        if ($pid < 1) {
            return self::none();
        }

        return new self($pid, ($startMarkOf ?? ProcessUtils::startMarkBySpawning(...))($pid) ?? '');
    }

    /** This process. */
    public static function current(): self
    {
        $pid = getmypid();

        return self::of($pid === false ? 0 : $pid);
    }

    /** Whether a pid is stored at all. */
    public function isSet(): bool
    {
        return $this->pid > 0;
    }

    /**
     * Whether the recorded process still runs.
     *
     * A pid that no process has is gone. A pid whose process gives another mark is gone too,
     * because the recorded one ended and the pid was given to another. A live pid with a mark
     * that is unreadable now, or was never recorded, is unconfirmed, and so is a pid whose
     * liveness the probe cannot tell.
     *
     * @param ?\Closure(int): ?bool $isAlive Defaults to {@see ProcessUtils::isAlive()}.
     * @param ?\Closure(int): ?string $startMarkOf Defaults to {@see ProcessUtils::startMarkOf()},
     *        which never starts a program and reads no mark on macOS.
     */
    public function presence(?\Closure $isAlive = null, ?\Closure $startMarkOf = null): ProcessPresence
    {
        if ($this->pid < 1) {
            return ProcessPresence::Gone;
        }
        $alive = $isAlive !== null ? $isAlive($this->pid) : ProcessUtils::isAlive($this->pid);
        if ($alive === false) {
            return ProcessPresence::Gone;
        }
        $mark = ($startMarkOf ?? ProcessUtils::startMarkOf(...))($this->pid);
        // A mark read after the liveness answer belongs to a process that has the pid now.
        if ($mark !== null && $mark !== '' && $this->startMark !== '') {
            return $mark === $this->startMark ? ($alive === true ? ProcessPresence::Running : ProcessPresence::Unconfirmed) : ProcessPresence::Gone;
        }

        return ProcessPresence::Unconfirmed;
    }

    /**
     * {@see presence()} with every probe allowed, which starts `ps` on macOS and PowerShell on
     * Windows without FFI when the mark cannot be read otherwise. For a signal, which is rare.
     */
    public function presenceBySpawning(): ProcessPresence
    {
        return $this->presence(ProcessUtils::isAlive(...), ProcessUtils::startMarkBySpawning(...));
    }
}
