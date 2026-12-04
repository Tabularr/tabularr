<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Utils\ProcessUtils;

/**
 * The time one check may spend starting programs to ask about processes, which every question
 * of the check shares, so a page whose check asks about several runs waits for that time at most.
 *
 * Where PHP reaches kernel32 or `/proc`, a question starts no program and spends no time. Where
 * it does not, as under PHP's built-in web server without FFI on Windows, `tasklist` says whether
 * a process runs and PowerShell prints its start mark, and on a loaded machine each can take
 * seconds, which a page used to wait for once for each run. A question that finds no time left
 * is not asked, and one that the shared time cut short got no answer, so {@see presence()} gives
 * null for both, and the caller leaves that process for a later check. The background runner's
 * check, which no page waits for, asks without this limit.
 *
 * One object serves one check, because the time is counted from its construction and the
 * answers of `tasklist` are kept for the rest of the check.
 */
final class ProcessProbeTime
{
    private readonly float $deadline;

    /** Whether the question being asked found no time left or was cut short. */
    private bool $unanswered = false;

    /** @var array<int, bool> The answers of `tasklist`, by pid, kept for the rest of the check. */
    private array $listed = [];

    /**
     * @param \Closure(int): ?bool $aliveWithoutSpawning Whether a pid runs, or null when that needs a program.
     * @param \Closure(int, float): bool $aliveByListing Whether a pid runs, from a program stopped after the seconds given.
     * @param \Closure(int): ?string $markWithoutSpawning A pid's start mark, or null when that needs a program.
     * @param \Closure(int, float): ?string $markBySpawning A pid's start mark, from a program stopped after the seconds given.
     * @param \Closure(): float $clock The steady clock, in seconds.
     */
    public function __construct(
        float $seconds,
        private readonly \Closure $aliveWithoutSpawning,
        private readonly \Closure $aliveByListing,
        private readonly \Closure $markWithoutSpawning,
        private readonly \Closure $markBySpawning,
        private readonly \Closure $clock,
    ) {
        $this->deadline = ($this->clock)() + $seconds;
    }

    /**
     * The time a page's check may spend, {@see SettingsRegistry::PROCESS_START_READ_LIMIT_SECONDS},
     * which is as long as one question to PowerShell may take, with the host's own probes.
     */
    public static function forOneCheck(): self
    {
        return new self(
            SettingsRegistry::PROCESS_START_READ_LIMIT_SECONDS,
            ProcessUtils::isAliveWithoutSpawning(...),
            static fn(int $pid, float $limit): bool => ProcessUtils::isAliveByListing($pid, limitSeconds: $limit),
            ProcessUtils::startMarkOf(...),
            static fn(int $pid, float $limit): ?string => ProcessUtils::startMarkBySpawning($pid, $limit),
            static fn(): float => hrtime(true) / 1e9,
        );
    }

    /**
     * What {@see ProcessIdentity::presence()} or, with `$spawning`, what
     * {@see ProcessIdentity::presenceBySpawning()} says of a process, or null when a question
     * it needed found no time left or was cut short, so the caller cannot tell and asks again later.
     */
    public function presence(ProcessIdentity $process, bool $spawning): ?ProcessPresence
    {
        $this->unanswered = false;
        $presence = $process->presence($this->isAlive(...), $spawning ? $this->markBySpawning(...) : $this->markWithoutSpawning);

        return $this->wasAnswered() ? $presence : null;
    }

    /** Whether every question of the last {@see presence()} was asked and answered, which its probes record. */
    private function wasAnswered(): bool
    {
        return !$this->unanswered;
    }

    private function isAlive(int $pid): bool
    {
        $alive = ($this->aliveWithoutSpawning)($pid);
        if ($alive !== null) {
            return $alive;
        }
        if (isset($this->listed[$pid])) {
            return $this->listed[$pid];
        }
        $answer = $this->asked(
            SettingsRegistry::PROCESS_ALIVE_READ_LIMIT_SECONDS,
            fn(float $limit): bool => ($this->aliveByListing)($pid, $limit),
        );
        if ($answer === null) {
            // Alive is what a question without an answer reads as, and presence() then gives null.
            return true;
        }

        return $this->listed[$pid] = $answer;
    }

    private function markBySpawning(int $pid): ?string
    {
        $mark = ($this->markWithoutSpawning)($pid);
        if ($mark !== null || $this->unanswered) {
            return $mark;
        }

        return $this->asked(
            SettingsRegistry::PROCESS_START_READ_LIMIT_SECONDS,
            fn(float $limit): ?string => ($this->markBySpawning)($pid, $limit),
        );
    }

    /**
     * The answer of a question that may start a program, given the time left or its own limit,
     * whichever is shorter, or null with the question marked unanswered when no time is left or
     * the shorter time ran out. A question that ran out its own limit answered as its program
     * reads a missing answer, which is what the probes did before this limit.
     *
     * @template T
     * @param \Closure(float): T $question
     * @return T|null
     */
    private function asked(float $ownLimit, \Closure $question): mixed
    {
        $left = $this->left();
        if ($left <= 0.0) {
            $this->unanswered = true;

            return null;
        }
        $limit = min($ownLimit, $left);
        $started = ($this->clock)();
        $answer = $question($limit);
        if ($limit < $ownLimit && ($this->clock)() - $started >= $limit) {
            $this->unanswered = true;

            return null;
        }

        return $answer;
    }

    private function left(): float
    {
        return $this->deadline - ($this->clock)();
    }
}
