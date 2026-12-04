<?php

declare(strict_types=1);

/**
 * Puts a line on the `Status:` line of `systemctl status tabularr` on a systemd older than 246,
 * such as systemd 239 on Rocky 8 and AlmaLinux 8.
 *
 *   NOTIFY_SOCKET=<the unit's socket> frankenphp php-cli deploy/notify-status.php "Running on port 7676"
 *
 * deploy/run-app.sh runs it in place of `systemd-notify` there. That systemd finds the unit a
 * status line belongs to through the cgroup of the process that sent it, and drops the line when
 * that process has already ended. Its `systemd-notify` ends as soon as it has sent the line, so the
 * line is lost more often than not, and the Status: line stays at its first word. This script sends
 * the same line and stays for a moment after it, long enough for systemd to read it. systemd 246
 * and newer make `systemd-notify` itself wait until the line has been read, so run-app.sh keeps
 * using it there. It uses core functions and the sockets extension only, because it runs before
 * anything else of the app.
 */

/** How long the script stays after sending, in microseconds, which systemd needs to read the line. */
const STAY_AFTER_SENDING = 100_000;

$path = (string) getenv('NOTIFY_SOCKET');
$line = $argv[1] ?? '';
if ($path === '' || $line === '' || !extension_loaded('sockets')) {
    exit(0);
}

// A path that starts with @ names a socket in the abstract namespace, whose name starts with a NUL.
if ($path[0] === '@') {
    $path = "\0" . substr($path, 1);
}

$socket = socket_create(AF_UNIX, SOCK_DGRAM, 0);
if ($socket === false) {
    exit(0);
}
$message = 'STATUS=' . str_replace("\n", ' ', $line);
if (socket_sendto($socket, $message, strlen($message), 0, $path) === false) {
    exit(0);
}
usleep(STAY_AFTER_SENDING);
