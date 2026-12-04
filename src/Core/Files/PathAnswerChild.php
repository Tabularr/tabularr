<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Process\AbandonedChildren;
use App\Core\Process\CommandLine;
use App\Core\Utils\ProcessUtils;

/**
 * The child that asks about paths for {@see ChildProcessPathAnswerProbe} and
 * {@see ChildProcessPathAnswerPoller}: the command it runs, where its answers come back, and
 * which paths it is asked about.
 *
 * Every child prints a space once it has started, before it asks about any path, then one line
 * per path, after the filesystem has answered for that path, and nothing else but spaces. The
 * callers count lines, so the next path is the one being waited on. They give a path its
 * patience only from that first space, because a start is not the path's wait: a Windows PHP
 * start took about 0.1 s idle and up to 25 s with three busy processes per core, measured on
 * the development machine on 2026-11-12. The callers also read the end of the output as the answer, because Windows drops
 * a socket write still in flight when the writer exits, so the last line can be lost. It was
 * lost in 10 of 960 runs of 16 children at once on the development machine on 2026-10-11, and
 * in none with a 200 ms wait before the exit.
 *
 * On POSIX the child is bash running builtins, or `/bin/sh` on a host without bash, and
 * `/bin/df` on a Mac, and its answers come back on a pipe. On Windows it is the PHP CLI with no ini, and its answers come back on
 * a socket, because `stream_select()` waits on a socket and not on a Windows process pipe.
 * Measured on the
 * development machine on 2026-10-11: a `php.exe -n` spawn and one answer took a median 22 ms,
 * and `stream_select()` returned within a millisecond of each line.
 *
 * The Windows child asks only network paths, because a local disk does not go silent the way
 * a share does, and a library on a local disk then pays nothing. The SMB client fails an open
 * on a server that stopped answering, after up to 40 s the first time and at once after that,
 * so a failure alone does not say the share is gone. The child then connects to the server's
 * port 445: a connect that times out means the server is silent, and the child asks again. A
 * refusal, a name that does not resolve or a connection is an answer, so an account the share
 * refuses still fails with its reason. The SMB client also fails opens for a while after the
 * server returns, so a server that answers again after a silence gets 30 s for the open to
 * succeed. It writes a space after each silent failure, which ends it once its caller has gone
 * and the socket is closed.
 */
final class PathAnswerChild
{
    /** What a child prints once it has started, before it asks about any path. */
    public const string READY = ' ';

    /** The PHP that prints {@see READY}, which a PHP child runs before its own code. */
    public const string PHP_READY = '@fwrite(STDOUT, " ");';

    /** The shell command that prints {@see READY}, which the POSIX child runs before its script. */
    private const string POSIX_READY = "printf ' '; ";

    /** One line per path, printed after its stat and open return, whatever they returned. */
    public const string POSIX_SCRIPT = 'for p do test -d "$p" && true < "$p"; echo; done';

    /**
     * The POSIX script with the filesystem's statfs after the open, which every `opendir()`
     * on a Mac makes.
     *
     * A Mac's SMB client answers the stat and the open of a folder from its cache for a while
     * after the server goes silent, while the statfs goes to the server. Measured on macOS 27
     * on 2026-11-11: the child answered at once, and the scan's own `opendir()` then waited
     * 30 s or more in `fstatfs` before its 2 min limit for silent folders could start.
     */
    public const string MACOS_SCRIPT = 'for p do test -d "$p" && true < "$p" && /bin/df -P "$p" >/dev/null 2>&1; echo; done';

    /**
     * The question a POSIX host asks about a library path whose walk waited long: whether the
     * server of the share it is on accepts a connection, asked each second with a space after
     * each try, and one line once it does. The share and its server come from the longest mount
     * point in `findmnt`'s list that holds the path, because `findmnt -T` stats the path, which
     * on a silent server fails for a folder the client has not cached: port 445 for an SMB share
     * and 2049 for an NFS share. A mount point whose name holds a space is listed escaped, so a
     * path under one is matched to the mount that holds that mount point. A connection refused within 2 seconds counts as
     * an answer, because the host replied, so a server that offers NFS over UDP only, or whose
     * SMB service is stopped, is never left out as silent. A connect that times out, or fails
     * only after 2 seconds, as one to a host that is gone does, is silence. A path on no network share, a host without
     * `findmnt`, and a shell other than bash answer at once, because nothing else can be asked
     * there without waiting in the kernel. A host without `timeout` asks with a plain connect,
     * which waits for the kernel's own limit before it tries again.
     *
     * The stat and the open of {@see POSIX_SCRIPT}, and a statfs, do not tell a silent SMB server
     * on Linux in time. Measured on Debian 13 with a soft CIFS mount on 2026-11-29: with the server
     * silent, the stat and the open answered in under a second, each folder's open failed after
     * 82 s, a statfs and a listing of the share's root waited past 3 s for the whole 6 minutes,
     * and one scan's statfs answered after 17 s while the server was still silent. A connect to
     * port 445 did not answer within 3 s at any time of the silence, and answered 2.6 s after the
     * server did.
     *
     * An SMB server is also asked to begin a session, with {@see SMB2_NEGOTIATE}, and answers
     * once a first byte of its reply arrives or it closes the connection within the 3 s. The
     * kernel completes a connection before the Samba service takes it, so a server whose service
     * hangs accepts the connect while every request on the share waits. Measured on Debian 13
     * on 2026-12-03 with every `smbd` process stopped for 20 s, three times: the connect
     * answered at once, so the question without the negotiation answered in 0.01 s, and with it
     * the question waited all 20 s and answered within 0.01 s of the service running again.
     */
    private const string SERVER_QUESTION = ' m=$(findmnt -rn -o TARGET,FSTYPE,SOURCE 2>/dev/null | { b=; r=; while read -r mt mf ms; do'
        . ' case "$p/" in "${mt%/}"/*) if [ ${#mt} -ge ${#b} ]; then b=$mt; r="$mf $ms"; fi ;; esac; done; echo "$r"; });'
        . ' t=${m%% *}; s=${m#* }; h=; o=; n=;'
        . ' case $t in cifs|smb3) h=${s#//}; h=${h%%/*}; o=445; n=\'' . self::SMB2_NEGOTIATE . '\' ;;'
        . ' nfs|nfs4) h=${s%%:/*}; h=${h#[}; h=${h%]}; o=2049 ;; esac;'
        . ' if [ -n "$h" ] && [ -n "$BASH_VERSION" ]; then'
        . ' k=\'exec 3<>"/dev/tcp/$1/$2" || exit 1; [ -z "$3" ] && exit 0; printf "$3" >&3 || exit 0;'
        . ' read -t 3 -r -N 1 x <&3; [ $? -le 128 ]\';'
        . ' q() { w=$SECONDS; if command -v timeout >/dev/null 2>&1;'
        . ' then timeout 3 bash -c "$k" sh "$h" "$o" "$n" 2>/dev/null;'
        . ' else (set -- "$h" "$o" "$n"; eval "$k") 2>/dev/null; fi; r=$?;'
        . ' [ $r -eq 0 ] || { [ $r -ne 124 ] && [ $((SECONDS - w)) -lt 2 ]; }; };'
        . ' until q; do printf " "; sleep 1; done;'
        . ' fi;';

    /**
     * An SMB2 NEGOTIATE request as `printf` writes it: the 4-byte session header with the
     * request's length, 108 bytes, the 64-byte SMB2 header with the NEGOTIATE command and one
     * credit asked, and the request that offers the dialects 2.0.2, 2.1, 3.0, and 3.0.2. Every
     * SMB2 server replies to it, also one that offers none of those dialects, which replies with
     * an error.
     */
    private const string SMB2_NEGOTIATE = '\x00\x00\x00\x6c'
        . '\xfeSMB\x40\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00'
        . '\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00'
        . '\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00'
        . '\x24\x00\x04\x00\x01\x00\x00\x00\x00\x00\x00\x00'
        . '\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00'
        . '\x02\x02\x10\x02\x00\x03\x02\x03';

    /** One line per path once its server answers, as described above. */
    public const string POSIX_SERVER_SCRIPT = 'for p do' . self::SERVER_QUESTION . ' echo; done';

    /**
     * The question a Mac asks about a library path whose walk waited long, which is the
     * question of {@see SERVER_QUESTION} with what a Mac has: the share comes from the list
     * `/sbin/mount` prints, `//user@server/share on /mount/point (smbfs, ...)` or
     * `server:/export on /mount/point (nfs)`, and the connect is `/usr/bin/nc -z -G 3`, because
     * a Mac has neither `findmnt` nor `timeout`. The longest mount point that holds the path
     * wins, and a mount point with a space or a parenthesis in its name is read whole, because
     * only the last ` (` starts the options. Measured on macOS 27 on 2026-12-03 against a Linux
     * guest that dropped every packet from the Mac: the list answered in 0.02 s, the connect to
     * port 445 or 2049 failed after 3.03 s, and with the guest's Samba and NFS services stopped
     * it was refused after 1.04 s, which counts as an answer as it does on Linux. Before this, a
     * Mac answered the question at once, so a walk on a silent share waited the old way.
     */
    private const string MACOS_SERVER_QUESTION = ' m=$(/sbin/mount 2>/dev/null | { b=; r=; while IFS= read -r l; do'
        . ' s=${l%% on /*}; t=${l#"$s on "}; mt=${t% (*}; f=${t##* (}; f=${f%%[,)]*};'
        . ' case "$p/" in "${mt%/}"/*) if [ ${#mt} -ge ${#b} ]; then b=$mt; r="$f $s"; fi ;; esac; done; echo "$r"; });'
        . ' t=${m%% *}; s=${m#* }; h=; o=;'
        . ' case $t in smbfs) h=${s#//}; h=${h%%/*}; h=${h##*@}; o=445 ;; nfs) h=${s%%:/*}; o=2049 ;; esac; h=${h#[}; h=${h%]};'
        . ' if [ -n "$h" ]; then'
        . ' q() { w=$SECONDS; /usr/bin/nc -z -G 3 "$h" "$o" >/dev/null 2>&1 || [ $((SECONDS - w)) -lt 2 ]; };'
        . ' until q; do printf " "; sleep 1; done;'
        . ' fi;';

    /** One line per path once its server accepts a connection, the Mac's {@see POSIX_SERVER_SCRIPT}. */
    public const string MACOS_SERVER_SCRIPT = 'for p do' . self::MACOS_SERVER_QUESTION . ' echo; done';

    /**
     * The question the stall duty asks on Linux: the stat and the open of {@see POSIX_SCRIPT},
     * then the server question of {@see POSIX_SERVER_SCRIPT}, so a task's folder on a silent SMB
     * server, whose client answers the stat and the open from its cache, reads as silent too.
     * Measured on Debian 13 on 2026-11-29, the Tasks page otherwise kept the scan's opening line
     * for all of a 60 s silence and said it was waiting only once the server answered again.
     */
    public const string POSIX_FOLDER_AND_SERVER_SCRIPT = 'for p do test -d "$p" && true < "$p";' . self::SERVER_QUESTION . ' echo; done';

    /**
     * One line per path once the directory opens, or fails while its server answers on port
     * 445. `$argv[1]` is how long the server has to answer, in seconds, and 0 counts every
     * failure as silence. 10060 is WSAETIMEDOUT. A server that answers again after a silence
     * gets 30 s, asked each second, because the SMB client fails opens for a while after it
     * returns.
     */
    public const string WINDOWS_SCRIPT = '$wait = (float) $argv[1];'
        . ' foreach (array_slice($argv, 2) as $p) {'
        . ' $host = explode("/", str_replace(chr(92), "/", $p))[2] ?? "";'
        . ' $silent = false; $back = 0.0;'
        . ' while (true) {'
        . ' $h = @opendir($p);'
        . ' if ($h !== false) { closedir($h); break; }'
        . ' if ($wait > 0) {'
        . ' $c = @fsockopen($host, 445, $n, $m, $wait);'
        . ' if ($c !== false) {'
        . ' fclose($c);'
        . ' if (!$silent) { break; }'
        . ' $back = $back > 0 ? $back : (hrtime(true) / 1_000_000_000);'
        . ' if ((hrtime(true) / 1_000_000_000) - $back >= 30) { break; }'
        . ' usleep(1000000);'
        . ' } elseif ($n !== 10060) { break; }'
        . ' }'
        . ' $silent = true;'
        . ' if (@fwrite(STDOUT, " ") === false) { exit(1); }'
        . ' }'
        . ' if (@fwrite(STDOUT, "\n") === false) { exit(1); }'
        . ' }';

    /** How long an SMB server has to answer on port 445 after a failed open, in seconds. */
    public const float WINDOWS_CONNECT_SECONDS = 1.0;

    /** How long ending a child waits for it to exit before leaving it unreaped. */
    private const float REAP_SECONDS = 0.2;

    /**
     * @param non-empty-list<string> $prefix The argv every question starts with.
     * @param bool $windows Whether the child is the Windows PHP child.
     */
    private function __construct(
        private readonly array $prefix,
        private readonly bool  $windows,
    ) {}

    /**
     * The POSIX child: `$shell` running `$script` with the paths as its arguments, by default
     * the script for this host. A test supplies a script that holds a path, because a test
     * cannot hold a real mount.
     *
     * The script first closes the descriptors the child inherited past 2, every one under bash
     * and 3 to 9 under another shell, as {@see ProcessUtils::descriptorCleanup()} says, and then
     * prints {@see READY}. A child can wait on a share for minutes, and would keep every file
     * the server had open without close-on-exec as long, a film another thread serves among
     * them, so its drive could not unmount.
     */
    public static function posix(string $shell = '/bin/sh', ?string $script = null, ?HostPlatform $platform = null): self
    {
        $platform ??= HostPlatform::current();
        $cleanup = ProcessUtils::descriptorCleanup(basename($shell) === 'bash' ? $shell : '', $platform);

        return new self([$shell, '-c', $cleanup . self::POSIX_READY . ($script ?? self::posixScriptFor($platform)), 'sh'], false);
    }

    /** The question a POSIX host asks of each path: {@see MACOS_SCRIPT} on a Mac, else {@see POSIX_SCRIPT}. */
    public static function posixScriptFor(HostPlatform $platform): string
    {
        return $platform === HostPlatform::MacOs ? self::MACOS_SCRIPT : self::POSIX_SCRIPT;
    }

    /**
     * The question a POSIX host asks about a library path's server: {@see MACOS_SERVER_SCRIPT}
     * on a Mac, else {@see POSIX_SERVER_SCRIPT}.
     */
    public static function serverScriptFor(HostPlatform $platform): string
    {
        return $platform === HostPlatform::MacOs ? self::MACOS_SERVER_SCRIPT : self::POSIX_SERVER_SCRIPT;
    }

    /**
     * The Windows child: the PHP CLI `$php` running `$script` with no ini, after it prints
     * {@see READY}.
     *
     * @param non-empty-list<string> $php The PHP CLI, as {@see \App\Core\Process\PhpCliCommand::prefix()} names it.
     * @param float $connectSeconds A test passes 0, so every failure is a silence.
     */
    public static function windows(
        array  $php,
        string $script = self::WINDOWS_SCRIPT,
        float  $connectSeconds = self::WINDOWS_CONNECT_SECONDS,
    ): self {
        return new self([...$php, '-n', '-r', self::PHP_READY . ' ' . $script, '--', (string) $connectSeconds], true);
    }

    /**
     * Whether this child asks about `$path`. A path it does not ask about is left to the
     * caller's own call, as an answered one is.
     */
    public function asks(string $path): bool
    {
        return !$this->windows || self::isNetworkPath($path);
    }

    /**
     * Starts a child that asks about `$paths` in order, and returns it with the stream its
     * answers arrive on, or null when it could not start.
     *
     * @param non-empty-list<string> $paths
     * @return array{process: resource, output: resource}|null
     */
    public function start(array $paths): ?array
    {
        $nullDevice = $this->windows ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => $this->windows ? ['socket'] : ['pipe', 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];
        $command = CommandLine::fromPrefix($this->prefix)->withAll($paths);
        $pipes = [];
        $process = @proc_open($command->argv(), $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process) || !isset($pipes[1]) || !is_resource($pipes[1])) {
            return null;
        }
        stream_set_blocking($pipes[1], false);

        return ['process' => $process, 'output' => $pipes[1]];
    }

    /**
     * Ends children that may be waiting in the kernel, and reaps each that exits within
     * REAP_SECONDS. A child that exits later is held by {@see AbandonedChildren}, whose next
     * reap closes it, so it never stays a zombie.
     *
     * A process waiting on a hard NFS mount sleeps killable, so SIGKILL ends it at once.
     * `proc_get_status()` reaps a child that has exited.
     *
     * @param list<array{process: resource, output: resource}> $children
     */
    public static function end(array $children): void
    {
        if (HostPlatform::current() === HostPlatform::Windows) {
            self::endOnWindows($children);

            return;
        }
        foreach ($children as $child) {
            proc_terminate($child['process'], 9);
            if (is_resource($child['output'])) {
                fclose($child['output']);
            }
        }

        // The children left by earlier calls are asked once, so one stuck in the kernel costs
        // no later call its wait.
        AbandonedChildren::reap();
        $processes = array_column($children, 'process');
        $deadline = hrtime(true) + (int) (self::REAP_SECONDS * 1e9);
        while (($processes = self::stillRunning($processes)) !== [] && hrtime(true) < $deadline) {
            usleep(10_000);
        }
        foreach ($processes as $process) {
            AbandonedChildren::hold($process);
        }
    }

    /**
     * Reaps each process that has exited, and returns the ones still running.
     *
     * @param list<resource> $processes
     * @return list<resource>
     */
    private static function stillRunning(array $processes): array
    {
        $running = [];
        foreach ($processes as $process) {
            if (!is_resource($process)) {
                continue;
            }
            if (proc_get_status($process)['running'] === false) {
                proc_close($process);
                continue;
            }
            $running[] = $process;
        }

        return $running;
    }

    /**
     * Ends children on Windows, and closes each whose socket reaches its end within
     * REAP_SECONDS. A child terminated inside an SMB call reads as exited at once, but it
     * closes its handles only once that call returns, and `proc_close()` waits for that, 16 s
     * after a share dropped on the lab guest on 2026-11-11. Its socket stays open as long, so a
     * socket at its end is the exit to wait for. A child left running is released unwaited, and
     * Windows keeps no zombie.
     *
     * @param list<array{process: resource, output: resource}> $children
     */
    private static function endOnWindows(array $children): void
    {
        foreach ($children as $child) {
            proc_terminate($child['process'], 9);
        }
        $open = array_filter($children, static fn(array $child): bool => is_resource($child['output']));
        $deadline = hrtime(true) + (int) (self::REAP_SECONDS * 1e9);
        while ($open !== [] && ($left = $deadline - hrtime(true)) > 0) {
            $read = array_map(static fn(array $child) => $child['output'], $open);
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, intdiv($left, 1000)) === false) {
                break;
            }
            foreach (array_keys($read) as $index) {
                $output = $open[$index]['output'];
                $chunk = fread($output, 65536);
                if ($chunk === false || ($chunk === '' && feof($output))) {
                    fclose($output);
                    proc_close($open[$index]['process']);
                    unset($open[$index]);
                }
            }
        }
        foreach ($open as $child) {
            fclose($child['output']);
        }
    }

    /** Whether `$path` names a share, as `//server/share` or `\\server\share`. */
    private static function isNetworkPath(string $path): bool
    {
        return preg_match('#^[/\\\\]{2}(?![.?][/\\\\])[^/\\\\]#', $path) === 1;
    }
}
