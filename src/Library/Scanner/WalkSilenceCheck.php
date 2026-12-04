<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LogChannel;

/**
 * Asks whether the server of a library path answers, once the walk waited
 * {@see FileSearch::WAIT_SECONDS} or more in it.
 *
 * A Linux client of a silent SMB server answers the stat and the open of the share's root from its
 * cache, so the wait before the walk sees nothing. The walk's first call then waited 252 s in a lab
 * scan and was answered from the cache, and each folder after it waited 82 s until the client gave
 * up and failed it. The answer here is the server's own, a connect to its port, through
 * {@see \App\Core\Files\PathAnswerChild::POSIX_SERVER_SCRIPT}, or on a Mac
 * {@see \App\Core\Files\PathAnswerChild::MACOS_SERVER_SCRIPT}, and a path silent for
 * {@see SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS}, counted from the start of the walk's
 * wait, is given up with the sentence and the limit the wait before the walk gives a silent NFS
 * share.
 */
class WalkSilenceCheck
{
    /**
     * @param float $limitSeconds How long a library path may stay silent in all. A test passes
     *        a few seconds.
     */
    public function __construct(
        private readonly PathAnswerWait $wait,
        private readonly float $limitSeconds = SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS,
    ) {}

    /**
     * Returns once the library path answers, or once its silence, counted from
     * `$alreadySilentSeconds`, reaches the limit, and says which happened and how long it was
     * silent here.
     *
     * @param \Closure(string): void $onMessage Receives the waiting line for the scan's progress.
     * @return array{givenUp: bool, silentSeconds: float}
     */
    public function ask(string $libraryPath, float $alreadySilentSeconds, \Closure $onMessage): array
    {
        $wait = $this->askAll([$libraryPath], $alreadySilentSeconds, $onMessage, LogChannel::LIBRARY_SCAN);

        return ['givenUp' => $wait['givenUp'] !== [], 'silentSeconds' => $wait['silentSeconds']];
    }

    /**
     * Asks about the servers of several library paths in turn, within one limit counted from
     * `$alreadySilentSeconds`, as {@see PathAnswerWait::silenceWithin()} does, which
     * {@see LibraryRootWait} asks about the roots that answered its own question.
     *
     * @param list<string> $paths
     * @param \Closure(string): void $onMessage Receives the waiting line for the scan's progress.
     * @return array{givenUp: list<string>, silentSeconds: float, silences: array<string, float>}
     */
    public function askAll(array $paths, float $alreadySilentSeconds, \Closure $onMessage, string $category): array
    {
        return $this->wait->silenceWithin($paths, 'scan', $onMessage, $category, $this->limitSeconds, $alreadySilentSeconds);
    }
}
