<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;

/**
 * Asks about each path from a child of its own, which waits in the kernel for a silent path
 * while this process goes on with its loop.
 *
 * The child prints one line once its path has answered, as {@see PathAnswerChild} describes.
 * A path with a child still running has an open question, and the next call reads that child
 * rather than starting another. A child that answered, or ended without a line, is reaped at
 * once, because it has left the kernel call that could hold it.
 *
 * A question an earlier call opened that ends during this call answered late, which
 * {@see PathSilences::answeredLate()} reports, because its child ends on a failed stat as well
 * as on an answer.
 *
 * A question's silence counts from when its child says it has started, so a slow start is not
 * blamed on the path. The call that opens a question waits for that start, for at most
 * {@see SettingsRegistry::CHILD_START_SECONDS}, so every question open after a call has
 * started. A child that has not started by then is ended with one notice, and its path comes
 * back unchecked, because a slow start says nothing about the path.
 *
 * {@see close()} ends the open questions through {@see PathAnswerChild::end()}.
 *
 * A child that cannot start counts as an answer, which leaves the path to the caller's own
 * call, as {@see ChildProcessPathAnswerProbe} does.
 */
final class ChildProcessPathAnswerPoller implements PathAnswerPoller
{
    /** The POSIX child's loop, kept here for the callers and tests that name it. */
    public const string SCRIPT = PathAnswerChild::POSIX_SCRIPT;

    /** The longest one wait for output lasts, so a failing `stream_select()` cannot spin. */
    private const float SELECT_ERROR_PAUSE_SECONDS = 0.05;

    private readonly PathAnswerChild $child;

    /**
     * The open questions, keyed by path, with when each child was spawned and when it said it
     * had started, null until it has.
     *
     * @var array<string, array{process: resource, output: resource, spawnedAt: int|float, askedAt: int|float|null}>
     */
    private array $open = [];

    /** @param float $startSeconds How long a child has to start. A test passes less. */
    public function __construct(
        private readonly LoggerInterface $logger,
        ?PathAnswerChild                 $child = null,
        private readonly float           $startSeconds = SettingsRegistry::CHILD_START_SECONDS,
    ) {
        $this->child = $child ?? PathAnswerChild::posix();
    }

    #[\Override]
    public function silentPaths(array $paths, float $waitSeconds): PathSilences
    {
        // A question still open from an earlier pass has outlasted it, so an answer it gives in
        // this one is late.
        $outlasted = array_intersect_key($this->open, array_flip($paths));
        $opened = [];
        foreach (array_unique($paths) as $path) {
            if ($this->child->asks($path) && !isset($this->open[$path]) && $this->ask($path)) {
                $opened[$path] = true;
            }
        }

        $wait = (int) (max(0.0, $waitSeconds) * 1e9);
        $start = (int) (max(0.0, $this->startSeconds) * 1e9);
        $this->collect(0.0);
        while (true) {
            // Each question opened here waits for its child's start, then for `$waitSeconds`.
            $now = hrtime(true);
            $until = null;
            foreach (array_intersect_key($this->open, $opened) as $question) {
                $deadline = $question['askedAt'] === null ? $question['spawnedAt'] + $start : $question['askedAt'] + $wait;
                if ($deadline > $now) {
                    $until = $until === null ? $deadline : min($until, $deadline);
                }
            }
            if ($until === null) {
                break;
            }
            $this->collect(($until - $now) / 1e9);
        }
        $unchecked = array_intersect_key($this->endUnstarted(), array_flip($paths));

        $now = hrtime(true);
        $silent = [];
        foreach ($paths as $path) {
            $askedAt = $this->open[$path]['askedAt'] ?? null;
            if ($askedAt !== null) {
                $silent[$path] = ($now - $askedAt) / 1e9;
            }
        }

        $late = array_map(static fn(): true => true, array_diff_key($outlasted, $this->open, $unchecked));

        return new PathSilences($silent, $unchecked, $late);
    }

    #[\Override]
    public function close(): void
    {
        PathAnswerChild::end(array_values(array_map(
            static fn(array $question): array => ['process' => $question['process'], 'output' => $question['output']],
            $this->open,
        )));
        $this->open = [];
    }

    /** Opens a question about `$path`, and returns false when no child could start. */
    private function ask(string $path): bool
    {
        $child = $this->child->start([$path]);
        if ($child === null) {
            return false;
        }
        $this->open[$path] = [...$child, 'spawnedAt' => hrtime(true), 'askedAt' => null];

        return true;
    }

    /**
     * Ends the questions whose child has not started within its time to start, logs one notice
     * naming their paths, and returns those paths.
     *
     * @return array<string, true>
     */
    private function endUnstarted(): array
    {
        $limit = hrtime(true) - (int) (max(0.0, $this->startSeconds) * 1e9);
        $ending = [];
        $ended = [];
        foreach ($this->open as $path => $question) {
            if ($question['askedAt'] === null && $question['spawnedAt'] <= $limit) {
                $ending[] = ['process' => $question['process'], 'output' => $question['output']];
                $ended[(string) $path] = true;
                unset($this->open[$path]);
            }
        }
        if ($ending === []) {
            return [];
        }
        PathAnswerChild::end($ending);
        $this->logger->notice(sprintf(
            'The process that asks whether %s %s did not start within %s, so this pass did not check %s.',
            ListWords::firstAndMore(array_map('strval', array_keys($ended))),
            count($ended) === 1 ? 'answers' : 'answer',
            DurationFormatter::measuredWords($this->startSeconds),
            count($ended) === 1 ? 'it' : 'them',
        ), LogCategory::forClass(self::class));

        return $ended;
    }

    /**
     * Waits up to `$timeoutSeconds` for any open question to write, notes each child that has
     * started, and reaps each that answered.
     */
    private function collect(float $timeoutSeconds): void
    {
        if ($this->open === []) {
            return;
        }

        $read = array_map(static fn(array $question) => $question['output'], $this->open);
        $write = null;
        $except = null;
        $seconds = (int) $timeoutSeconds;
        $ready = @stream_select($read, $write, $except, $seconds, (int) (($timeoutSeconds - $seconds) * 1e6));
        if ($ready === false) {
            usleep((int) (min($timeoutSeconds, self::SELECT_ERROR_PAUSE_SECONDS) * 1e6));

            return;
        }

        foreach (array_keys($read) as $path) {
            $path = (string) $path;
            $question = $this->open[$path];
            $chunk = fread($question['output'], 64);
            if (is_string($chunk) && $chunk !== '' && $question['askedAt'] === null) {
                $question['askedAt'] = hrtime(true);
                $this->open[$path] = $question;
            }
            if ($chunk === false || str_contains($chunk, "\n") || feof($question['output'])) {
                fclose($question['output']);
                proc_close($question['process']);
                unset($this->open[$path]);
            }
        }
    }
}
