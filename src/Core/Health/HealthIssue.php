<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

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
    /** What {@see notChecked()} appends to the key of the check's fault row. */
    public const string NOT_CHECKED = '.not_checked';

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
     * @param string       $helpTitle  The title of the row's help, a noun phrase in title case.
     * @param list<string> $help       What a person may ask about the issue, such as what fails
     *                             until it clears, one sentence per line, which Settings, Status
     *                             opens from a help icon after the message, so the message holds
     *                             only the fault. Empty for none.
     * @param HealthIssueParts|null $parts The things the issue names where each has an alert of its
     *                             own, or null for an issue that is one fault.
     * @param bool   $newestNumber Whether $fingerprint is the number of the newest thing the issue
     *                             counts, so a lower one says that something left the count and
     *                             nothing new joined it, which is no reason for another alert.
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
        public string         $helpTitle = '',
        public array          $help = [],
        public ?HealthIssueParts $parts = null,
        public bool           $newestNumber = false,
    ) {}

    /**
     * The muted row of a check that could not read what it looks at, so Settings, Status never
     * says that no problem was detected when the check did not answer.
     *
     * The row says what Tabularr could not read and which fault it therefore cannot rule out,
     * and it links to the Events page, because the failed read was logged and every warning or
     * error log line is an Events row. Its key is the check's own key with `.not_checked`
     * appended, so it never takes the place of the fault's row. It is sticky, because it goes
     * away by itself once the read works again.
     *
     * @param string $key      The key of the check's fault row, such as `connections.unavailable`.
     * @param string $title    What could not be checked, as a sentence-case noun phrase.
     * @param string $source   What Tabularr could not read, as it reads after "could not read".
     * @param string $question What it cannot rule out, as it reads after "does not know whether".
     */
    public static function notChecked(string $key, string $title, string $source, string $question): self
    {
        return new self(
            key        : $key . self::NOT_CHECKED,
            severity   : HealthSeverity::NotChecked,
            title      : $title,
            message    : 'Tabularr could not read ' . $source . ', so it does not know whether ' . $question . '.'
                . ' The ' . NameMark::of(SettingsPath::Events->value) . ' page shows why the read failed.',
            actionUrl  : '/settings/events',
            actionLabel: 'Open Events',
        );
    }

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
