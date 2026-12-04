<?php

declare(strict_types=1);

namespace App\Core\Health;

/**
 * One thing that is wrong with this installation, phrased for the person who has to fix it.
 *
 * {@see self::$message} carries the value of the object. A task failing with
 * `return code: 127` states that mediainfo is missing in a form nobody can act on, and a
 * health issue is the same fact written as an instruction: what is wrong, what stops
 * working, and where to go.
 *
 * {@see self::$key} is a stable slug such as `tool.ffmpeg` or `schema.migration_failed`
 * rather than a generated id. A view uses it as an anchor and a test asserts on it, so it
 * does not change when the wording does.
 */
final readonly class HealthIssue
{
    /**
     * @param string $key         A stable slug such as `tool.ffmpeg` or `boot.errors`.
     * @param string $title       A short noun phrase naming the fault.
     * @param string $message     What breaks and how to fix it, in one or two sentences.
     * @param string $actionUrl    Where the fix is made, a path in Tabularr or the address of a page on
     *                             another site. Empty when there is nowhere to send them.
     * @param string $actionLabel  Link text for $actionUrl. Ignored when $actionUrl is empty.
     * @param bool   $dismissable  When true, {@see SystemHealthService} hides this issue
     *                             once the stored fingerprint for $key matches $fingerprint.
     *                             A sticky issue, the default, stays until the condition is gone.
     * @param string $fingerprint  The occurrence cursor the aggregator compares to the ledger.
     *                             Ignored when $dismissable is false.
     * @param list<string> $commands Shell commands the fix runs, one per line, which Settings,
     *                             Status shows under the message for copying.
     * @param HealthAction|null $button What the user can do about it there, or null.
     */
    public function __construct(
        public string         $key,
        public HealthSeverity $severity,
        public string         $title,
        public string         $message,
        public string         $actionUrl = '',
        public string         $actionLabel = '',
        public bool           $dismissable = false,
        public string         $fingerprint = '',
        public array          $commands = [],
        public ?HealthAction  $button = null,
    ) {}

    /** Whether this issue points somewhere the user can go. */
    public function hasAction(): bool
    {
        return $this->actionUrl !== '' && $this->actionLabel !== '';
    }

    /**
     * The site an action on another site opens, such as the website's host for a release's notes, or
     * `''` for an action inside Tabularr. The list opens such an action in a new tab and says so.
     */
    public function externalHost(): string
    {
        if (preg_match('#^https?://#i', $this->actionUrl) !== 1) {
            return '';
        }

        return (string) preg_replace('/^www\./i', '', (string) parse_url($this->actionUrl, PHP_URL_HOST));
    }
}
