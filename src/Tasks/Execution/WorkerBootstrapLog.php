<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\AppDataRoot;
use App\Core\Platform\HostPlatform;

/**
 * Where a task worker's bootstrap output goes, and how to read it back.
 *
 * A worker subprocess writes into the app's log only once it has booted far enough to have
 * a logger. Everything before that lands on the child's stdout and stderr: the shell's
 * refusal to find the interpreter, a fatal at include time, a missing extension. This is
 * the file those are redirected into, and the only record of a worker that died before it
 * could say anything. On the Debian VM, `sh: 1: php: not found` sat in this file while the
 * dashboard showed the job at `starting` with nothing to explain it.
 *
 * Writer and reader share this class. {@see TaskWorkerLauncher} names the file when it
 * spawns, and {@see \App\Tasks\Jobs\TaskJobLifecycleRepository} reads it when it reaps
 * the job the spawn was for. Two components answering where the bootstrap log is from their
 * own evidence would disagree the first time either path moved, and the disagreement would
 * surface as the reaped job losing its reason.
 */
final class WorkerBootstrapLog
{
    /**
     * The most bytes read back from the tail. A bootstrap failure is a line or two, and a
     * fatal's stack trace after it runs to about 6 KB, which this must reach past.
     */
    private const int TAIL_BYTES = 16384;

    /** The most lines handed back: enough to recognize a fatal, not enough to be a dump. */
    private const int MAX_LINES = 6;

    /**
     * The file a worker for `$jobId` writes its pre-boot output to.
     *
     * It is per job on Windows, because {@see \App\Core\Process\DetachedProcess} opens the
     * file as a descriptor the child owns, and one shared file would have every concurrent
     * worker holding the same handle. POSIX appends to one file, which is what the `>>` in
     * the launcher's shell command does.
     */
    public static function path(int $jobId): string
    {
        if (HostPlatform::current()->isWindows()) {
            return self::windowsDirectory() . DIRECTORY_SEPARATOR . 'worker-' . $jobId . '.log';
        }

        return AppDataRoot::runtimeDir() . '/' . AppDataRoot::WORKER_BOOTSTRAP_LOG;
    }

    /** The directory {@see path()} needs on Windows. The caller creates it. */
    public static function windowsDirectory(): string
    {
        return AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . AppDataRoot::TASK_WORKER_LOGS_FOLDER;
    }

    /**
     * The last few non-empty lines of `$jobId`'s bootstrap log, oldest first.
     *
     * It returns more than one line because recognizing the failure needs them: a PHP fatal
     * writes its message and its trace across several, and the line naming the cause is not
     * always the last. {@see WorkerStartFailure} reads them.
     *
     * It is best-effort. On POSIX the file is shared by every worker, so a busy queue can
     * leave the tail belonging to a different job.
     *
     * @return list<string>
     */
    public static function lastLines(int $jobId): array
    {
        $path = self::path($jobId);
        if (!@is_file($path)) {
            return [];
        }

        $size = @filesize($path);
        if ($size === false || $size < 1) {
            return [];
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        $offset = max(0, $size - self::TAIL_BYTES);
        if ($offset > 0) {
            fseek($handle, $offset);
        }
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        // Split on \R rather than "\n": a Windows child's output is CRLF, and a stray \r
        // left on the end would reach the UI as a control character. \R is safe here in a
        // way it is not for source text, because this is process output rather than text
        // that can hold a character whose UTF-8 tail byte \R treats as a line break.
        $lines = [];
        foreach (preg_split('/\R/', $tail) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !self::isStackTraceLine($line)) {
                $lines[] = $line;
            }
        }

        return array_slice($lines, -self::MAX_LINES);
    }

    /**
     * Whether a line belongs to a PHP stack trace rather than stating an error: a frame
     * such as `#3 /app/x.php(12): f()`, the closing `#42 {main}`, the `Stack trace:` header
     * or the `thrown in` footer. Without this the last six lines of a fatal are its frames.
     */
    public static function isStackTraceLine(string $line): bool
    {
        return preg_match('/^(#\d+ |Stack trace:$|thrown in )/', trim($line)) === 1;
    }
}
