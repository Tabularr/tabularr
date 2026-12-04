<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\Json;
use App\Core\Utils\ProcessUtils;

/**
 * Asks the disk questions about paths on shares from children, one per share, and waits for
 * all of them together for at most its patience. {@see UnreachableRootGuard} sends a request's
 * share paths here, so no request makes a call that a silent share would hold.
 *
 * A share whose server just went silent can answer a stat or an open from the client's cache
 * for about a second, so a check that passes says nothing about the next call. Only a child
 * makes every call to the share, so only a child can be left waiting, and the request moves on
 * once its patience runs out.
 *
 * A share can fail calls at once while it does not answer, as the Windows SMB client does
 * after its first timeout and as a Mac share that unmounted does. So the child passes on a false
 * answer only once the share root answers, and a request reads a share that dropped as not
 * answering rather than as files that are gone.
 *
 * A child still asking once the patience runs out can come back as a {@see ShareWatch}, which
 * finishes when its share answers again. The request that started it waited no longer for it.
 *
 * A child writes a `ready` line before it touches the share, and a result says how long its
 * child had asked by the end of the patience, null when it never started. The patience counts
 * from the call, starting the children included, so a slow start shortens the wait rather than
 * adding to it. With three busy processes per core on Windows on 2026-11-12, a start passed the
 * 3 s patience in 142 of 240 children.
 *
 * The child is `bin/disk-answer.php`, run with no ini and no autoloader. Its answers come back
 * on a pipe on POSIX and on a socket on Windows, because `stream_select()` waits on a socket
 * and not on a Windows process pipe.
 *
 * On POSIX the child starts with the descriptors it inherited past 2 closed, as
 * {@see ProcessUtils::argvWithFdCleanup()} starts it. A watch lives up to 5 minutes, and
 * kept every file the server had open without close-on-exec as long. Measured on Debian 13
 * on 2026-11-12: a watch held the app's logs and the worker's script, 12 descriptors in all.
 * The PHP session file was not among them, because PHP opens it close-on-exec.
 *
 * On POSIX a child that answered every question of a batch is asked again for the same share,
 * for {@see SettingsRegistry::SHARE_CHILD_REUSE_SECONDS} after its answers. Each new child costs
 * a fork of the server and a PHP start, about 31 ms a request for a film on a share, measured on
 * Debian 13 on 2026-11-12, which a player seeking paid on every request. A reused child is asked
 * as a new one is and the request waits for it as long, so a silent share still costs the
 * patience and no more. One that answered late becomes the watch, and one that has exited is
 * replaced. Windows starts a child per question as before.
 *
 * A kept child costs about 31 MB of its own memory, measured on Debian 13 on 2026-11-12, so it
 * exits after {@see SettingsRegistry::SHARE_CHILD_IDLE_SECONDS} without questions. Its exit is
 * reaped by the next question this object asks, or by {@see endStaleChildren()}, which the web
 * kernel calls after each request. A thread that serves nothing more keeps its exited child
 * unreaped until it does.
 */
class DiskQuestions
{
    /** The child that answers about one share. */
    public const string SCRIPT = __DIR__ . '/../../../bin/disk-answer.php';

    /** The longest one wait for output lasts, so a failing `stream_select()` cannot spin. */
    private const float SELECT_ERROR_PAUSE_SECONDS = 0.05;

    /**
     * Every instance in this thread, so {@see endStaleChildren()} reaches their kept children.
     *
     * @var \WeakMap<self, true>|null
     */
    private static ?\WeakMap $instances = null;

    /** @var non-empty-list<string> */
    private readonly array $phpPrefix;

    private readonly bool $reuseChildren;

    /**
     * The children that answered every question of their last batch, by share root: the pipe
     * the next batch goes to and when they answered, in monotonic seconds.
     *
     * @var array<string, array{process: resource, input: resource, output: resource, answeredAt: float}>
     */
    private array $idle = [];

    /**
     * @param non-empty-list<string>|null $phpPrefix The PHP CLI, {@see PhpCliCommand::prefix()} outside a test.
     * @param string $script The child, {@see SCRIPT} outside a test.
     * @param bool|null $reuseChildren Whether a child that answered is asked again. Null means
     *        on POSIX for {@see SCRIPT}, the child that reads batch after batch.
     * @param float $reuseSeconds How long after its answers a child is asked again. A test passes less.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        ?array $phpPrefix = null,
        private readonly string $script = self::SCRIPT,
        private readonly float $patienceSeconds = SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
        ?bool $reuseChildren = null,
        private readonly float $reuseSeconds = SettingsRegistry::SHARE_CHILD_REUSE_SECONDS,
    ) {
        $this->phpPrefix = $phpPrefix ?? PhpCliCommand::prefix();
        $this->reuseChildren = $reuseChildren ?? (HostPlatform::current() !== HostPlatform::Windows && $script === self::SCRIPT);
        self::$instances ??= new \WeakMap();
        self::$instances[$this] = true;
    }

    /** Ends the children kept for later batches. */
    public function __destruct()
    {
        $this->endIdle(array_keys($this->idle));
    }

    /**
     * Ends and reaps every kept child in this thread that is past its reuse window, so one that
     * exited after its idle limit does not stay a zombie. It costs a clock read when none is.
     */
    public static function endStaleChildren(): void
    {
        foreach (self::$instances ?? [] as $instance => $kept) {
            $instance->endStale();
        }
    }

    /** Ends the kept children past their reuse window. */
    private function endStale(): void
    {
        if ($this->idle === []) {
            return;
        }
        $now = hrtime(true) / 1e9;
        $reuse = $this->reuseSeconds;
        $this->endIdle(array_keys(array_filter($this->idle, static fn(array $child): bool => $now - $child['answeredAt'] > $reuse)));
    }

    /**
     * Asks each group's questions from a child of its own.
     *
     * @param array<string, list<array{0: string, 1: string, 2?: int}>> $groups Questions by
     *        share root as {@see UnreachableRootGuard::rootOf()} names it, each `[question, path
     *        in the spelling PHP opens, byte limit]`.
     * @param bool $keepUnfinished Whether a child still asking once the patience runs out comes
     *        back as `watch` rather than being ended. The caller then ends it.
     * @param float|null $patienceSeconds How long to wait from this call, starting the children
     *        included, this object's patience when null.
     * @return array<string, array{answers: array<int, mixed>, finished: bool, askedSeconds?: float|null, couldNotStart?: true, watch?: ShareWatch}>
     *         By the same keys. A question with no answer has no entry, `finished` says the
     *         child answered every question before the patience ran out, `askedSeconds` how
     *         long the child had asked by then, null when it never started, and `couldNotStart`
     *         that no child could be started, which this logs.
     */
    public function ask(array $groups, bool $keepUnfinished = false, ?float $patienceSeconds = null): array
    {
        $deadline = hrtime(true) + (int) (max(0.0, $patienceSeconds ?? $this->patienceSeconds) * 1e9);
        $this->endStale();
        $children = [];
        $results = [];
        foreach ($groups as $key => $questions) {
            $child = $this->take($key, $questions) ?? $this->start($questions, $key);
            if ($child === null) {
                $this->logger->warning('Could not start the disk question child for ' . $key . ', so this request has no answer about it.', LogCategory::forClass(self::class));
                $results[$key] = ['answers' => [], 'finished' => false, 'askedSeconds' => null, 'couldNotStart' => true];
                continue;
            }
            $children[$key] = $child + ['buffer' => '', 'answers' => [], 'done' => false, 'answered' => false];
        }

        while (array_filter($children, static fn(array $child): bool => !$child['done']) !== []) {
            $remaining = ($deadline - hrtime(true)) / 1e9;
            if ($remaining <= 0) {
                break;
            }
            $this->collect($children, $remaining);
            $this->replaceExitedReused($children, $groups);
        }

        $ending = [];
        $now = hrtime(true);
        foreach ($children as $key => $child) {
            $finished = $child['done'] && count($child['answers']) === count($groups[$key]);
            $asked = $child['askedAt'] === null ? null : max(0.0, ($now - $child['askedAt']) / 1e9);
            $results[$key] = ['answers' => $child['answers'], 'finished' => $finished, 'askedSeconds' => $asked];
            if ($keepUnfinished && !$child['done']) {
                // The watch reads until the child's done line, and the closed input ends it after.
                self::closeInput($child['input']);
                $results[$key]['watch'] = new ChildShareWatch($child['process'], $child['output'], $child['buffer']);
                continue;
            }
            if ($finished && $child['answered'] && $child['buffer'] === '' && is_resource($child['input'])) {
                $this->idle[$key] = ['process' => $child['process'], 'input' => $child['input'], 'output' => $child['output'], 'answeredAt' => hrtime(true) / 1e9];
                continue;
            }
            self::closeInput($child['input']);
            $ending[] = ['process' => $child['process'], 'output' => $child['output']];
        }
        PathAnswerChild::end($ending);

        return $results;
    }

    /**
     * The child kept for `$root` with `$questions` handed to it, or null when none is kept or
     * the one kept has exited. A child that exits as it is asked is replaced by
     * {@see replaceExitedReused()}.
     *
     * @param list<array{0: string, 1: string, 2?: int}> $questions
     * @return array{process: resource, input: resource|null, output: resource, reused: bool, askedAt: int|float|null}|null
     */
    private function take(string $root, array $questions): ?array
    {
        $child = $this->idle[$root] ?? null;
        if ($child === null) {
            return null;
        }
        unset($this->idle[$root]);
        $line = self::line($questions);
        // An idle child writes nothing, so a byte to read, or the end of its output, says it has gone.
        $quiet = @fread($child['output'], 1) === '' && !feof($child['output']);
        if (!$quiet || !proc_get_status($child['process'])['running'] || @fwrite($child['input'], $line) !== strlen($line)) {
            self::closeInput($child['input']);
            PathAnswerChild::end([['process' => $child['process'], 'output' => $child['output']]]);

            return null;
        }

        return ['process' => $child['process'], 'input' => $child['input'], 'output' => $child['output'], 'reused' => true, 'askedAt' => hrtime(true)];
    }

    /**
     * One batch as the line the child reads. A path travels base64 encoded, because a name that
     * is not UTF-8 would fail the JSON of the whole batch, and the child loads no class of ours.
     *
     * @param list<array{0: string, 1: string, 2?: int}> $questions
     */
    private static function line(array $questions): string
    {
        return (Json::encodeValue(array_map(
            static fn(array $question): array => [$question[0], base64_encode($question[1]), ...array_slice($question, 2)],
            $questions,
        )) ?? '[]') . "\n";
    }

    /**
     * Starts a new child in place of each reused one that ended before its first answer, so a
     * child that exited between two requests does not read as a silent share.
     *
     * @param array<string, array{process: resource, input: resource|null, output: resource, reused: bool, askedAt: int|float|null, buffer: string, answers: array<int, mixed>, done: bool, answered: bool}> $children
     * @param array<string, list<array{0: string, 1: string, 2?: int}>> $groups
     */
    private function replaceExitedReused(array &$children, array $groups): void
    {
        foreach ($children as $key => $child) {
            if (!$child['reused'] || !$child['done'] || $child['answered'] || $child['answers'] !== []) {
                continue;
            }
            self::closeInput($child['input']);
            PathAnswerChild::end([['process' => $child['process'], 'output' => $child['output']]]);
            $fresh = $this->start($groups[$key], $key);
            $children[$key] = $fresh === null
                ? ['reused' => false] + $child
                : $fresh + ['buffer' => '', 'answers' => [], 'done' => false, 'answered' => false];
        }
    }

    /**
     * Ends the kept children of `$roots`.
     *
     * @param list<string> $roots
     */
    private function endIdle(array $roots): void
    {
        $ending = [];
        foreach ($roots as $root) {
            $child = $this->idle[$root] ?? null;
            unset($this->idle[$root]);
            if ($child !== null) {
                self::closeInput($child['input']);
                $ending[] = ['process' => $child['process'], 'output' => $child['output']];
            }
        }
        if ($ending !== []) {
            PathAnswerChild::end($ending);
        }
    }

    /** @param resource|null $input */
    private static function closeInput(mixed $input): void
    {
        if (is_resource($input)) {
            fclose($input);
        }
    }

    /**
     * Starts a child that asks `$question` about the share at `$root` and is read later, or
     * returns null when it could not start.
     *
     * @param array{0: string, 1: string, 2?: int} $question In the spelling PHP opens.
     */
    public function watch(string $root, array $question): ?ShareWatch
    {
        $child = $this->start([$question], $root, false);

        return $child === null ? null : new ChildShareWatch($child['process'], $child['output']);
    }

    /**
     * Starts one child and hands it its questions, or returns null when it could not start.
     *
     * Its input stays open when this object reuses children, so it can be asked again, and is
     * closed after the questions otherwise, which ends it once it has answered them.
     *
     * @param list<array{0: string, 1: string, 2?: int}> $questions
     * @param string $root The share root, which the child asks before it passes on a false
     *        answer. The child waits for it as long as a mark lasts, since a kept child is how
     *        the guard learns the share answers again.
     * @return array{process: resource, input: resource|null, output: resource, reused: bool, askedAt: int|float|null}|null
     */
    private function start(array $questions, string $root, bool $reusable = true): ?array
    {
        $windows = HostPlatform::current() === HostPlatform::Windows;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => $windows ? ['socket'] : ['pipe', 'w'],
            2 => ['file', $windows ? 'NUL' : '/dev/null', 'w'],
        ];
        $pipes = [];
        $giveUp = (string) SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS;
        $argv = [...$this->phpPrefix, '-n', $this->script, $root, $giveUp, (string) SettingsRegistry::SHARE_CHILD_IDLE_SECONDS];
        $process = @proc_open($windows ? $argv : ProcessUtils::argvWithFdCleanup($argv), $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process) || !isset($pipes[0], $pipes[1]) || !is_resource($pipes[1])) {
            return null;
        }
        // A child that died before it read its question answers nothing, which is how it is read.
        @fwrite($pipes[0], self::line($questions));
        $input = $pipes[0];
        if (!$reusable || !$this->reuseChildren) {
            fclose($pipes[0]);
            $input = null;
        }
        stream_set_blocking($pipes[1], false);

        return ['process' => $process, 'input' => $input, 'output' => $pipes[1], 'reused' => false, 'askedAt' => null];
    }

    /**
     * Waits up to `$timeoutSeconds` for any child to write, and reads what each wrote.
     *
     * @param array<string, array{process: resource, input: resource|null, output: resource, reused: bool, askedAt: int|float|null, buffer: string, answers: array<int, mixed>, done: bool, answered: bool}> $children
     */
    private function collect(array &$children, float $timeoutSeconds): void
    {
        $read = [];
        foreach ($children as $key => $child) {
            if (!$child['done']) {
                $read[$key] = $child['output'];
            }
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
            if (is_string($chunk) && $chunk !== '') {
                $child['askedAt'] ??= hrtime(true);
            }
            $child['buffer'] .= $chunk === false ? '' : $chunk;
            while (($newline = strpos($child['buffer'], "\n")) !== false) {
                self::accept($child, substr($child['buffer'], 0, $newline));
                $child['buffer'] = substr($child['buffer'], $newline + 1);
            }
            if ($chunk === false || feof($child['output'])) {
                if ($child['buffer'] !== '') {
                    self::accept($child, $child['buffer']);
                    $child['buffer'] = '';
                }
                $child['done'] = true;
            }
            unset($child);
        }
    }

    /**
     * Applies one line of a child's output.
     *
     * @param array{process: resource, input: resource|null, output: resource, reused: bool, askedAt: int|float|null, buffer: string, answers: array<int, mixed>, done: bool, answered: bool} $child
     */
    private static function accept(array &$child, string $line): void
    {
        $decoded = Json::decodeValue(trim($line), $error, true);
        if (!is_array($decoded)) {
            return;
        }
        if (($decoded['done'] ?? false) === true) {
            $child['done'] = true;
            $child['answered'] = true;

            return;
        }
        if (!is_int($decoded['i'] ?? null) || !array_key_exists('v', $decoded)) {
            return;
        }
        $child['answers'][$decoded['i']] = self::decode($decoded['v']);
    }

    /** A child's answer as the question gave it: a string and a list of names arrive base64 encoded. */
    private static function decode(mixed $value): mixed
    {
        if (is_array($value) && is_string($value['s'] ?? null) && count($value) === 1) {
            return base64_decode($value['s'], true);
        }
        if (is_array($value) && is_array($value['l'] ?? null) && count($value) === 1) {
            return array_values(array_filter(array_map(
                static fn(mixed $name): string|false => is_string($name) ? base64_decode($name, true) : false,
                $value['l'],
            ), is_string(...)));
        }

        return $value;
    }
}
