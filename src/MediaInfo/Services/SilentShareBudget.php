<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Config\SettingsRegistry;
use App\Core\Files\MountTable;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\MediaInfo\Worker\WorkHold;

/**
 * How long each share may stay silent during one media info pass, and the shares the pass
 * has stopped waiting on.
 *
 * Each share has the scan's silent-share budget,
 * {@see SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS}, for the whole pass. Every wait on
 * one of its folders spends from it. Once a wait runs past what is left, the share is given
 * up: no file under it is read again in the pass, nothing is written for those files, and
 * {@see report()} names the share in one line. A root the scan found lost is held from the
 * start in the same way.
 *
 * A share is what goes silent as one: `//server/share` for a UNC path, the drive for a
 * Windows drive path, the mount for a path under a Linux mount other than `/`, and
 * `/Volumes/name` on a Mac. Any other path is its own folder.
 */
final class SilentShareBudget implements WorkHold
{
    /** @var array<string, float> Each share's silence in this pass, in seconds. */
    private array $silentSeconds = [];

    /** @var array<string, float> Each share's held stat time that no wait has counted yet. */
    private array $heldStatSeconds = [];

    /** @var array<string, true> The shares the pass has stopped waiting on. */
    private array $givenUp = [];

    /** @var array<string, int> The files left unread under each share or lost root. */
    private array $deferred = [];

    /** @var array<string, string> Each holder as the first file deferred under it spells it. */
    private array $spelling = [];

    private int $version = 0;

    /** @var list<string> */
    private readonly array $lostRoots;

    /** @var list<array{0: string, 1: string, 2: string}> */
    private readonly array $mounts;

    private readonly bool $asksBeforeStat;

    /** @var \Closure(string): void */
    private readonly \Closure $onWaiting;

    /**
     * @param list<string> $lostRoots Roots the scan found lost, held from the start.
     * @param list<array{0: string, 1: string, 2: string}>|null $mounts The mount table, read
     *        from {@see MountTable} when null.
     * @param bool|null $asksBeforeStat Whether a child is asked about each file before this
     *        process stats it. Null asks everywhere but Windows, whose SMB client fails a stat on
     *        a silent server rather than waiting in it.
     * @param (\Closure(string): void)|null $onWaiting Receives the waiting line while a share
     *        is silent, and an empty line once the wait ends.
     */
    public function __construct(
        private readonly float $limitSeconds = SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS,
        array $lostRoots = [],
        ?array $mounts = null,
        ?bool $asksBeforeStat = null,
        ?\Closure $onWaiting = null,
    ) {
        $this->lostRoots = array_values(array_filter($lostRoots, static fn(string $root): bool => $root !== ''));
        $this->mounts = $mounts ?? (new MountTable())->lines();
        $this->asksBeforeStat = $asksBeforeStat ?? HostPlatform::current() !== HostPlatform::Windows;
        $this->onWaiting = $onWaiting ?? static function (string $line): void {};
    }

    #[\Override]
    public function version(): int
    {
        return $this->version;
    }

    /** @phpstan-impure A share given up since the last call holds its files from then on. */
    #[\Override]
    public function holds(string $filePath): bool
    {
        return $this->holderOf($filePath) !== null;
    }

    /**
     * The lost root or given-up share that holds `$filePath`, or null when none does.
     *
     * @phpstan-impure
     */
    public function holderOf(string $filePath): ?string
    {
        foreach ($this->lostRoots as $root) {
            if (PathNormalizer::isDescendantOrSelf($filePath, $root)) {
                return $root;
            }
        }
        if ($this->givenUp === []) {
            return null;
        }
        $share = $this->shareOf($filePath);

        return isset($this->givenUp[$share]) ? $share : null;
    }

    /** The share `$filePath` is on. See the class comment. */
    public function shareOf(string $filePath): string
    {
        $unix = PathNormalizer::toUnix($filePath);
        $unix = (string) preg_replace('#^//[?.]/unc/#i', '//', $unix);
        if (preg_match('#^//[^/]+/[^/]+#', $unix, $match) === 1) {
            return strtolower($match[0]);
        }
        if (preg_match('#^(?://[?.]/)?([A-Za-z]:)(?:/|$)#', $unix, $match) === 1) {
            return strtolower($match[1]);
        }
        $mount = MountTable::mountPointIn($this->mounts, $unix);
        if ($mount !== null && PathNormalizer::normalize($mount) !== '/' && PathNormalizer::normalize($mount) !== '') {
            return $mount;
        }
        if (preg_match('#^/Volumes/[^/]+#', $unix, $match) === 1) {
            return $match[0];
        }

        return dirname($unix);
    }

    /** The silence the share has left in this pass, in seconds. */
    public function remainingSeconds(string $share): float
    {
        return max(0.0, $this->limitSeconds - ($this->silentSeconds[$share] ?? 0.0));
    }

    /**
     * Remembers that a stat under `$filePath` was held `$seconds` before it failed. A stat held
     * for a patience or more waited on its share, so the next wait on that share counts it as
     * silence already spent. Windows holds a stat on a server that stopped answering for about
     * 85 s before it fails it, measured on the lab guest on 2026-11-11.
     */
    public function statHeld(string $filePath, float $seconds): void
    {
        if ($seconds < SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS) {
            return;
        }
        $share = $this->shareOf($filePath);
        $this->heldStatSeconds[$share] = ($this->heldStatSeconds[$share] ?? 0.0) + $seconds;
    }

    /** The held stat time {@see statHeld()} kept for `$share` and no wait has counted yet. */
    public function takeHeldStatSeconds(string $share): float
    {
        $seconds = $this->heldStatSeconds[$share] ?? 0.0;
        unset($this->heldStatSeconds[$share]);

        return $seconds;
    }

    /** Charges a wait's silence to its share. */
    public function spend(string $share, float $seconds): void
    {
        $this->silentSeconds[$share] = ($this->silentSeconds[$share] ?? 0.0) + max(0.0, $seconds);
    }

    /** Stops the pass waiting on the share. Every file under it is held from now on. */
    public function giveUp(string $share): void
    {
        if (isset($this->givenUp[$share])) {
            return;
        }
        $this->givenUp[$share] = true;
        $this->version++;
    }

    /**
     * The shares the pass gave up, each as the first file deferred under it spells it, for a
     * run that records them as silent for every other process.
     *
     * @return list<string>
     */
    public function givenUpShares(): array
    {
        return array_map(fn(string $share): string => $this->spelling[$share] ?? $share, array_keys($this->givenUp));
    }

    /** Counts `$filePath` as left unread, against what holds it. */
    public function defer(string $filePath): void
    {
        $holder = $this->holderOf($filePath) ?? $this->shareOf($filePath);
        $this->deferred[$holder] = ($this->deferred[$holder] ?? 0) + 1;
        $this->spelling[$holder] ??= $this->spellingIn($filePath, $holder);
    }

    /** The share `$holder` as `$filePath` spells it, because a share's key is lowercased. */
    public function spellingIn(string $filePath, string $holder): string
    {
        $unix = (string) preg_replace('#^//[?.]/unc/#i', '//', PathNormalizer::toUnix($filePath));

        return strcasecmp(substr($unix, 0, strlen($holder)), $holder) === 0
            ? substr($unix, 0, strlen($holder))
            : $holder;
    }

    /** @return array<string, int> The files left unread under each share or lost root. */
    public function deferred(): array
    {
        return $this->deferred;
    }

    /**
     * One sentence for each share that stopped answering and left files unread, such as
     * "/media/share stopped answering for 2 minutes, so the 3 files under it were left for the
     * next run.", for a run outside a scan that names them in its own result. A lost root is
     * left out, because only a scan finds one.
     *
     * @return list<string>
     */
    public function silentShareSentences(): array
    {
        $sentences = [];
        foreach ($this->deferred as $holder => $files) {
            if (in_array($holder, $this->lostRoots, true)) {
                continue;
            }
            $sentences[] = sprintf(
                '%s stopped answering for %s, so %s under it %s left for the next run.',
                $this->spelling[$holder] ?? $holder,
                PathAnswerWait::elapsed($this->silentSeconds[$holder] ?? $this->limitSeconds),
                $files === 1 ? 'the file' : 'the ' . CountFormatter::withNoun($files, 'file', 'files'),
                $files === 1 ? 'was' : 'were',
            );
        }

        return $sentences;
    }

    /** Whether a child is asked about each file before this process stats it. */
    public function asksBeforeStat(): bool
    {
        return $this->asksBeforeStat;
    }

    /** Passes the waiting line on, or an empty line once the wait has ended. */
    public function waiting(string $line): void
    {
        ($this->onWaiting)($line);
    }

    /** The closure that receives the waiting line. */
    public function waitingLine(): \Closure
    {
        return $this->onWaiting;
    }

    /**
     * Logs one line for each share or lost root that left files unread. A root the scan found
     * lost is an info line, because the scan already warned about it. A share that stopped
     * answering during the pass is a warning, because nothing else says so.
     *
     * @param bool $forced Whether the pass was a forced refresh, whose files keep what they had.
     */
    public function report(LoggerInterface $logger, string $category, bool $forced): void
    {
        foreach ($this->deferred as $holder => $files) {
            $lost = in_array($holder, $this->lostRoots, true);
            $message = sprintf(
                'Media info skips %s under %s, because %s. %s',
                CountFormatter::withNoun($files, 'file', 'files'),
                $this->spelling[$holder] ?? $holder,
                $lost
                    ? 'the scan found it lost'
                    : 'it stopped answering for ' . PathAnswerWait::elapsed($this->silentSeconds[$holder] ?? $this->limitSeconds) . ' during the media info pass',
                $forced
                    ? ($files === 1 ? 'It keeps' : 'Each keeps') . ' the media info it had. Refresh again once it is back.'
                    : 'The next scan that reaches it reads ' . ($files === 1 ? 'it' : 'them') . '.',
            );
            if ($lost) {
                $logger->info($message, $category);
            } else {
                $logger->warning($message, $category);
            }
        }
    }
}
