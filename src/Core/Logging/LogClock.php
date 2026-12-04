<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\Automatic\HostTimezone;
use App\Config\Config;
use App\Config\SettingsRegistry;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The display clock for log timestamps, resolving the current time in the configured
 * `general.timezone` under locked decision 10.
 *
 * It is separate from DbClock, which is the canonical naive-UTC authority for datetime
 * columns.
 *
 * The zone is memoized under the setting string, so a timezone change in Settings takes
 * effect on the next log line without a worker restart. An unknown or blank zone, and an
 * explicit "Automatic", fall back to the host machine's own zone rather than to php.ini's
 * `date.timezone`. It never throws.
 */
final class LogClock
{
    /** Millisecond precision with an explicit numeric offset, under locked decision 10. */
    private const string FORMAT = 'Y-m-d H:i:s.v P';

    /**
     * The level bracket and the timestamp {@see FORMAT} renders at the start of every log
     * line. The fraction and the offset are optional, because {@see BootError}'s fallback
     * writes neither.
     */
    private const string LINE_PREFIX_PATTERN = '/^\[[A-Z]+\] (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.\d{1,6})?( [+-]\d{2}:\d{2})?/';

    /** @var array<string, DateTimeZone> */
    private array $zoneMemo = [];

    /** The raw setting string the current {@see $resolvedZone} was resolved from. */
    private ?string $resolvedFrom = null;
    private ?DateTimeZone $resolvedZone = null;

    public function __construct(
        private readonly Config $config,
        private readonly HostTimezone $hostTimezone = new HostTimezone(),
    ) {}

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->resolveZone());
    }

    /** The current time as a log-ready display string, in the configured zone with its offset. */
    public function nowFormatted(): string
    {
        return $this->now()->format(self::FORMAT);
    }

    /**
     * The Unix time a log line was written, read from its prefix, or null when the line
     * does not start the way this app's log lines do.
     *
     * A line without an offset is read in the process default zone. Rotation by age is the
     * only reader, and it works in whole days.
     */
    public static function lineTime(string $line): ?int
    {
        if (preg_match(self::LINE_PREFIX_PATTERN, $line, $match) !== 1) {
            return null;
        }

        $offset = $match[2] ?? '';
        $parsed = DateTimeImmutable::createFromFormat(
            $offset === '' ? '!Y-m-d H:i:s' : '!Y-m-d H:i:s P',
            $match[1] . $offset,
        );

        return $parsed === false ? null : $parsed->getTimestamp();
    }

    /**
     * The {@see lineTime()} of the first line in the log at `$path`, from a read of its
     * first bytes. Null when the file cannot be read or does not start with a line this app
     * writes, such as a log a person or another program put there.
     */
    public static function firstLineTime(string $path): ?int
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $prefix = @fread($handle, 64);
        fclose($handle);

        return is_string($prefix) ? self::lineTime($prefix) : null;
    }

    private function resolveZone(): DateTimeZone
    {
        // Not settingString('general.timezone'). This reads the key with an empty-string
        // sentinel rather than the registry default 'UTC'. An unset or invalid timezone
        // means the box's own timezone for a log timestamp, which is never UTC by default,
        // whereas DateFormatterFactory falls back to the registry 'UTC' for display. It is
        // exempted from SettingReadMustUseRegistryDefaultRule.
        $raw = trim($this->config->getStringSetting('general.timezone', ''));

        // The hot path. The setting is unchanged since the last line, so the validation is
        // skipped, and DateTimeZone::listIdentifiers() builds a 440-entry array per call. A
        // runtime setting change re-resolves on the next line, because the raw string no
        // longer matches.
        if ($raw === $this->resolvedFrom && $this->resolvedZone !== null) {
            return $this->resolvedZone;
        }

        // "Automatic", and an absent setting, both mean the host's own zone.
        //
        // Empty lands here rather than in the fallback below, or this clock and the display
        // formatter disagree on an install that never opened the dropdown. Nothing seeds an
        // app_settings row for this key, so `getStringSetting(..., '')` returns '' here
        // while `settingString()` returns the registry default "auto" in
        // DateFormatterFactory, and screens would show local time while log lines showed
        // UTC for one setting.
        //
        // HostTimezone asks the OS. date_default_timezone_get() reports php.ini's
        // `date.timezone`, which is UTC on a default install wherever the machine is.
        if ($raw === '' || SettingsRegistry::isAutoValue('general.timezone', $raw)) {
            $zone = $this->zoneMemo[$auto = $this->hostTimezone->identifier()] ??= new DateTimeZone($auto);
            $this->resolvedFrom = $raw;
            $this->resolvedZone = $zone;

            return $zone;
        }

        $name = $raw;
        if (!in_array($name, DateTimeZone::listIdentifiers(), true)) {
            // An unrecognized hand-edited zone falls back where a blank one does, to the
            // host's own zone, rather than to date_default_timezone_get(), which reports
            // php.ini's `date.timezone` and is `UTC` on a default install wherever the
            // machine is. Sending it there would put log lines in UTC and the screen in
            // local time over a mistyped zone. HostTimezone::identifier() is validated, so
            // the construction cannot throw.
            $name = $this->hostTimezone->identifier();
        }

        $zone = $this->zoneMemo[$name] ??= new DateTimeZone($name);
        $this->resolvedFrom = $raw;
        $this->resolvedZone = $zone;

        return $zone;
    }
}
