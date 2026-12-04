<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;

/**
 * Asks about paths from a child process, which waits in the kernel for a silent path while
 * this process keeps its own clock.
 *
 * One child asks every path in turn and prints one line as each answers, so the line count is
 * the number of paths that answered and the next path is the one being waited on.
 * {@see PathAnswerChild} says what the child runs on each platform. A spawn and four answers
 * over NFS took a median 0.86 ms from the packaged runtime on Debian 13 on 2026-10-11.
 *
 * The open the POSIX child does is what makes the answer the server's. NFS answers a stat from
 * its attribute cache for up to a minute after the last one, and an open revalidates with the
 * server. A stat alone answered at once on 2026-10-11 with the share cut. A path that is not a
 * directory is not opened, because opening a named pipe waits for a writer.
 *
 * The first path's patience starts once the child says it has started, so a slow start is not
 * blamed on that path. The child has the caller's `$startSeconds` to start, and one that has not
 * started by then is ended, and every path comes back unchecked rather than answered. Measured
 * on Windows on 2026-11-12 with three busy processes per core: a healthy share read as silent in
 * 39 of 96 asks while the patience counted from the spawn.
 *
 * When the caller stops asking, the child is ended and reaped through
 * {@see PathAnswerChild::end()}, so a process that gives up at its boot keeps no zombie.
 *
 * A child that cannot start, or ends before answering every path, leaves the rest to the
 * caller's own calls. That is what the caller did before this probe existed, so a machine
 * without the child loses the guard and nothing else.
 */
final class ChildProcessPathAnswerProbe implements PathAnswerProbe
{
    /** The POSIX child's loop, kept here for the callers and tests that name it. */
    public const string SCRIPT = PathAnswerChild::POSIX_SCRIPT;

    /** The longest one wait for output lasts, so a failing `stream_select()` cannot spin. */
    private const float SELECT_ERROR_PAUSE_SECONDS = 0.05;

    private readonly PathAnswerChild $child;

    public function __construct(?PathAnswerChild $child = null)
    {
        $this->child = $child ?? PathAnswerChild::posix();
    }

    #[\Override]
    public function await(
        array    $paths,
        float    $patienceSeconds,
        \Closure $onSilence,
        float    $startSeconds = SettingsRegistry::CHILD_START_SECONDS,
    ): PathAnswers {
        $paths = array_values(array_filter($paths, $this->child->asks(...)));
        if ($paths === []) {
            return PathAnswers::answered();
        }

        $child = $this->child->start($paths);
        if ($child === null) {
            return PathAnswers::answered();
        }
        $output = $child['output'];

        $answered = 0;
        $started = false;
        $spawnedAt = hrtime(true);
        $lastAnswerAt = $spawnedAt;
        $nextSilence = $patienceSeconds;
        while ($answered < count($paths)) {
            if (!$started) {
                $waited = (hrtime(true) - $spawnedAt) / 1e9;
                if ($waited >= $startSeconds) {
                    PathAnswerChild::end([$child]);

                    return PathAnswers::notStarted($paths);
                }
                $wait = $startSeconds - $waited;
            } else {
                $silent = (hrtime(true) - $lastAnswerAt) / 1e9;
                if ($silent >= $nextSilence) {
                    if (!$onSilence($paths[$answered], $silent)) {
                        PathAnswerChild::end([$child]);

                        return PathAnswers::silent(array_slice($paths, $answered));
                    }
                    $nextSilence += $patienceSeconds;
                    continue;
                }
                $wait = $nextSilence - $silent;
            }

            $read = [$output];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, (int) $wait, (int) (($wait - (int) $wait) * 1e6));
            if ($ready === false) {
                usleep((int) (min($wait, self::SELECT_ERROR_PAUSE_SECONDS) * 1e6));
                continue;
            }
            if ($ready === 0) {
                continue;
            }

            $chunk = fread($output, 8192);
            if ($chunk === false || ($chunk === '' && feof($output))) {
                break;
            }
            if (!$started && $chunk !== '') {
                // The child has started, so the first path's patience starts now.
                $started = true;
                $lastAnswerAt = hrtime(true);
            }
            $lines = substr_count($chunk, "\n");
            if ($lines > 0) {
                $answered += $lines;
                $lastAnswerAt = hrtime(true);
                $nextSilence = $patienceSeconds;
            }
        }

        fclose($output);
        proc_close($child['process']);

        return PathAnswers::answered();
    }
}
