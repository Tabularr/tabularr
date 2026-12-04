<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

/**
 * Turns a dead worker's pre-boot output into a sentence the person reading the task
 * dashboard can act on.
 *
 * The output itself is a shell's or PHP's diagnostic, written for whoever wrote the
 * launcher. Pasting it into a job's status cell asks the person running a library scan to work
 * out what `sh: 1: php: not found` has to do with the scan they just started. Where the app
 * recognizes the failure it says what happened in its own terms.
 *
 * The rule is to say it plainly when the meaning is known, and to keep the raw line when it
 * is not. Every branch below is a failure whose meaning is unambiguous from the text, and
 * anything else falls through to the line that names the failure, because a confident wrong
 * summary is worse than a technical right one. When adding a branch, ask whether the pattern
 * can mean anything other than what the sentence claims. `Killed` is left out for that
 * reason: it is usually the OOM killer, but not reliably enough to say so.
 *
 * The branches read only lines that can name a failure. Stack trace frames and app log lines
 * below error level are left out, because a warning logged while the worker ran is not why it
 * stopped.
 *
 * Order matters. A memory exhaustion and a missing extension both arrive as PHP fatal
 * errors, so the specific patterns are tested before the general one.
 */
final class WorkerStartFailure
{
    /** The longest raw detail carried through. Past this it is a stack trace, not a clue. */
    private const int MAX_DETAIL_LENGTH = 220;

    /**
     * The app log line prefix, `[LEVEL] Y-m-d H:i:s.v P [script]: `, and the `[BOOT-ERROR] `
     * tag a boot error adds after it. {@see \App\Core\Logging\BootError} writes both, and its
     * fallback timestamp has no offset.
     */
    private const string LOG_PREFIX
        = '/^\[[A-Z]+\] \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?( [+-]\d{2}:\d{2})? \[[^\]]*\]: (\[BOOT-ERROR\] )?/';

    /** An app log line below error level. It reports running work rather than a failure. */
    private const string LOG_LINE_BELOW_ERROR = '/^\[(VERBOSE|DEBUG|INFO|NOTICE|WARNING)\] /i';

    /** A PHP diagnostic that precedes the error which stops the process. */
    private const string PHP_WARNING = '/^(PHP )?(Warning|Notice|Deprecated):/i';

    /**
     * Why the task's worker never started, given the tail of its bootstrap log.
     *
     * @param list<string> $lines Recent non-empty output lines, oldest first.
     */
    public static function explain(array $lines): string
    {
        if ($lines === []) {
            // Nothing was written at all. That differs from an unreadable log, and the
            // difference is not worth telling a reader: either way the worker left nothing
            // behind.
            return 'The task could not start. Its worker process stopped immediately without reporting anything.';
        }

        $reported = array_values(array_filter(
            $lines,
            static fn(string $line): bool => !WorkerBootstrapLog::isStackTraceLine($line),
        ));
        if ($reported === []) {
            // PHP prints a trace only for an uncaught throwable, so the category is certain.
            // The line that named the throwable is gone, so there is nothing to quote.
            return 'The task could not start: its worker crashed while starting up.';
        }

        $failures = array_values(array_filter(
            $reported,
            static fn(string $line): bool => preg_match(self::LOG_LINE_BELOW_ERROR, trim($line)) !== 1,
        ));
        if ($failures === []) {
            // The worker logged running work and nothing that names a failure. On POSIX every
            // worker shares the log, so the warning may not even be this worker's.
            return 'The task could not start, and its worker reported no error. Its last warning was: '
                . self::detail($reported);
        }

        $haystack = strtolower(implode("\n", $failures));
        $detail = self::detail($failures);

        // The shell or the OS refusing to run the program at all, in every spelling:
        // `sh: 1: php: not found`, bash's `command not found`, cmd's `is not recognized as
        // an internal or external command`, CreateProcess's refusal, and a binary whose own
        // shared libraries are missing. A runtime that is present but cannot execute is the
        // same problem to whoever has to fix it.
        if (preg_match('/(^|\n)\w+: (\d+: )?[^\n]*: not found/', $haystack) === 1
            || str_contains($haystack, 'command not found')
            || str_contains($haystack, 'is not recognized as an internal or external command')
            || str_contains($haystack, 'createprocess failed')
            || str_contains($haystack, 'error while loading shared libraries')
        ) {
            return 'This installation cannot run background tasks: the PHP runtime they need is missing or '
                . 'cannot be run. Reinstalling Tabularr restores it.';
        }

        if (str_contains($haystack, 'permission denied')) {
            return 'This installation cannot run background tasks: Tabularr is not allowed to start a worker '
                . 'process. Check the permissions on the installation directory.';
        }

        if (str_contains($haystack, 'allowed memory size')
            || str_contains($haystack, 'out of memory')
            || str_contains($haystack, 'cannot allocate memory')
        ) {
            return 'The task could not start: the machine ran out of memory.';
        }

        // A bundled runtime with no PHPRC: the extensions are on disk but the child reads a
        // different php.ini than the server did, so the first call into a missing extension
        // is a fatal. The line names the extension, so it rides along.
        if (str_contains($haystack, 'unable to load dynamic library')
            || preg_match('/call to undefined function/', $haystack) === 1
        ) {
            return 'This installation cannot run background tasks: its PHP runtime is missing an extension '
                . 'they need.' . self::withDetail($detail);
        }

        if (str_contains($haystack, 'fatal error')
            || str_contains($haystack, 'parse error')
            || str_contains($haystack, 'uncaught ')
            || str_contains($haystack, '[boot-error]')
        ) {
            // The category is certain and the cause is only in the text, so the text stays.
            return 'The task could not start: its worker crashed while starting up.' . self::withDetail($detail);
        }

        // Not recognized, so it says so and hands over what there is, rather than dressing
        // an unknown failure in a plain sentence that might be wrong.
        return 'The task could not start. Its worker reported: ' . $detail;
    }

    /**
     * The most recent line that names the error, without its log prefix. A PHP warning that
     * only precedes the error is passed over, and it is chosen only when nothing else was
     * written.
     *
     * @param non-empty-list<string> $lines Lines that are not stack trace frames.
     */
    private static function detail(array $lines): string
    {
        $chosen = $lines[count($lines) - 1];
        foreach (array_reverse($lines) as $line) {
            if (preg_match(self::PHP_WARNING, trim($line)) !== 1) {
                $chosen = $line;
                break;
            }
        }
        $chosen = (string) preg_replace(self::LOG_PREFIX, '', trim($chosen));

        return mb_strimwidth($chosen, 0, self::MAX_DETAIL_LENGTH, '…');
    }

    private static function withDetail(string $detail): string
    {
        return $detail === '' ? '' : ' Details: ' . $detail;
    }
}
