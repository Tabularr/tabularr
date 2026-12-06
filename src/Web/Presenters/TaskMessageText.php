<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Logging\LogText;
use App\Core\Utils\Cast;

/**
 * A task's own words, with the machinery's name taken off the front.
 *
 * Every message in this app is born as a `Result` message, and a Result message carries
 * the component that produced it, as `[LibraryScanner] Nothing to scan …`, because that
 * prefix is what makes a log greppable. It travels unchanged into a job's `error_message`,
 * and from there onto the task dashboard, where a user who has just pressed Scan Libraries
 * is shown:
 *
 *     [LibraryScanSystemTask] [LibraryScanner] Nothing to scan, none of these paths …
 *
 * The sentence after the brackets was written for that reader, and the brackets were not.
 *
 * The prefix is stripped at the display boundary and never at the source. It is needed
 * everywhere else: the logger reads it, `docs/RESULT_FLOW.md` requires it, and a stored
 * message without it makes the log line it came from unfindable. The job row keeps the
 * full text and only the rendering loses the prefix.
 *
 * The dashboard's log-line cleaner trims these prefixes, and the error message reaches the
 * same treatment by coming through here rather than through a closure in one view.
 */
final class TaskMessageText
{
    /**
     * Leading log-level tags, log timestamps and component names, however many are stacked up.
     *
     * Two tags are normal, being the task wrapping the collaborator it delegated to, and three
     * happen. It is anchored to the start, so a `[Season 1]` inside a sentence, such as a
     * bracket in a path, is never touched.
     */
    private const string LEADING_TAGS
        = '/^\s*((\[[^\]]*\]|' . self::TIMESTAMP . '):?\s*)+/i';

    /**
     * A whole app log line prefix anywhere in the text, `[LEVEL] Y-m-d H:i:s.v P [script]: `,
     * with the `[BOOT-ERROR] ` tag a boot error adds. A worker's quoted output carries it in
     * the middle of the message, and no sentence a person wrote has this shape.
     */
    private const string LOG_LINE_PREFIX
        = '/\[(VERBOSE|DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL)\] ' . self::TIMESTAMP
        . ' \[[^\]]*\]:\s*(\[BOOT-ERROR\]\s*)?/i';

    /** A log timestamp, `2026-10-16 19:40:50.059 +00:00`, with optional fraction and offset. */
    private const string TIMESTAMP = '\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d+)?( ?([+-]\d{2}:?\d{2}|Z))?';

    private function __construct() {}

    /** One task message as a person should read it. */
    public static function forDisplay(?string $message): string
    {
        if ($message === null || $message === '') {
            return '';
        }

        // A run stored before its sentence was made safe can still hold a direction override
        // from a name, which would turn the words after the name backwards.
        $message = Cast::toString(preg_replace(self::LOG_LINE_PREFIX, '', LogText::directionSafe($message)));

        return trim(Cast::toString(preg_replace(self::LEADING_TAGS, '', $message)));
    }
}
