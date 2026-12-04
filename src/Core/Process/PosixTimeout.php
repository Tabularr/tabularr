<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;

/**
 * The shell words that run a POSIX command under a kill deadline, and the one judge of whether
 * a status means the deadline ended it.
 *
 * Linux runs GNU `timeout -k`, which every Linux route ships. At the deadline it sends TERM to
 * the command's process group and exits 124, and when the command outlives
 * {@see SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS} it sends KILL to the group, itself
 * included, which reads 137. macOS 15 has no `timeout`, so every Mac runs one `perl` watchdog
 * that does the same and exits 124 either way. It leaves its parent's group as GNU `timeout`
 * does, so a nested watchdog outlives an outer one's kill, kills what is left of the group once
 * the command exits, forwards HUP, INT and TERM, and exits 127 for a missing command and 126
 * for one that cannot run. Measured on macOS 15.6.1 and 27.2.1 and on Linux.
 *
 * A status alone does not prove a deadline. The OOM killer, a `kill -9` and a tool that exits
 * 124 on its own all read as one, so a verdict also needs the run to have lasted the deadline.
 */
final class PosixTimeout
{
    /** The status a deadline reports when TERM ended the command, which the Windows scripts mirror. */
    public const int TIMED_OUT_EXIT_CODE = 124;

    /**
     * GNU `timeout`'s status when the grace ran out and its KILL ended it too, as a shell that
     * waited for it reports it. A tool killed by another hand reads the same, because GNU
     * `timeout` raises the tool's signal on itself, so only the time taken tells them apart.
     */
    public const int KILLED_AFTER_GRACE_EXIT_CODE = 137;

    /**
     * The same KILL as PHP's `exec()` reports it when no shell waited. Bash, the `/bin/sh` of
     * Fedora, Rocky and Arch, hands its process to a lone command, and `exec()` gives the
     * signal's number for a process a signal ended. Measured on the lab guests, where Debian's
     * dash reads 137.
     */
    public const int KILLED_AFTER_GRACE_SIGNAL = 9;

    /**
     * The watchdog, with no single quote in it, so one pair of shell quotes holds it on every
     * host. `escapeshellarg()` would quote it for the machine building the command instead.
     */
    private const string MAC_WATCHDOG = 'setpgrp; my $t = shift; my $p = fork; exit 125 unless defined $p;'
        . ' if ($p == 0) { setpgrp; exec { $ARGV[0] } @ARGV; exit($!{ENOENT} ? 127 : 126) }'
        . ' setpgrp $p, $p; my $hit = 0;'
        . ' $SIG{$_} = sub { kill $_[0], -$p } for qw(HUP INT TERM);'
        . ' $SIG{ALRM} = sub { kill $hit++ ? "KILL" : "TERM", -$p; alarm ' . SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS . ' };'
        . ' alarm $t; waitpid $p, 0; my $s = $?;'
        . ' if ($hit) { kill "KILL", -$p; exit 124 }'
        . ' exit($s & 127 ? 128 + ($s & 127) : $s >> 8);';

    /** The words before the command, ending in a space, for a deadline of `$seconds`. */
    public static function prefix(HostPlatform $platform, int $seconds): string
    {
        if ($platform === HostPlatform::MacOs) {
            return "/usr/bin/perl -e '" . self::MAC_WATCHDOG . "' " . $seconds . ' ';
        }

        return 'timeout -k ' . SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS . ' ' . $seconds . ' ';
    }

    /**
     * Whether a command's deadline ended it, by TERM or by KILL after the grace. It takes a
     * deadline's status that came once the deadline had passed, so a forced kill is a timeout
     * and never a failure, and a kill or a status that came sooner is never a timeout. Every
     * caller asks here.
     */
    public static function timedOut(HostPlatform $platform, int $exitCode, float $seconds, int $deadlineSeconds): bool
    {
        return self::deadlineStatus($platform, $exitCode) && $seconds >= $deadlineSeconds;
    }

    /**
     * Whether a deadline's status came before the deadline, so something else ended the command.
     * That is the OOM killer or a `kill -9` from another process. Measured on the lab guests,
     * mediainfo, ffprobe and ffmpeg never exit 9, 124 or 137 on their own.
     */
    public static function killedEarly(HostPlatform $platform, int $exitCode, float $seconds, int $deadlineSeconds): bool
    {
        return self::deadlineStatus($platform, $exitCode) && $seconds < $deadlineSeconds;
    }

    /**
     * Shell words that run `$command` under a deadline of `$seconds` and then `$onTimeout` when
     * the deadline ended it, judged as {@see timedOut()} judges. Whole seconds from `date +%s`
     * suffice, because a run that lasted `$seconds` or more crosses at least that many of its
     * ticks. A shell reports a signal as 128 plus its number, so 9 never reaches it.
     */
    public static function shellOnTimeout(HostPlatform $platform, int $seconds, string $command, string $onTimeout): string
    {
        $statuses = self::runsGnuTimeout($platform)
            ? self::TIMED_OUT_EXIT_CODE . '|' . self::KILLED_AFTER_GRACE_EXIT_CODE
            : (string) self::TIMED_OUT_EXIT_CODE;

        return 'started=$(date +%s); ' . self::prefix($platform, $seconds) . $command
            . '; case $? in ' . $statuses . ') [ $(($(date +%s) - $started)) -ge ' . $seconds . ' ] && '
            . $onTimeout . ';; esac';
    }

    /** Whether a status is one a deadline reports on this host, which alone proves nothing. */
    private static function deadlineStatus(HostPlatform $platform, int $exitCode): bool
    {
        if ($exitCode === self::TIMED_OUT_EXIT_CODE) {
            return true;
        }

        return self::runsGnuTimeout($platform)
            && ($exitCode === self::KILLED_AFTER_GRACE_EXIT_CODE || $exitCode === self::KILLED_AFTER_GRACE_SIGNAL);
    }

    /** Whether {@see prefix()} gives this host GNU `timeout` rather than the Mac watchdog. */
    private static function runsGnuTimeout(HostPlatform $platform): bool
    {
        return $platform !== HostPlatform::MacOs && $platform !== HostPlatform::Windows;
    }
}
