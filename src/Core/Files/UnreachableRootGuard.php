<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\FilesystemTypeReader;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;

/**
 * Decides whether a filesystem probe of a path is worth attempting right now.
 *
 * A stat of a path on an unreachable SMB host blocks for seconds, so a caller that probes
 * one path per row turns a page of rows into minutes of blocked request. This keeps that
 * cost to one probe per storage root: the first question that gets no answer in time marks the
 * root, and every later path under it is skipped until
 * {@see SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS} has passed. A root that answered is
 * never marked, however long the answer took, because a slow answer comes from a busy disk,
 * which still serves its files. Measured on a server on 2026-12-08, a library pool busy with a
 * scan and three subtitle tasks took 311 ms for one stat, and a mark for that answer refused
 * every file of the library for five minutes.
 *
 * Measured 2026-09-16 on a Windows host with the shares offline: `is_file()` takes 2,307 ms
 * for a path under one UNC share and 5,858 ms under another, against under 2 ms for a local
 * drive or an unmapped letter.
 *
 * The state is a time-expiring cache rather than request-scoped state, so it is safe on the
 * long-lived instance a FrankenPHP worker holds. A caller that skips a probe learns nothing
 * about the path and must fall back to its own "not checked" answer.
 *
 * A path on a share is never asked in this process. {@see ask()} hands it to
 * {@see DiskQuestions}, which asks from a child and waits at most its patience, so no request
 * waits out a mount's timeout, the first second after a CIFS server goes silent included. A
 * caller may pass a shorter patience. A child that asked its share for
 * {@see SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS} or more and gave no answer at all in
 * time marks its root as a slow probe would. A child that answered some of its questions marks
 * nothing, because a share that answers is busy rather than silent, and the questions it had not
 * reached get no answer. A child that answered and then waits on a read marks its root all the
 * same, because a Mac's SMB client answers a stat from its cache after the server goes silent
 * and holds the open. A child that had not started by then marks nothing either, because a
 * slow start is not a silent share. A path on a local disk is asked here, because a local disk
 * does not go silent the way a share does.
 *
 * A request that reads a share's files in its own process asks through this first, so it
 * touches only storage that has just answered.
 *
 * The child that ran out of patience stays as the share's {@see ShareWatch}. It finishes once
 * the share answers, and the next request that asks about the share, or reads the marks, clears
 * the mark then, rather than once it expires. While the watch still waits, the mark is renewed
 * when it expires, so a share that stays silent costs a request the patience once and leaves one
 * child on it. A share marked while no child watches it, as the Trash page's survey marks one,
 * or whose watch gave up, gets a new one at the next question about it or the next read of the
 * marks while the mark holds, which neither waits for.
 *
 * A watch that gave up waited the whole mark for the share and heard nothing, so the mark is
 * renewed and a new watch starts, rather than the next request waiting the patience again.
 *
 * Every PHP thread of a FrankenPHP worker holds its own guard, and so does every task worker.
 * {@see SilentShares} carries a share's mark to all of them. A guard with no mark of its own
 * follows the record while the watch it names still runs. One whose watch ended has the share
 * asked with a short patience: a share that answers again reads as answering at once, and a
 * child still asking becomes the share's watch here. So a silent share costs the patience once
 * and keeps one child, however many threads ask about it.
 *
 * A file a share would hold reads as not there only while the share is mounted. A false
 * answer under a folder {@see AwayShares} names, as a library scan judges them, is no answer.
 */
class UnreachableRootGuard
{
    /**
     * Roots observed slow, each mapped to the timestamp it may be probed again.
     *
     * @var array<string, float>
     */
    private array $retryAfter = [];

    /**
     * Roots whose last probe was fast, which the window budget does not gate.
     *
     * Without this a single dead share spends the budget and stops the check for healthy
     * storage too, so a local library loses its missing-file marks whenever a NAS is off.
     *
     * @var array<string, true>
     */
    private array $provedFast = [];

    /**
     * Roots the next explicit check must probe even when the ordinary cooldown or request
     * budget would skip them.
     *
     * This is deliberately one-shot. A person who has just mounted a drive can ask the
     * Libraries page to check again, but that click must not permanently remove the bound
     * which keeps an offline share from occupying a worker once per configured path.
     *
     * @var array<string, true>
     */
    private array $forcedProbe = [];

    /**
     * Roots marked at least once since this process started.
     *
     * A mark expires every {@see SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS}, so
     * without this a share that is off for a day writes about 1,440 identical warnings per
     * worker. The first mark of a root warns, a later one is debug, and a recovery is one
     * info line.
     *
     * @var array<string, true>
     */
    private array $everMarked = [];

    /**
     * The child left asking each marked share, which finishes once the share answers again.
     *
     * @var array<string, ShareWatch>
     */
    private array $watches = [];

    /**
     * The question a new watch of each marked share asks, the one that last went unanswered.
     *
     * @var array<string, array{0: string, 1: string, 2?: int}>
     */
    private array $watchQuestions = [];

    /**
     * The mount table, memoized for {@see SettingsRegistry::UNREACHABLE_ROOT_BUDGET_WINDOW_SECONDS}.
     *
     * {@see MountTable} rereads the file on every call by design, and {@see rootOf()} asks
     * it once per path, which is once per row. The memo carries its own timestamp rather
     * than riding on the budget window, so {@see rootOf()} answers the same whoever calls
     * it, and a mount that appears is still seen without restarting the worker.
     *
     * @var list<array{0: string, 1: string, 2: string}>|null
     */
    private ?array $mountLines = null;

    /** When {@see self::$mountLines} was read. */
    private float $mountLinesReadAt = 0.0;

    /** Milliseconds spent probing inside the current budget window. */
    private float $spentMs = 0.0;

    /** When the current budget window opened. */
    private ?float $windowOpenedAt = null;

    /**
     * Whether each Windows drive letter is a network drive, memoized with the mount table.
     *
     * @var array<string, bool>
     */
    private array $remoteDrives = [];

    /**
     * The filesystem types a share mounts as. A path on one is asked from a child.
     */
    public const array NETWORK_TYPES = [
        'cifs', 'smb3', 'smbfs', 'smb', 'nfs', 'nfs4', 'afpfs', 'webdav', 'davfs', '9p', 'ceph',
        'glusterfs', 'lustre', 'fuse.sshfs', 'sshfs', 'fuse.glusterfs', 'fuse.rclone', 'fuse.s3fs',
    ];

    /** The mount table's type for an automount point, systemd's or the autofs daemon's. */
    private const string AUTOFS = 'autofs';

    /** What {@see pollWatch()} reads of a share's watch. */
    private const string NO_WATCH = 'none';

    private const string WAITING = 'waiting';

    private const string ANSWERED = 'answered';

    private const string GAVE_UP = 'gave up';

    /**
     * How long a question waits when the watch another thread kept has ended. A share that
     * answers again answers in milliseconds, and a child starts in about 0.1 s.
     */
    private const float HANDOVER_PATIENCE_SECONDS = 0.5;

    private readonly HostPlatform $platform;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock  $clock,
        private readonly DiskQuestions   $disk,
        private readonly MountTable      $mountTable = new MountTable(),
        ?HostPlatform                    $platform = null,
        private readonly ?\Closure       $windowsDriveType = null,
        private readonly ?AwayShares     $away = null,
        private readonly ?SilentShares   $shared = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * Logs a refused path at the Result's level, the way {@see \App\Core\Utils\ResultHandler}
     * would, because this guard is built in many places with a logger alone.
     *
     * @param Result<string> $refusal
     */
    private function logRefusal(Result $refusal): void
    {
        $this->logger->log($refusal->getLogLevel(), $refusal->getMessage(), $refusal->getCategory() ?? LogCategory::forClass(self::class), __METHOD__);
    }

    /**
     * Asks the disk each question, local paths in this process and share paths from a child
     * per share, and returns the answers by question index.
     *
     * A question whose root is not worth probing, or whose share did not answer within the
     * patience, has no entry, and the caller learned nothing about that path. A realpath comes
     * back in the spelling the app stores, as {@see PathNormalizer::realpathAnyLength()} gives.
     *
     * @param list<array{0: string, 1: string, 2?: int}> $questions Each `[question, path, byte
     *        limit]`, the question one of {@see DiskOps}.
     * @param float|null $patienceSeconds How long a share's child is waited for, the
     *        {@see DiskQuestions} patience when null.
     * @return array<int, mixed>
     */
    public function ask(array $questions, ?float $patienceSeconds = null): array
    {
        $answers = [];
        $allowed = [];
        $groups = [];
        $indexes = [];
        $refused = [];
        foreach ($questions as $index => $question) {
            [$op, $path] = $question;
            $limit = $question[2] ?? 0;
            if ($path === '') {
                continue;
            }
            if (PathNormalizer::holdsNulByte($path)) {
                // It names no file, so it gets a missing path's answer and never reaches the disk.
                if (!isset($refused[$path])) {
                    $refused[$path] = true;
                    $this->logRefusal(PathNormalizer::refuseNulByte($path, 'A stored path Tabularr was asked about'));
                }
                $answers[$index] = false;
                continue;
            }
            $root = $this->rootOf($path);
            $network = $this->isNetworkRoot($root);
            $allowed[$root] ??= $network ? $this->shouldAsk($root) : $this->shouldProbe($path);
            if (!$allowed[$root]) {
                continue;
            }
            $php = WindowsLongPath::forPhp($path);
            if ($network) {
                $groups[$root][] = [$op, $php, $limit];
                $indexes[$root][] = $index;
                continue;
            }
            $startedAt = $this->clock->now();
            $answer = DiskOps::answer($op, $php, $limit);
            $this->recordProbe($path, ($this->clock->now() - $startedAt) * 1000);
            $answers[$index] = self::stored($op, $path, $php, $answer);
        }
        if ($groups === []) {
            return $this->withoutAwayShares($questions, $answers);
        }

        foreach ($this->disk->ask($groups, true, $patienceSeconds) as $root => $result) {
            foreach ($result['answers'] as $position => $answer) {
                $index = $indexes[$root][$position] ?? null;
                if ($index !== null) {
                    $answers[$index] = self::stored($questions[$index][0], $questions[$index][1], $groups[$root][$position][1], $answer);
                }
            }
            // A child that answered every question proves its share fast. One that answered
            // some says the share answers, so it marks nothing and is ended, unless it waits on
            // a read. One that asked the share too long with no answer, or waits on a read,
            // marks it, as a slow probe in this process would, and stays to watch it. A child
            // that had barely started says nothing about its share, and nor does one that could
            // not start, which DiskQuestions has already warned about.
            $waitingOn = $groups[$root][self::firstUnanswered($result['answers'])] ?? $groups[$root][0];
            $waitsOnRead = $result['answers'] !== [] && $waitingOn[0] === DiskOps::READ;
            if (!$result['finished'] && $result['answers'] !== [] && !$waitsOnRead) {
                ($result['watch'] ?? null)?->end();
                $this->logger->debug(sprintf(
                    'The disk question child for %s answered %d of %d questions in time, so the rest are not checked and %s is not marked as not answering.',
                    $root,
                    count($result['answers']),
                    count($groups[$root]),
                    $root,
                ), LogCategory::forClass(self::class));
                continue;
            }
            $askedMs = array_key_exists('askedSeconds', $result)
                ? ($result['askedSeconds'] ?? 0.0) * 1000
                : ($patienceSeconds ?? SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS) * 1000;
            if (!$result['finished'] && $askedMs < SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS) {
                ($result['watch'] ?? null)?->end();
                if (isset($result['couldNotStart'])) {
                    continue;
                }
                $asked = $result['askedSeconds'] ?? null;
                $this->logger->notice($asked === null
                    ? sprintf('The disk question child for %s did not start in time, so %s is not marked as not answering.', $root, $root)
                    : sprintf(
                        'The disk question child for %s started late and asked it for only %d ms, so %s is not marked as not answering.',
                        $root,
                        (int) ($asked * 1000),
                        $root,
                    ), LogCategory::forClass(self::class));
                continue;
            }
            if (!$result['finished']) {
                if ($waitsOnRead) {
                    $this->logger->debug(sprintf(
                        'The disk question child for %s answered %d of %d questions and waits on a read, so %s is marked as not answering.',
                        $root,
                        count($result['answers']),
                        count($groups[$root]),
                        $root,
                    ), LogCategory::forClass(self::class));
                }
                $this->watchQuestions[$root] = $waitingOn;
                $this->keepWatch($root, $result['watch'] ?? null);
            }
            $this->judge($questions[$indexes[$root][0]][1], $result['finished'] ? 0.0 : $askedMs);
        }
        ksort($answers);

        return $this->withoutAwayShares($questions, $answers);
    }

    /**
     * The position of the first question a child has not answered, the one it was asking when
     * its patience ran out, because a child answers its questions in order.
     *
     * @param array<int, mixed> $answers
     */
    private static function firstUnanswered(array $answers): int
    {
        $position = 0;
        while (array_key_exists($position, $answers)) {
            $position++;
        }

        return $position;
    }

    /** The answer to one question, or null when the disk gave none. */
    public function answer(string $op, string $path, int $limit = 0): mixed
    {
        $answers = $this->ask([[$op, $path, $limit]]);

        return array_key_exists(0, $answers) ? $answers[0] : null;
    }

    /**
     * `type`, `size` and `mtime` of what is at `$path`, false when nothing is there, or null
     * when the disk gave no answer.
     *
     * @return array{type: string, size: int, mtime: int}|false|null
     */
    public function stat(string $path): array|false|null
    {
        return self::statAnswer($this->ask([[DiskOps::STAT, $path]]), 0);
    }

    /**
     * The {@see stat()} answer at `$index` of what {@see ask()} returned, for a caller that asks
     * a stat beside other questions so one child answers them all.
     *
     * @param array<int, mixed> $answers
     * @return array{type: string, size: int, mtime: int}|false|null
     */
    public static function statAnswer(array $answers, int $index): array|false|null
    {
        $answer = $answers[$index] ?? null;

        return is_array($answer) && is_string($answer['type'] ?? null) && is_int($answer['size'] ?? null) && is_int($answer['mtime'] ?? null)
            ? ['type' => $answer['type'], 'size' => $answer['size'], 'mtime' => $answer['mtime']]
            : ($answer === null ? null : false);
    }

    /**
     * The entry names of the folder at `$path`, false when it cannot be listed, or null when
     * the disk gave no answer.
     *
     * @return list<string>|false|null
     */
    public function listFolder(string $path): array|false|null
    {
        $answer = $this->answer(DiskOps::LIST, $path);
        if ($answer === null) {
            return null;
        }

        return is_array($answer) ? array_values(array_filter($answer, is_string(...))) : false;
    }

    /** The first `$limit` bytes of the file at `$path`, false when it cannot be read, or null when the disk gave no answer. */
    public function read(string $path, int $limit): string|false|null
    {
        $answer = $this->answer(DiskOps::READ, $path, $limit);

        return is_string($answer) ? $answer : ($answer === null ? null : false);
    }

    /** The real path of `$path`, false when it has none, or null when the disk gave no answer. */
    public function realpath(string $path): string|false|null
    {
        $answer = $this->answer(DiskOps::REALPATH, $path);

        return is_string($answer) ? $answer : ($answer === null ? null : false);
    }

    /**
     * Where `$path` lands with every link resolved, false when it cannot be named, or null when
     * the disk gave no answer. {@see PathNormalizer::landingPath()} holds the rule.
     */
    public function landingPath(string $path): string|false|null
    {
        $answer = $this->answer(self::landingOp(), $path);

        return is_string($answer) ? $answer : ($answer === null ? null : false);
    }

    /**
     * The question {@see ask()} takes for where `$path` lands, as {@see landingOp()} picks it.
     *
     * @return array{string, string}
     */
    public function landingQuestion(string $path): array
    {
        return [self::landingOp(), $path];
    }

    /**
     * The {@see DiskOps} question for where a path lands: the final path on Windows and the real
     * path elsewhere, as {@see PathNormalizer::landingPath()} answers. The disk of this host
     * answers it, so this host's platform picks it.
     */
    public static function landingOp(): string
    {
        return HostPlatform::current()->isWindows() ? DiskOps::FINAL_PATH : DiskOps::REALPATH;
    }

    /** Whether `$path` is readable, or null when the disk gave no answer. */
    public function isReadable(string $path): ?bool
    {
        return self::flag($this->answer(DiskOps::READABLE, $path));
    }

    /** Whether `$path` is a symbolic link, or null when the disk gave no answer. */
    public function isLink(string $path): ?bool
    {
        return self::flag($this->answer(DiskOps::IS_LINK, $path));
    }

    /** The free bytes under `$path`, false when unknown, or null when the disk gave no answer. */
    public function freeSpace(string $path): float|false|null
    {
        $answer = $this->answer(DiskOps::FREE, $path);

        return is_float($answer) || is_int($answer) ? (float) $answer : ($answer === null ? null : false);
    }

    /** Whether `$path` is on a share, so a request asks it from a child. */
    public function isOnShare(string $path): bool
    {
        return $this->isNetworkRoot($this->rootOf($path));
    }

    /**
     * Whether a filesystem probe of `$path` is worth attempting.
     *
     * False means the storage root answered slowly recently, or this window's budget is
     * spent. Either way the caller has no information about the path.
     */
    public function shouldProbe(string $path): bool
    {
        $now = $this->clock->now();
        $this->openWindowIfStale($now);
        $root = $this->rootOf($path);

        if (isset($this->forcedProbe[$root])) {
            unset($this->forcedProbe[$root], $this->retryAfter[$root], $this->provedFast[$root]);
            $this->forgetShared($root);

            return true;
        }

        if ($this->markHolds($root, $this->isNetworkRoot($root))) {
            return false;
        }

        if (isset($this->provedFast[$root])) {
            return true;
        }

        return $this->spentMs < SettingsRegistry::UNREACHABLE_ROOT_BUDGET_MS;
    }

    /**
     * Let the next probe for each named storage root run immediately.
     *
     * @param list<string> $paths Paths selected by an explicit user retry.
     */
    public function retryNow(array $paths): void
    {
        foreach ($paths as $path) {
            $path = trim($path);
            if ($path !== '') {
                $this->forcedProbe[$this->rootOf($path)] = true;
            }
        }
    }

    /**
     * Records what a probe that the disk answered cost. Every probe counts against the window
     * budget, and the root counts as answering however long the answer took, so a slow answer
     * from a busy disk never marks it and clears a mark it had. Only a question that gets no
     * answer in time marks a root, as {@see ask()} and {@see recordChildProbe()} record it.
     */
    public function recordProbe(string $path, float $elapsedMs): void
    {
        $this->openWindowIfStale($this->clock->now());
        $this->spentMs += $elapsedMs;
        $root = $this->rootOf($path);
        unset($this->retryAfter[$root]);
        $this->proveFast($root);
    }

    /**
     * Records how long a child asked about `$path` with no answer, which marks its root once it
     * reaches {@see SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS}, without spending the
     * window budget.
     */
    public function recordChildProbe(string $path, float $elapsedMs): void
    {
        $this->judge($path, $elapsedMs);
    }

    /**
     * Records the share that holds `$path` as silent for every thread and process, as a question
     * that waited `$silentSeconds` would, and starts the watch that clears the record once the
     * share answers again.
     *
     * A run that waited on a share in its own way and gave it up calls this, as Read Detailed
     * MediaInfo does, so the scans, the folder watcher, and the schedule's next run learn of it.
     * The watch ends with the run's process, and the record still names it, so the next process
     * that asks about the share asks it briefly and keeps a watch of its own while it stays silent.
     */
    public function recordSilentShare(string $path, float $silentSeconds): void
    {
        $root = $this->rootOf($path);
        // The run names the share in its own warning, so the mark is logged at debug level,
        // as a later mark of the same root is, and the Events page has one row for the give-up.
        $this->everMarked[$root] = true;
        $this->judge($path, max($silentSeconds * 1000, (float) SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS));
        if ($this->isNetworkRoot($root)) {
            $this->markHolds($root, true);
        }
    }

    /**
     * Proves the root of `$path` fast or marks it, by what a question about it cost. The cost
     * of a child is not spent from the window budget, which bounds the probes this process
     * waits on itself. A silent share charged there left a local disk not yet proven fast
     * unasked for the rest of the window, and its files read as not answering.
     */
    private function judge(string $path, float $elapsedMs): void
    {
        $now = $this->clock->now();
        $root = $this->rootOf($path);

        if ($elapsedMs < SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS) {
            $this->proveFast($root);

            return;
        }

        unset($this->provedFast[$root]);
        $this->watchQuestions[$root] ??= [DiskOps::STAT, WindowsLongPath::forPhp($path)];
        $alreadyMarked = isset($this->retryAfter[$root]);
        $this->retryAfter[$root] = $now + SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS;
        if ($this->isNetworkRoot($root)) {
            $this->publish($root);
        }

        if ($alreadyMarked) {
            return;
        }

        $this->logMark($root, $elapsedMs);
    }

    /**
     * Whether a file exists, or null when its storage root is not worth probing.
     *
     * A null answer means the caller learned nothing, so it decides what to show. The probe
     * and its timing sit together here because a caller rendering one row per file would
     * otherwise repeat the timing around every `is_file()`. A share path past MAX_PATH is
     * probed in the spelling {@see WindowsLongPath::forPhp()} gives, the one PHP opens.
     */
    public function fileExists(string $path): ?bool
    {
        return self::flag($this->answer(DiskOps::IS_FILE, $path));
    }

    /** Whether a directory exists, or null when its storage root is not worth probing. */
    public function directoryExists(string $path): ?bool
    {
        return self::flag($this->answer(DiskOps::IS_DIR, $path));
    }

    /**
     * The roots currently marked unreachable, each mapped to when it is probed again.
     *
     * {@see \App\Core\Health\UnreachableRootHealthCheck} reports these, which is what lets
     * it read state this process already holds rather than probing storage of its own.
     *
     * @return array<string, float>
     */
    public function markedRoots(): array
    {
        foreach (array_keys($this->retryAfter) as $root) {
            $this->markHolds($root, $this->isNetworkRoot($root));
        }
        $now = $this->clock->now();
        $marked = array_filter($this->retryAfter, static fn(float $retryAt): bool => $now < $retryAt);
        foreach ($this->shared?->all() ?? [] as $root => $record) {
            if (!isset($marked[$root]) && $this->recordHolds($record)) {
                $marked[$root] = $now + ($record['left'] > 0 ? $record['left'] : SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS);
            }
        }

        return $marked;
    }

    /**
     * Whether the root of `$path` is marked, so a question about it gets no answer for now. A
     * record whose watch ended is not, so the caller's own question settles it.
     */
    public function isMarked(string $path): bool
    {
        $root = $this->rootOf($path);
        if (isset($this->retryAfter[$root])) {
            return $this->markHolds($root, $this->isNetworkRoot($root));
        }
        $record = $this->shared?->read($root);

        return $record !== null && $this->recordHolds($record);
    }

    /**
     * The storage root a path depends on, being the unit that can be unreachable on its own.
     *
     * A UNC path resolves to its host and share, and a Windows path to its drive letter.
     * Every other path resolves to the mount that carries it, because a Linux library sits
     * under one directory tree and the mount is what goes away. One install holds
     * 138,000 rows under `/srv/library`, so a first-segment root there would be one key for
     * the whole library and one slow probe would mark all of it.
     *
     * A Mac's table is its `mount` listing, given by the container, so a share mounted inside a
     * library is a root of its own there too. The first segment is the fallback for a host with
     * no mount table, meaning Windows, and for a path no line covers. Under `/Volumes` it is the
     * first two, because a Mac mounts each disk and share there by its own name. One key for all
     * of them let one slow share mark every disk, measured on macOS 27 on 2026-11-11.
     */
    public function rootOf(string $path): string
    {
        $unix = PathNormalizer::toUnix($path);

        if (str_starts_with($unix, '//')) {
            $parts = explode('/', ltrim($unix, '/'));
            $host = $parts[0] ?? '';
            $share = $parts[1] ?? '';

            return '//' . strtolower($host) . ($share === '' ? '' : '/' . strtolower($share));
        }

        if (preg_match('#^([A-Za-z]):#', $unix, $matches) === 1) {
            return strtoupper($matches[1]) . ':';
        }

        $mountPoint = MountTable::mountPointIn($this->mountLines(), $unix);
        if ($mountPoint !== null) {
            return $mountPoint;
        }

        $segments = explode('/', ltrim($unix, '/'));
        if ('/' . $segments[0] === PathReachability::MAC_VOLUMES && ($segments[1] ?? '') !== '') {
            return PathReachability::MAC_VOLUMES . '/' . $segments[1];
        }

        return '/' . $segments[0];
    }

    /**
     * Whether a share root may be asked now. A child is bounded by its patience, so a share is
     * not held to the window budget, only to the wait after it went silent.
     */
    private function shouldAsk(string $root): bool
    {
        if (isset($this->forcedProbe[$root])) {
            unset($this->forcedProbe[$root], $this->retryAfter[$root], $this->provedFast[$root]);
            $this->forgetShared($root);

            return true;
        }

        return !$this->markHolds($root, true);
    }

    /**
     * Whether the mark on `$root` still holds, so a question about it gets no answer now.
     *
     * A mark whose watch has seen the share answer is cleared. While the watch still waits the
     * share has not answered, so a mark that expires is renewed rather than asked again, which
     * would wait the patience once more and leave a second child on the share. A watch that gave
     * up waited a whole mark and heard nothing, so the mark is renewed and a new watch starts.
     * A mark with no watch here defers to a watch another thread or process keeps on the share.
     * Otherwise it holds until it expires, and on a share `$network` starts a new watch
     * meanwhile, which this call does not wait for. An expired mark with no watch is asked again.
     */
    private function markHolds(string $root, bool $network): bool
    {
        $retryAt = $this->retryAfter[$root] ?? null;
        if ($retryAt === null) {
            return $network && $this->sharedMarkHolds($root);
        }
        $state = $this->pollWatch($root);
        if ($state === self::ANSWERED) {
            unset($this->retryAfter[$root]);

            return false;
        }
        $now = $this->clock->now();
        if ($state === self::WAITING) {
            if ($now >= $retryAt) {
                $this->renew($root);
            }

            return true;
        }
        if ($network && $this->watchedElsewhere($root)) {
            unset($this->retryAfter[$root]);

            return true;
        }
        if ($state === self::GAVE_UP && $network && $this->watchAgain($root)) {
            $this->renew($root);

            return true;
        }
        if ($now >= $retryAt) {
            unset($this->retryAfter[$root]);

            return $network && $this->sharedMarkHolds($root);
        }
        if ($network && $this->watchAgain($root)) {
            $this->publish($root);
        }

        return true;
    }

    /**
     * Whether the record another thread or process wrote for `$root` holds, for a guard with no
     * mark of its own on it.
     *
     * A record whose watch still runs holds, and an expired one is renewed. One whose watch this
     * host cannot see holds until it expires. A record with no watch holds until it expires, and
     * this guard starts the watch. A record whose watch ended has the share asked briefly,
     * through {@see takeOver()}.
     */
    private function sharedMarkHolds(string $root): bool
    {
        $record = $this->shared?->read($root);
        if ($this->shared === null || $record === null) {
            return false;
        }
        $watching = $this->shared->watching($record['watch'], $record['started']);
        if ($watching === true) {
            if ($record['left'] <= 0) {
                $this->shared->write($root, SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS, $record['watch'], $record['question'], $record['started']);
            }

            return true;
        }
        if ($watching === null && $record['left'] > 0) {
            return true;
        }
        if ($record['watch'] > 0 && $watching === false) {
            return $this->takeOver($root, $record['question']);
        }
        if ($record['left'] <= 0) {
            $this->forgetShared($root);

            return false;
        }
        $this->retryAfter[$root] = $this->clock->now() + $record['left'];
        $this->watchQuestions[$root] = $record['question'];
        if ($this->watchAgain($root)) {
            $this->publish($root);
        }

        return true;
    }

    /**
     * Asks the question of the watch that ended with a short patience. A share that answers is
     * proved fast and its record cleared. A child still asking becomes the watch here, and the
     * mark is renewed under it.
     *
     * @param array{0: string, 1: string, 2?: int} $question
     */
    private function takeOver(string $root, array $question): bool
    {
        $result = $this->disk->ask([$root => [$question]], true, self::HANDOVER_PATIENCE_SECONDS)[$root] ?? null;
        if ($result !== null && $result['finished']) {
            $this->proveFast($root);

            return false;
        }
        $this->watchQuestions[$root] = $question;
        $this->keepWatch($root, $result['watch'] ?? null);
        $this->renew($root);

        return true;
    }

    /** Whether the record of `$root` names a watch that still runs, which is not this guard's. */
    private function watchedElsewhere(string $root): bool
    {
        $record = $this->shared?->read($root);

        return $record !== null && $this->shared?->watching($record['watch'], $record['started']) === true;
    }

    /**
     * Whether a record holds without asking anything: its watch still runs, or it has not
     * expired and has no watch or one this host cannot see.
     *
     * @param array{left: float, watch: int, started: string, question: array{0: string, 1: string, 2?: int}} $record
     */
    private function recordHolds(array $record): bool
    {
        $watching = $this->shared?->watching($record['watch'], $record['started']);

        return $watching === true || ($record['left'] > 0 && ($record['watch'] === 0 || $watching === null));
    }

    /** Starts a new watch of `$root` asking its last unanswered question, and says whether one runs. */
    private function watchAgain(string $root): bool
    {
        $question = $this->watchQuestions[$root] ?? null;
        if ($question === null) {
            return false;
        }
        $this->keepWatch($root, $this->disk->watch($root, $question));

        return isset($this->watches[$root]);
    }

    /** Marks `$root` for a whole retry period from now, and records it for every thread. */
    private function renew(string $root): void
    {
        $this->retryAfter[$root] = $this->clock->now() + SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS;
        $this->publish($root);
    }

    /** Records the mark of `$root`, its watch and the watch's question, for every thread and process. */
    private function publish(string $root): void
    {
        $retryAt = $this->retryAfter[$root] ?? null;
        $question = $this->watchQuestions[$root] ?? null;
        if ($this->shared === null || $retryAt === null || $question === null) {
            return;
        }
        $this->shared->write($root, $retryAt - $this->clock->now(), ($this->watches[$root] ?? null)?->pid() ?? 0, $question);
    }

    /** Clears the record of a share's mark, because the share answered or a person asked again. */
    private function forgetShared(string $root): void
    {
        if ($this->shared !== null && $this->isNetworkRoot($root)) {
            $this->shared->clear($root);
        }
    }

    /** Proves `$root` fast: its watch ends, its record clears, and its return is logged once. */
    private function proveFast(string $root): void
    {
        $this->provedFast[$root] = true;
        $this->endWatch($root);
        unset($this->watchQuestions[$root]);
        $this->forgetShared($root);
        $this->logRecovery($root);
    }

    /**
     * What the watch of `$root` says. {@see ANSWERED} proves the root fast, {@see WAITING}
     * means it still waits on the share, and {@see GAVE_UP} or {@see NO_WATCH} that none waits.
     */
    private function pollWatch(string $root): string
    {
        $watch = $this->watches[$root] ?? null;
        if ($watch === null) {
            return self::NO_WATCH;
        }
        $state = $watch->poll();
        if ($state === null) {
            return self::WAITING;
        }
        $this->endWatch($root);
        if ($state === false) {
            return self::GAVE_UP;
        }
        $this->proveFast($root);

        return self::ANSWERED;
    }

    /**
     * Keeps `$watch` as the watch of `$root`, and ends the one it had, so one child watches a
     * share and the newest has the longest left to wait.
     */
    private function keepWatch(string $root, ?ShareWatch $watch): void
    {
        if ($watch === null) {
            return;
        }
        $this->endWatch($root);
        $this->watches[$root] = $watch;
    }

    private function endWatch(string $root): void
    {
        if (isset($this->watches[$root])) {
            $this->watches[$root]->end();
            unset($this->watches[$root]);
        }
    }

    /**
     * The answers with each false answer under a folder where a share is away taken out, and an
     * empty listing of one, because the share's files are not known to be gone.
     *
     * A false answer about the away folder itself stands. Its absence is what made it away, so
     * a missing library folder still reads as missing to the page that names it.
     *
     * @param list<array{0: string, 1: string, 2?: int}> $questions
     * @param array<int, mixed> $answers
     * @return array<int, mixed>
     */
    private function withoutAwayShares(array $questions, array $answers): array
    {
        if ($this->away === null) {
            return $answers;
        }
        $missing = [];
        foreach ($answers as $index => $answer) {
            if ($answer === false || ($answer === [] && $questions[$index][0] === DiskOps::LIST)) {
                $missing[$index] = PathNormalizer::normalize($questions[$index][1]);
            }
        }
        if ($missing === []) {
            return $answers;
        }
        $away = $this->away->holding(array_values(array_unique($missing)));
        if ($away === []) {
            return $answers;
        }
        foreach ($missing as $index => $path) {
            $covering = ConfiguredMounts::deepestCovering($away, $path);
            if ($covering === null || ($answers[$index] === false && PathNormalizer::equalsOnDisk($covering, $path))) {
                continue;
            }
            unset($answers[$index]);
        }

        return $answers;
    }

    /**
     * Whether a root is a share: a UNC path, a mapped network drive, a mount of a network
     * filesystem type, an automount point, or a volume macOS mounts under `/Volumes`, which may
     * be a share.
     *
     * An automount point counts whatever it mounts. Idle, its first access waits for the mount,
     * which systemd gives 90 s, and mounted, the share's line follows the automounter's.
     */
    private function isNetworkRoot(string $root): bool
    {
        if (str_starts_with($root, '//')) {
            return true;
        }
        if (preg_match('#^([A-Z]):$#', $root, $matches) === 1) {
            return $this->platform->isWindows() && $this->isRemoteDrive($matches[1]);
        }
        $macVolume = $this->platform === HostPlatform::MacOs && str_starts_with($root, PathReachability::MAC_VOLUMES . '/');
        $found = false;
        foreach ($this->mountLines() as [$mountPoint, $type]) {
            if (PathNormalizer::normalize($mountPoint) === $root || ($mountPoint === '/' && $root === '/')) {
                if ($macVolume || $type === self::AUTOFS || in_array($type, self::NETWORK_TYPES, true)) {
                    return true;
                }
                $found = true;
            }
        }
        if ($found) {
            return false;
        }

        return $macVolume;
    }

    /** Whether a Windows drive letter names a network drive, read once a window. */
    private function isRemoteDrive(string $letter): bool
    {
        $this->mountLines();
        if (!array_key_exists($letter, $this->remoteDrives)) {
            $reader = new FilesystemTypeReader(platform: HostPlatform::Windows, windowsDriveType: $this->windowsDriveType);
            $this->remoteDrives[$letter] = $reader->forPath($letter . ':\\') === 'smb';
        }

        return $this->remoteDrives[$letter];
    }

    /** A yes-or-no answer, or null when the disk gave none. */
    private static function flag(mixed $answer): ?bool
    {
        return is_bool($answer) ? $answer : null;
    }

    /**
     * An answer in the spelling the app stores. A realpath of a path PHP opens by its device
     * spelling comes back in that spelling, so it is turned back, as
     * {@see PathNormalizer::realpathAnyLength()} does.
     */
    private static function stored(string $op, string $path, string $php, mixed $answer): mixed
    {
        if ($op !== DiskOps::REALPATH || !is_string($answer) || $php === $path) {
            return $answer;
        }

        return str_replace('/', '\\', WindowsLongPath::fromPhp(PathNormalizer::toUnix($answer)));
    }

    /**
     * The mount table, read on first use and again once the memo is a window old.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function mountLines(): array
    {
        $now = $this->clock->now();
        $age = $now - $this->mountLinesReadAt;
        if ($this->mountLines === null || $age >= SettingsRegistry::UNREACHABLE_ROOT_BUDGET_WINDOW_SECONDS) {
            $this->mountLines = $this->mountTable->lines();
            $this->mountLinesReadAt = $now;
            $this->remoteDrives = [];
        }

        return $this->mountLines;
    }

    /** The first mark of a root warns and a later one is debug, so an outage logs once. */
    private function logMark(string $root, float $elapsedMs): void
    {
        $level = isset($this->everMarked[$root]) ? LogLevel::Debug : LogLevel::Warning;
        $this->everMarked[$root] = true;

        $this->logger->log($level, sprintf(
            'Storage root %s gave no answer in %.0f ms, so its files are reported without checking '
            . 'the disk for the next %d seconds.',
            $root,
            $elapsedMs,
            SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS,
        ), LogCategory::forClass(self::class));
    }

    /** One line when a root that has been marked answers quickly again. */
    private function logRecovery(string $root): void
    {
        if (!isset($this->everMarked[$root])) {
            return;
        }

        unset($this->everMarked[$root]);
        $this->logger->info(
            sprintf('Storage root %s is answering again, so its files are checked on disk.', $root),
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Start a new budget window once the old one has aged out.
     */
    private function openWindowIfStale(float $now): void
    {
        $age = $now - ($this->windowOpenedAt ?? $now);
        if ($this->windowOpenedAt !== null && $age < SettingsRegistry::UNREACHABLE_ROOT_BUDGET_WINDOW_SECONDS) {
            return;
        }

        $this->windowOpenedAt = $now;
        $this->spentMs = 0.0;
    }
}
