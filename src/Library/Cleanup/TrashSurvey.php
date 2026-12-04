<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerChild;
use App\Core\Files\ShareRootCheck;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;

/**
 * Asks about trash roots for a web request, which must never wait out a mount's timeout.
 *
 * Each root is asked by a child of its own, `bin/trash-survey.php`, which runs
 * {@see TrashRootJudgment} and checks each copy the caller names. The request waits for all of
 * them together for at most {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS}, then ends
 * every child still running. A root that has not answered by then is
 * {@see TrashSurveyAnswer::SILENT}, and a copy the child had not reached has no answer. A
 * missing root on a Windows share whose server gives no answer is silent too, because the SMB
 * client fails calls to it at once after its first timeout.
 *
 * A share whose server just went silent can answer a stat or an open from the client's cache
 * for about a second, so a check that passes says nothing about the next call. Only a child
 * makes every call to the share, so only a child can be left waiting.
 *
 * The request opens no trash path itself. The child loads only the autoloader, because a full
 * boot reads every library path, and one silent share would then hold the answer about every
 * other root.
 *
 * A child's start is not its root's wait. The child writes a `ready` line before it touches its
 * root, and a request marks a root only once its child has asked it for
 * {@see SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS}, or has said it is silent. With three
 * busy processes per core on 2026-11-12, a start passed the 3 s patience for 292 of 320
 * children, and each would have marked a healthy local disk for 5 minutes. A worker waits
 * {@see SettingsRegistry::CHILD_START_SECONDS} for the start, then the patience for the
 * root.
 *
 * A request shares {@see UnreachableRootGuard}'s mark with every other request. A root whose
 * storage is marked is not asked and reads as silent, and a root that runs out of patience marks
 * its storage, so a silent share costs the Trash page its patience once in the mark's 5 minutes
 * rather than on every load. A worker asks every time.
 *
 * A worker asks the same way. {@see delete()} has the child delete the copies it names, and
 * waits for each one for at most {@see SettingsRegistry::TRASH_DELETE_STALL_SECONDS}, so an
 * Empty Trash job on a share that went silent ends and frees its worker. A question that asks
 * for `volumes` gets the volume of each present copy's folder, which the volume record reads,
 * and waits for each copy the same way, because a worker asks about thousands at once.
 */
class TrashSurvey
{
    /** The child that answers about one root. */
    public const string SCRIPT = __DIR__ . '/../../../bin/trash-survey.php';

    /** How long a Windows child waits after its last line, because Windows can drop it. */
    private const int WINDOWS_LINGER_MICROSECONDS = 200_000;

    /** The longest one wait for output lasts, so a failing `stream_select()` cannot spin. */
    private const float SELECT_ERROR_PAUSE_SECONDS = 0.05;

    /** @var non-empty-list<string> */
    private readonly array $phpPrefix;

    /**
     * @param non-empty-list<string>|null $phpPrefix The PHP CLI, {@see PhpCliCommand::prefix()} outside a test.
     * @param string $script The child, {@see SCRIPT} outside a test.
     */
    public function __construct(
        private readonly TrashLocations $locations,
        private readonly LoggerInterface $logger,
        private readonly UnreachableRootGuard $guard,
        ?array $phpPrefix = null,
        private readonly string $script = self::SCRIPT,
        private readonly float $patienceSeconds = SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
        private readonly float $stallSeconds = SettingsRegistry::TRASH_DELETE_STALL_SECONDS,
        private readonly float $startSeconds = SettingsRegistry::CHILD_START_SECONDS,
    ) {
        $this->phpPrefix = $phpPrefix ?? PhpCliCommand::prefix();
    }

    /**
     * Asks about each root, with the copies under it to check.
     *
     * @param array<string, array{root: string, volume: string|null, paths: array<string, string>, volumes?: bool, check?: bool}> $questions
     *        By the caller's key. `paths` holds each copy's path by the caller's key for it, and
     *        `volumes` asks for the volume of each present copy's folder. `check`, true when
     *        left out, asks for each copy under a root that is present. Each copy under a root
     *        that answers from another volume is checked either way.
     * @return array<string, TrashSurveyAnswer> By the same keys.
     */
    public function ask(array $questions): array
    {
        return $this->run($questions, false);
    }

    /**
     * Has a child delete the copies under each root, after judging the root as {@see ask()}
     * does. Under a root that answers from another volume than the one recorded, a copy found at
     * its path is deleted, and one that is not has no outcome, because it may be on the volume
     * that went away. A copy missing under a root that stopped answering part way through has
     * no outcome either.
     *
     * Each child has {@see SettingsRegistry::CHILD_START_SECONDS} to start, the patience
     * to answer about its root, and then
     * {@see SettingsRegistry::TRASH_DELETE_STALL_SECONDS} for each copy. A child that stalls is
     * ended, and the copies it had not reached have no outcome, so they stay with their records.
     *
     * @param array<string, array{root: string, volume: string|null, paths: array<string, string>}> $questions
     * @return array<string, TrashSurveyAnswer> By the same keys, each with its outcomes.
     */
    public function delete(array $questions): array
    {
        return $this->run($questions, true);
    }

    /**
     * @param array<string, array{root: string, volume: string|null, paths: array<string, string>, volumes?: bool, check?: bool}> $questions
     * @return array<string, TrashSurveyAnswer>
     */
    private function run(array $questions, bool $delete): array
    {
        $configured = $this->locations->configuredFolders();
        $children = [];
        $answers = [];
        $now = hrtime(true);
        $request = !$delete;
        foreach ($questions as $key => $question) {
            $recorded = $question['volume'] !== null && $question['volume'] !== '';
            if ($request && ($question['volumes'] ?? false) !== true && $this->guard->isMarked($question['root'])) {
                $answers[$key] = new TrashSurveyAnswer(TrashSurveyAnswer::SILENT, volumeRecorded: $recorded);
                continue;
            }
            $child = $this->start([
                'root' => PathNormalizer::normalize($question['root']),
                'volume' => $question['volume'],
                'claimed' => $this->locations->isClaimed($question['root']),
                'configured' => $configured,
                'paths' => $question['paths'],
                'volumes' => ($question['volumes'] ?? false) === true,
                'check' => ($question['check'] ?? true) === true,
                'delete' => $delete,
            ]);
            if ($child === null) {
                $this->logger->warning('Could not start the trash survey for ' . $question['root'] . '. It counts as not answering.', LogCategory::forClass(self::class));
                $answers[$key] = new TrashSurveyAnswer(TrashSurveyAnswer::SILENT, volumeRecorded: $recorded);
                continue;
            }
            $worker = $delete || ($question['volumes'] ?? false) === true;
            $children[$key] = $child + [
                'buffer' => '', 'state' => TrashSurveyAnswer::SILENT, 'present' => [], 'volumes' => [], 'outcomes' => [],
                'done' => false, 'askedAt' => null, 'answered' => false,
                'deadline' => $now + (int) (max(0.0, $this->patienceSeconds, $worker ? $this->startSeconds : 0.0) * 1e9),
                'stall' => $worker ? (int) (max($this->patienceSeconds, $this->stallSeconds) * 1e9) : 0,
                'recorded' => $recorded,
            ];
        }

        while (true) {
            $now = hrtime(true);
            $waiting = array_filter($children, static fn(array $child): bool => !$child['done'] && $child['deadline'] > $now);
            if ($waiting === []) {
                break;
            }
            $this->collect($children, (min(array_column($waiting, 'deadline')) - $now) / 1e9);
        }

        $now = hrtime(true);
        foreach ($children as $key => $child) {
            $root = $questions[$key]['root'];
            if ($child['askedAt'] === null) {
                // The child never ran far enough to ask, so its root is not to blame.
                $this->logger->warning(($child['done'] ? 'The trash survey ended with no answer for ' : 'The trash survey did not start in time for ')
                    . $root . '. It counts as not answering.', LogCategory::forClass(self::class));
            } elseif (!$child['done'] || $child['state'] === TrashSurveyAnswer::SILENT) {
                $this->logger->warning('Trash folder stopped answering: ' . $root, LogCategory::forClass(self::class));
                $saidSilent = $child['answered'] && $child['state'] === TrashSurveyAnswer::SILENT;
                $askedMs = ($now - $child['askedAt']) / 1e6;
                if ($request && ($questions[$key]['volumes'] ?? false) !== true
                    && ($saidSilent || $askedMs >= SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS)) {
                    $this->guard->recordChildProbe($root, $saidSilent ? $this->patienceSeconds * 1000 : $askedMs);
                }
            }
            $answers[$key] = new TrashSurveyAnswer($child['state'], $child['present'], $child['recorded'], $child['volumes'], $child['outcomes']);
        }
        PathAnswerChild::end(array_values(array_map(
            static fn(array $child): array => ['process' => $child['process'], 'output' => $child['output']],
            $children,
        )));

        return $answers;
    }

    /**
     * The child's side: reads one question from `$input`, writes its answers to `$output`, and
     * returns the exit code. Its first line is `ready`, written before it touches the root, so
     * the caller can tell a slow start from a silent root.
     *
     * A copy found missing under a present root is missing only while the root still answers
     * on its volume, so the root is judged again before that outcome is written. A share that
     * unmounts or goes silent part way through fails every later copy at once, and each would
     * otherwise lose its record while it stays on the share.
     *
     * @param resource $input
     * @param resource $output
     * @param (\Closure(): bool)|null $stillPresent Whether the root still judges present, which
     *        a test answers. Outside a test it is {@see TrashRootJudgment::state()} again.
     */
    public static function answer($input, $output, ?TrashRootJudgment $judgment = null, ?\Closure $stillPresent = null): int
    {
        $question = Json::decodeStored((string) stream_get_contents($input), $error);
        if (!is_array($question) || !is_string($question['root'] ?? null)) {
            return 2;
        }
        $volume = is_string($question['volume'] ?? null) && $question['volume'] !== '' ? $question['volume'] : null;
        $configured = array_values(array_filter(is_array($question['configured'] ?? null) ? $question['configured'] : [], is_string(...)));
        $paths = is_array($question['paths'] ?? null) ? $question['paths'] : [];
        self::line($output, ['survey' => 'ready']);

        $judgment ??= new TrashRootJudgment();
        $claimed = ($question['claimed'] ?? false) === true;
        $state = $judgment->state($question['root'], $claimed, $configured, $volume);
        // A Windows share whose server went silent fails calls at once after its first
        // timeout, so a root missing there is silent rather than offline, and Forget leaves it.
        if (($state === TrashRootJudgment::OFFLINE || $state === TrashRootJudgment::GONE) && ShareRootCheck::serverSilent($question['root'])) {
            $state = TrashSurveyAnswer::SILENT;
        }
        $stillPresent ??= static fn(): bool => $judgment->state($question['root'], $claimed, $configured, $volume) === TrashRootJudgment::PRESENT;
        self::line($output, ['survey' => 'state', 'state' => $state]);
        $elsewhere = $state === TrashRootJudgment::ELSEWHERE;
        if (($state === TrashRootJudgment::PRESENT || $elsewhere) && ($question['delete'] ?? false) === true) {
            $root = PathNormalizer::landingPath($question['root']);
            foreach ($paths as $key => $path) {
                if (!is_string($path) || !is_string($root)) {
                    continue;
                }
                $outcome = self::deleteOne($path, $root);
                // A copy missing under a root that answers from another volume may be on the
                // volume that went away, and one missing under a root that has stopped answering
                // on its own may still be on it. Neither has an outcome, so each keeps its record.
                if ($outcome === TrashSurveyAnswer::MISSING && ($elsewhere || !$stillPresent())) {
                    continue;
                }
                self::line($output, ['survey' => 'deleted', 'key' => (string) $key, 'outcome' => $outcome]);
            }
        } elseif ($elsewhere || ($state === TrashRootJudgment::PRESENT && ($question['check'] ?? true) !== false)) {
            $volumes = ($question['volumes'] ?? false) === true;
            $folderVolumes = [];
            foreach ($paths as $key => $path) {
                if (!is_string($path)) {
                    continue;
                }
                $present = is_file(WindowsLongPath::forPhp($path));
                $line = ['survey' => 'copy', 'key' => (string) $key, 'present' => $present];
                if ($volumes) {
                    $folder = dirname($path);
                    $line['volume'] = $present ? ($folderVolumes[$folder] ??= $judgment->volumeOf($folder)) : null;
                }
                self::line($output, $line);
            }
        }
        self::line($output, ['survey' => 'done']);
        if (HostPlatform::current() === HostPlatform::Windows) {
            usleep(self::WINDOWS_LINGER_MICROSECONDS);
        }

        return 0;
    }

    /**
     * Deletes one copy for the child, and says what happened, as one of
     * {@see TrashSurveyAnswer::OUTCOMES}. A link, a path whose real path leaves `$root`, and
     * anything but a regular file stay. The empty folders the copy leaves are removed up to the
     * root. Every call opens the device spelling, because a share path past MAX_PATH answers no
     * plain call, and a copy read as missing would lose its record while it stays on disk.
     */
    private static function deleteOne(string $path, string $root): string
    {
        if (is_link(WindowsLongPath::forPhp($path))) {
            return TrashSurveyAnswer::REFUSED;
        }
        $resolved = PathNormalizer::landingPath($path);
        if ($resolved === false) {
            // A copy whose landing cannot be named stays, and so does its record.
            return file_exists(WindowsLongPath::forPhp($path)) ? TrashSurveyAnswer::REFUSED : TrashSurveyAnswer::MISSING;
        }
        if (!PathNormalizer::isAncestorOrEqualOnDisk($root, $resolved)) {
            return TrashSurveyAnswer::OUTSIDE;
        }
        if (!is_file(WindowsLongPath::forPhp($resolved))) {
            return TrashSurveyAnswer::REFUSED;
        }
        if (!@unlink(WindowsLongPath::forPhp($resolved))) {
            return TrashSurveyAnswer::FAILED;
        }
        DirectoryTools::pruneEmptyParentsBelow($path, $root);

        return TrashSurveyAnswer::DELETED;
    }

    /**
     * @param resource $output
     * @param array<string, mixed> $line
     */
    private static function line($output, array $line): void
    {
        fwrite($output, (Json::encodeStored($line) ?? '{}') . "\n");
        fflush($output);
    }

    /**
     * Starts one child and hands it its question, or returns null when it could not start.
     *
     * Its answers come back on a pipe on POSIX and on a socket on Windows, because
     * `stream_select()` waits on a socket and not on a Windows process pipe.
     *
     * @param array<string, mixed> $question
     * @return array{process: resource, output: resource}|null
     */
    private function start(array $question): ?array
    {
        $windows = HostPlatform::current() === HostPlatform::Windows;
        $nullDevice = $windows ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => $windows ? ['socket'] : ['pipe', 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];
        $pipes = [];
        // A child closes what it inherited past 2 first, so a silent root keeps no file of the server open.
        $argv = [...$this->phpPrefix, $this->script];
        $process = @proc_open($windows ? $argv : ProcessUtils::argvWithFdCleanup($argv), $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process) || !isset($pipes[0], $pipes[1]) || !is_resource($pipes[1])) {
            return null;
        }
        // A child that died before it read its question answers nothing, so its root is silent.
        @fwrite($pipes[0], Json::encodeStored($question) ?? '{}');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);

        return ['process' => $process, 'output' => $pipes[1]];
    }

    /**
     * Waits up to `$timeoutSeconds` for any child to write, and reads what each wrote.
     *
     * @param array<string, array{process: resource, output: resource, buffer: string, state: string, present: array<string, bool>, volumes: array<string, string|null>, outcomes: array<string, string>, done: bool, askedAt: float|int|null, answered: bool, deadline: float|int, stall: int, recorded: bool}> $children
     */
    private function collect(array &$children, float $timeoutSeconds): void
    {
        $read = [];
        foreach ($children as $key => $child) {
            if (!$child['done'] && $child['deadline'] > hrtime(true)) {
                $read[$key] = $child['output'];
            }
        }
        // The caller's last deadline can pass before this reads the clock, and `stream_select()`
        // throws on empty arrays.
        if ($read === []) {
            return;
        }
        $write = null;
        $except = null;
        $seconds = (int) $timeoutSeconds;
        $ready = @stream_select($read, $write, $except, $seconds, (int) (($timeoutSeconds - $seconds) * 1e6));
        if ($ready === false) {
            usleep((int) (min($timeoutSeconds, self::SELECT_ERROR_PAUSE_SECONDS) * 1e6));

            return;
        }

        foreach (array_keys($read) as $key) {
            $child = &$children[$key];
            $chunk = fread($child['output'], 65536);
            $child['buffer'] .= $chunk === false ? '' : $chunk;
            while (($newline = strpos($child['buffer'], "\n")) !== false) {
                $kind = self::accept($child, substr($child['buffer'], 0, $newline));
                $child['buffer'] = substr($child['buffer'], $newline + 1);
                $now = hrtime(true);
                $child['askedAt'] ??= $now;
                // A worker gives the root its patience once the child is ready, and each copy the stall.
                if ($child['stall'] > 0) {
                    $child['deadline'] = $now + ($kind === 'ready' ? (int) (max(0.0, $this->patienceSeconds) * 1e9) : $child['stall']);
                }
            }
            if ($chunk === false || feof($child['output'])) {
                if ($child['buffer'] !== '') {
                    self::accept($child, $child['buffer']);
                    $child['askedAt'] ??= hrtime(true);
                    $child['buffer'] = '';
                }
                $child['done'] = true;
            }
            unset($child);
        }
    }

    /**
     * Applies one line of a child's output to what is known about its root, and returns the
     * line's kind, or null when the line is not one.
     *
     * @param array{process: resource, output: resource, buffer: string, state: string, present: array<string, bool>, volumes: array<string, string|null>, outcomes: array<string, string>, done: bool, askedAt: float|int|null, answered: bool, deadline: float|int, stall: int, recorded: bool} $child
     */
    private static function accept(array &$child, string $line): ?string
    {
        $decoded = Json::decodeStored(trim($line), $error);
        if (!is_array($decoded) || !is_string($decoded['survey'] ?? null)) {
            return null;
        }
        $kind = $decoded['survey'];
        if ($kind === 'state' && in_array($decoded['state'] ?? null, [TrashRootJudgment::PRESENT, TrashRootJudgment::OFFLINE, TrashRootJudgment::ELSEWHERE, TrashRootJudgment::GONE, TrashSurveyAnswer::SILENT], true)) {
            $child['state'] = (string) $decoded['state'];
            $child['answered'] = true;
        } elseif ($kind === 'copy' && is_string($decoded['key'] ?? null)) {
            $child['present'][$decoded['key']] = ($decoded['present'] ?? false) === true;
            if (array_key_exists('volume', $decoded)) {
                $child['volumes'][$decoded['key']] = is_string($decoded['volume']) && $decoded['volume'] !== '' ? $decoded['volume'] : null;
            }
        } elseif ($kind === 'deleted' && is_string($decoded['key'] ?? null)
            && in_array($decoded['outcome'] ?? null, TrashSurveyAnswer::OUTCOMES, true)) {
            $child['outcomes'][$decoded['key']] = (string) $decoded['outcome'];
        } elseif ($kind === 'done') {
            $child['done'] = true;
        }

        return $kind;
    }
}
