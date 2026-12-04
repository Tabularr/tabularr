<?php

declare(strict_types=1);

namespace App\Config\Automatic;

use DateTimeZone;
use IntlTimeZone;

/**
 * The IANA timezone identifier of the machine this process runs on, which is the value
 * behind Automatic for `general.timezone`.
 *
 * `date_default_timezone_get()` is not the answer, and reaching for it is the trap this
 * class exists to avoid. It returns php.ini's `date.timezone`, which PHP defaults to `UTC`
 * when unset, so on a machine whose clock reads Manila it reports `UTC` with no warning.
 * Automatic resolved that way would be a no-op wearing the label of a feature, agreeing
 * with a hardcoded `UTC` default on every install that never configured php.ini, which is
 * nearly all of them. Verified on a Windows host, where `date.timezone` is `UTC` while ICU
 * reports `America/Los_Angeles`.
 *
 * The operating system is therefore asked directly, cheapest and most authoritative first.
 *
 * ICU leads. `ext-intl` is a hard requirement of this app, with a build-time gate in
 * `deploy/check-runtime-extensions.php`. `IntlTimeZone::createDefault()` reads the
 * platform's own setting, and it leads because it carries the CLDR map from a Windows zone
 * name to an IANA one, so it answers `Asia/Singapore` on a machine whose registry says
 * "Singapore Standard Time". Hand-maintaining that map would be about 450 rows of someone
 * else's data going stale in this repository.
 *
 * `/etc/timezone` comes next, then the `/etc/localtime` symlink. Those are the Debian and
 * glibc convention and the container case. They are kept as a fallback rather than dropped,
 * because a stripped image can carry ICU without tzdata's default being resolvable.
 *
 * php.ini comes last, and only because something must be returned.
 *
 * Every candidate is validated against {@see DateTimeZone::listIdentifiers()} before it is
 * accepted, so a junk `/etc/timezone`, an ICU build answering `Etc/Unknown`, or a
 * hand-edited ini cannot put an unusable zone into a date format. An older name of a listed
 * zone, such as `Asia/Calcutta` or `Etc/UTC`, is accepted as that zone's listed name, which
 * {@see listedName()} looks up. ICU answers older names on Windows and on Debian, and the
 * date formatters and the settings page accept only listed ones.
 *
 * This never calls `date_default_timezone_set()`. The process default stays whatever
 * php.ini says, because `DbClock` writes naive UTC into datetime columns and moving the
 * process default would re-interpret every one of them without a word. The resolved zone is
 * passed explicitly to the two display clocks and nowhere else.
 *
 * It is stateless apart from the memo, so it is safe on a long-lived FrankenPHP worker,
 * where the host's timezone cannot change without a restart anyway.
 *
 * It is deliberately not `final`, unlike its neighbors. This is the operating-system
 * boundary, and its first and best source, ICU, reads the platform directly with nothing to
 * point at a fixture. Overriding {@see identifier()} in a test double is the only way to
 * state that the host is in a given zone, so the class stays open for that.
 */
class HostTimezone
{
    /** Resolved once per process, because the host's zone does not change under a worker. */
    private ?string $memo = null;

    /**
     * The host's IANA timezone id, always a valid one.
     *
     * @param string $fallback returned only when every source fails validation. UTC is the
     *                         correct last resort, because it is the one zone that is never
     *                         wrong about the instant and only about the reader's locality.
     */
    public function identifier(string $fallback = 'UTC'): string
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        foreach ([$this->fromIcu(), $this->fromEtcTimezone(), $this->fromLocaltimeLink(), $this->fromIni()] as $candidate) {
            $listed = $candidate === null ? null : self::listedName($candidate);
            if ($listed !== null) {
                return $this->memo = $listed;
            }
        }

        return $this->memo = $fallback;
    }

    /**
     * ICU's view of the platform default. The class is guarded rather than assumed present.
     * The extension is required, and a runtime that lost it degrades to the /etc probes
     * rather than fataling inside a date format.
     */
    private function fromIcu(): ?string
    {
        if (!class_exists(IntlTimeZone::class)) {
            return null;
        }

        $id = IntlTimeZone::createDefault()->getID();

        // ICU answers "Etc/Unknown" when it cannot map the platform zone, which is a real
        // answer meaning no answer. It is a listIdentifiers() member on some builds, so it
        // has to be rejected by name rather than left to validation.
        return ($id === '' || $id === 'Etc/Unknown') ? null : $id;
    }

    /** Debian and Ubuntu write the bare identifier here, on one line. */
    private function fromEtcTimezone(): ?string
    {
        $contents = @file_get_contents('/etc/timezone');
        if (!is_string($contents)) {
            return null;
        }

        $id = trim($contents);

        return $id === '' ? null : $id;
    }

    /**
     * `/etc/localtime` is a symlink into the zoneinfo tree on a systemd machine, and the
     * identifier is the part after the database root. `readlink` is not enough on its own,
     * because the link is often relative, such as `../usr/share/zoneinfo/Asia/Manila`, so
     * the path is resolved first and then cut at the well-known directory name.
     */
    private function fromLocaltimeLink(): ?string
    {
        if (!is_link('/etc/localtime')) {
            return null;
        }

        // realpath() is false on failure and a non-empty path on success, so is_string() is
        // the whole check.
        $target = @realpath('/etc/localtime');
        if (!is_string($target)) {
            return null;
        }

        $marker = '/zoneinfo/';
        $at = strpos($target, $marker);

        return $at === false ? null : substr($target, $at + strlen($marker));
    }

    /**
     * php.ini's `date.timezone`. It is deliberately last, because it is a statement about
     * PHP's configuration rather than about the machine, and it is `UTC` by default, which
     * is the wrong answer to return without qualification.
     */
    private function fromIni(): ?string
    {
        $id = trim((string) ini_get('date.timezone'));

        return $id === '' ? null : $id;
    }

    /**
     * The identifier as {@see DateTimeZone::listIdentifiers()} names its zone, or null when no
     * listed zone matches. A listed identifier is itself. An older name, such as
     * `Asia/Calcutta`, takes the first listed name ICU holds equivalent, `Asia/Kolkata`.
     */
    public static function listedName(string $identifier): ?string
    {
        $listed = DateTimeZone::listIdentifiers();
        if (in_array($identifier, $listed, true)) {
            return $identifier;
        }
        if (!class_exists(IntlTimeZone::class)) {
            return null;
        }

        $count = IntlTimeZone::countEquivalentIDs($identifier);
        for ($index = 0; $index < $count; $index++) {
            $equivalent = IntlTimeZone::getEquivalentID($identifier, $index);
            if (is_string($equivalent) && in_array($equivalent, $listed, true)) {
                return $equivalent;
            }
        }

        return null;
    }
}
