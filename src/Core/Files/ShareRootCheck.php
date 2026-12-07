<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Whether the share a disk question went to is answering, so `bin/disk-answer.php` never passes
 * on a failure that only says its share went silent.
 *
 * A share can fail calls at once while it does not answer: the Windows SMB client does after
 * its first timeout, and a Mac share that unmounted leaves no folder. Each failure then reads as
 * a file that is not there, so the child asks this after a false answer and passes the answer
 * on only once the share's root opens, or once its SMB server refuses a connection outright.
 * Until then the child answers nothing, and the request's patience reads the share as not
 * answering.
 *
 * It depends on nothing, because the child loads no autoloader.
 */
final class ShareRootCheck
{
    /** How long an SMB server has to accept a connection on port 445, in seconds. */
    public const float CONNECT_SECONDS = 1.0;

    /** How long the child waits for its share before it stops, in seconds. */
    public const float GIVE_UP_SECONDS = 60.0;

    /** The pause between two asks of a share that does not answer, in microseconds. */
    private const int PAUSE_MICROSECONDS = 250_000;

    /** WSAETIMEDOUT, the error a connection to a silent server ends with on Windows. */
    private const int WINDOWS_CONNECT_TIMED_OUT = 10060;

    /** ETIMEDOUT on Linux, the error a connection to a silent server ends with there. */
    private const int POSIX_CONNECT_TIMED_OUT = 110;

    private function __construct() {}

    /**
     * Whether the share at `$root` answers now: true when its root opens, false when its SMB
     * server refuses a connection, and null while it is silent or not mounted.
     *
     * @param string $root The root as {@see UnreachableRootGuard::rootOf()} names it.
     */
    public static function state(string $root, bool $windows): ?bool
    {
        $handle = @opendir(self::folder($root, $windows));
        if ($handle !== false) {
            closedir($handle);

            return true;
        }
        $host = $windows ? self::host($root) : '';
        if ($host === '') {
            return null;
        }
        $code = 0;
        $message = '';
        $connection = @fsockopen($host, 445, $code, $message, self::CONNECT_SECONDS);
        if ($connection !== false) {
            // The server is up and the share does not open yet. The SMB client fails opens for
            // a while after a server comes back, so this is not an answer either.
            fclose($connection);

            return null;
        }

        return $code === self::WINDOWS_CONNECT_TIMED_OUT ? null : false;
    }

    /**
     * Whether the SMB server of the `//server/share` path `$path` gives no answer on port 445
     * within {@see CONNECT_SECONDS}, so a call that failed at once failed because the server is
     * silent. A refusal, a name that does not resolve and a connection are all answers. A drive
     * letter names no server and is never silent here.
     */
    public static function serverSilent(string $path): bool
    {
        $host = self::host($path);
        if ($host === '') {
            return false;
        }
        $code = 0;
        $message = '';
        $connection = @fsockopen($host, 445, $code, $message, self::CONNECT_SECONDS);
        if ($connection !== false) {
            fclose($connection);

            return false;
        }

        return in_array($code, [self::WINDOWS_CONNECT_TIMED_OUT, self::POSIX_CONNECT_TIMED_OUT], true);
    }

    /**
     * Returns true once the share at `$root` answers or refuses, and false when it is still
     * silent after {@see GIVE_UP_SECONDS} or `$listening` says the parent has gone.
     *
     * @param \Closure(): bool $listening Called between asks. False ends the wait.
     */
    public static function await(string $root, bool $windows, \Closure $listening, float $giveUpSeconds = self::GIVE_UP_SECONDS): bool
    {
        $deadline = hrtime(true) + (int) ($giveUpSeconds * 1e9);
        while (self::state($root, $windows) === null) {
            if (hrtime(true) >= $deadline || !$listening()) {
                return false;
            }
            usleep(self::PAUSE_MICROSECONDS);
        }

        return true;
    }

    /** The folder that opens when the share answers: a drive letter's root, a share's root, or the mount point. */
    public static function folder(string $root, bool $windows): string
    {
        if (!$windows) {
            return $root;
        }
        if (preg_match('#^[A-Za-z]:$#', $root) === 1) {
            return $root . '\\';
        }

        return rtrim(str_replace('/', '\\', $root), '\\') . '\\';
    }

    /**
     * The server of a `//server/share` or `\\server\share` root, or an empty string for any other
     * root. Only a root that starts with two separators names a server, and its backslashes are
     * the Windows separators, so a Linux root that holds a backslash in a name is never read here.
     * It names no other class, because `bin/disk-answer.php` loads this file alone under `php -n`.
     */
    public static function host(string $root): string
    {
        if (preg_match('#^[\\\\/]{2}#', $root) !== 1) {
            return '';
        }

        return explode('/', substr(str_replace('\\', '/', $root), 2))[0];
    }
}
