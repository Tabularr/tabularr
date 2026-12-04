<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Core\Platform\HostPlatform;

/**
 * The sockets this account's own processes hold on a port on macOS, read from the kernel through libproc over FFI.
 *
 * The kernel is asked about each socket of the account's processes with `proc_pidfdinfo`, and
 * about nothing else, as the desktop window asks in `desktop/src/listener.rs`. `lsof` is not
 * asked, because it reads every open file of the account, and a file on a share whose server
 * has gone silent holds that read in the kernel until macOS unmounts the share, up to ten
 * minutes later, so each check gave up and left a stuck `lsof` behind.
 *
 * macOS lists to an account only its own processes, so every socket here is this account's and
 * its owner is this account's uid. {@see PortHolder::judge()} needs a listener and the server
 * side of the connection to be found, and a connection another account accepted has no server
 * side among this account's sockets, so it is refused. The Server runs as the signed-in user on
 * both Mac shapes.
 *
 * Null from {@see onPort()} means FFI could not answer, and {@see PortHolder::tableForThisHost()}
 * asks `lsof` where FFI cannot load at all.
 */
final class LibprocPortSocketTable implements PortSocketTable
{
    /** `PROC_UID_ONLY` of `<libproc.h>`, the processes of one uid. */
    private const int PROC_UID_ONLY = 4;

    /** `PROC_PIDLISTFDS` of `<sys/proc_info.h>`, a process's open descriptors. */
    private const int PROC_PIDLISTFDS = 1;

    /** `PROC_PIDFDSOCKETINFO`, one socket's `struct socket_fdinfo`. */
    private const int PROC_PIDFDSOCKETINFO = 3;

    /** `PROX_FDTYPE_SOCKET`, the type of a descriptor that is a socket. */
    private const int PROX_FDTYPE_SOCKET = 2;

    /** Room past the count the kernel gave, for processes and descriptors opened between the two calls. */
    private const int SPARE_PIDS = 64;

    private const int SPARE_FDS = 32;

    /** Room for a process's name, `2 * MAXCOMLEN` in `<sys/param.h>` with its end. */
    private const int NAME_SIZE = 64;

    /**
     * `struct socket_fdinfo`: its size and the offset of each field read here, measured with
     * `offsetof` on macOS 27 for arm64, the layout `desktop/src/listener.rs` records. It is the
     * kernel's interface to `lsof` and `netstat`, the same on x86_64.
     */
    public const int INFO_SIZE = 792;

    /** `psi.soi_kind`, which is `SOCKINFO_TCP` for a TCP socket. */
    private const int AT_KIND = 256;

    /** `insi_fport` and `insi_lport`, each port in network byte order. */
    private const int AT_REMOTE_PORT = 264;

    private const int AT_LOCAL_PORT = 268;

    /** `insi_vflag`, `INI_IPV4` or `INI_IPV6`. */
    private const int AT_FAMILY = 288;

    /** `insi_faddr` and `insi_laddr`, 16 bytes each, which hold an IPv4 address in their last 4. */
    private const int AT_REMOTE_ADDRESS = 296;

    private const int AT_LOCAL_ADDRESS = 312;

    /** `tcpsi_state`. */
    private const int AT_STATE = 344;

    private const int SOCKINFO_TCP = 2;

    private const int INI_IPV4 = 1;

    private const int INI_IPV6 = 2;

    private const int TSI_S_LISTEN = 1;

    private const int TSI_S_ESTABLISHED = 4;

    /** @var \FFI|false|null The binding, false once this process found it cannot be made. */
    private static \FFI|false|null $libproc = null;

    public function __construct(
        private readonly int $ownUid = -1,
    ) {}

    /** Whether FFI can reach libproc in this process. */
    public static function available(): bool
    {
        return self::libproc() !== null;
    }

    public function onPort(int $port): ?array
    {
        $held = self::held($port, $this->uid());

        return $held === null ? null : array_map(static fn(array $one): PortSocket => $one[1], $held);
    }

    /**
     * The listeners this account's own processes hold on `$port`, each with the process that
     * holds it, or null when FFI could not answer.
     *
     * `bin/check-port.php` names a holder this way before a start, and asks no `lsof`, for the
     * reason the class docblock gives. The name is the process's name as the kernel keeps it,
     * which `lsof` prints as its command, such as `Python` for a Python server. Another
     * account's listener is not among them, as it is not among what `lsof` lists to this account.
     *
     * @return list<array{pid: int, address: string, name: string}>|null
     */
    public static function listenersOn(int $port, int $uid = -1): ?array
    {
        $uid = $uid >= 0 ? $uid : self::effectiveUid();
        $held = self::held($port, $uid);
        $libproc = self::libproc();
        if ($held === null || $libproc === null) {
            return null;
        }

        $listeners = [];
        foreach ($held as [$pid, $socket]) {
            if ($socket->listening) {
                $address = str_contains($socket->localAddress, ':') ? '[' . $socket->localAddress . ']' : $socket->localAddress;
                $listeners[] = ['pid' => $pid, 'address' => $address, 'name' => self::processName($libproc, $pid)];
            }
        }

        return $listeners;
    }

    /**
     * The sockets on `$port` of the processes of `$uid`, each with the process that holds it, or
     * null when FFI could not answer.
     *
     * @return list<array{0: int, 1: PortSocket}>|null
     */
    private static function held(int $port, int $uid): ?array
    {
        $libproc = self::libproc();
        if ($libproc === null || $uid < 0) {
            return null;
        }

        try {
            $pids = self::pids($libproc, $uid);
            if ($pids === null) {
                return null;
            }
            $info = $libproc->new('uint8_t[' . self::INFO_SIZE . ']');
            $sockets = [];
            foreach ($pids as $pid) {
                foreach (self::socketDescriptors($libproc, $pid) as $fd) {
                    // @phpstan-ignore method.notFound (bound dynamically by the cdef in libproc())
                    $written = @$libproc->proc_pidfdinfo($pid, $fd, self::PROC_PIDFDSOCKETINFO, \FFI::addr($info), self::INFO_SIZE);
                    if ($written !== self::INFO_SIZE || !self::isOnPort($info, $port)) {
                        continue;
                    }
                    $socket = self::socket(\FFI::string($info, self::INFO_SIZE), $uid);
                    if ($socket !== null && $socket->localPort === $port) {
                        $sockets[] = [$pid, $socket];
                    }
                }
            }
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A table FFI cannot read is no answer, and no answer refuses the connection.
            return null;
        }

        return $sockets;
    }

    /** The name the kernel keeps for a process, or '' for one that ended or that this account may not read. */
    private static function processName(\FFI $libproc, int $pid): string
    {
        try {
            $buffer = $libproc->new('char[' . self::NAME_SIZE . ']');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in libproc())
            $length = @$libproc->proc_name($pid, \FFI::addr($buffer), self::NAME_SIZE);
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return '';
        }

        return is_int($length) && $length > 0 ? \FFI::string($buffer, min($length, self::NAME_SIZE)) : '';
    }

    public function isServer(int $owner): bool
    {
        $uid = $this->uid();

        return $uid >= 0 && $owner === $uid;
    }

    /**
     * The listener or established connection one `struct socket_fdinfo` describes, owned by `$owner`.
     *
     * It is null for another kind of socket, another state, a short answer, or a socket with
     * neither family, which a closed socket has.
     */
    public static function socket(string $info, int $owner): ?PortSocket
    {
        if (strlen($info) < self::INFO_SIZE || self::int($info, self::AT_KIND) !== self::SOCKINFO_TCP) {
            return null;
        }
        $state = self::int($info, self::AT_STATE);
        if ($state !== self::TSI_S_LISTEN && $state !== self::TSI_S_ESTABLISHED) {
            return null;
        }
        $family = ord($info[self::AT_FAMILY]);
        $local = self::address($info, self::AT_LOCAL_ADDRESS, $family);
        $remote = self::address($info, self::AT_REMOTE_ADDRESS, $family);
        if ($local === null || $remote === null) {
            return null;
        }
        $localPort = self::port($info, self::AT_LOCAL_PORT);
        if ($state === self::TSI_S_LISTEN) {
            return new PortSocket(true, $local, $localPort, '', -1, $owner);
        }

        return new PortSocket(false, $local, $localPort, $remote, self::port($info, self::AT_REMOTE_PORT), $owner);
    }

    /** A native 32-bit integer at `$offset`, which both Mac architectures store little-endian. */
    private static function int(string $info, int $offset): int
    {
        $value = unpack('l', substr($info, $offset, 4));

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }

    /** A port in network byte order at `$offset`. */
    private static function port(string $info, int $offset): int
    {
        return (ord($info[$offset]) << 8) | ord($info[$offset + 1]);
    }

    /** The address at `$offset` as text, or null when the socket has neither family. */
    private static function address(string $info, int $offset, int $family): ?string
    {
        $bytes = match (true) {
            ($family & self::INI_IPV4) !== 0 => substr($info, $offset + 12, 4),
            ($family & self::INI_IPV6) !== 0 => substr($info, $offset, 16),
            default => null,
        };
        $text = $bytes === null ? false : inet_ntop($bytes);

        return is_string($text) ? $text : null;
    }

    /** Whether the buffer holds a TCP socket whose local port is `$port`, read before the whole buffer is copied out. */
    private static function isOnPort(\FFI\CData $info, int $port): bool
    {
        $high = $info[self::AT_LOCAL_PORT];
        $low = $info[self::AT_LOCAL_PORT + 1];

        return is_int($high) && is_int($low) && (($high << 8) | $low) === $port;
    }

    /**
     * The ids of this account's processes, or null when the kernel would not list them.
     *
     * @return list<int>|null
     */
    private static function pids(\FFI $libproc, int $uid): ?array
    {
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in libproc())
        $needed = @$libproc->proc_listpids(self::PROC_UID_ONLY, $uid, null, 0);
        if (!is_int($needed) || $needed <= 0) {
            return null;
        }
        $count = intdiv($needed, 4) + self::SPARE_PIDS;
        $buffer = $libproc->new('int32_t[' . $count . ']');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in libproc())
        $written = @$libproc->proc_listpids(self::PROC_UID_ONLY, $uid, \FFI::addr($buffer), $count * 4);
        if (!is_int($written) || $written < 0) {
            return null;
        }

        $pids = [];
        for ($index = 0; $index < min($count, intdiv($written, 4)); $index++) {
            $pid = $buffer[$index];
            if (is_int($pid) && $pid > 0) {
                $pids[] = $pid;
            }
        }

        return $pids;
    }

    /**
     * The descriptors of one process that are sockets. A process that ended, or that this
     * account may not read, has none.
     *
     * @return list<int>
     */
    private static function socketDescriptors(\FFI $libproc, int $pid): array
    {
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in libproc())
        $needed = @$libproc->proc_pidinfo($pid, self::PROC_PIDLISTFDS, 0, null, 0);
        if (!is_int($needed) || $needed <= 0) {
            return [];
        }
        $count = intdiv($needed, 8) + self::SPARE_FDS;
        $buffer = $libproc->new('struct proc_fdinfo[' . $count . ']');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in libproc())
        $written = @$libproc->proc_pidinfo($pid, self::PROC_PIDLISTFDS, 0, \FFI::addr($buffer), $count * 8);
        if (!is_int($written) || $written <= 0) {
            return [];
        }

        $fds = [];
        for ($index = 0; $index < min($count, intdiv($written, 8)); $index++) {
            $entry = $buffer[$index];
            if (!$entry instanceof \FFI\CData) {
                continue;
            }
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $type = $entry->proc_fdtype;
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $fd = $entry->proc_fd;
            if ($type === self::PROX_FDTYPE_SOCKET && is_int($fd)) {
                $fds[] = $fd;
            }
        }

        return $fds;
    }

    /** This process's effective uid, or the one the constructor was given. */
    private function uid(): int
    {
        return $this->ownUid >= 0 ? $this->ownUid : self::effectiveUid();
    }

    /** This process's effective uid, or -1 where PHP cannot say. */
    private static function effectiveUid(): int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : -1;
    }

    /**
     * The libproc binding, created once per process, or null off macOS or where FFI cannot load it.
     *
     * The functions are in libSystem, which every Mac process has loaded, so the binding looks
     * them up among the symbols already loaded rather than opening a library by name.
     */
    private static function libproc(): ?\FFI
    {
        if (self::$libproc !== null) {
            return self::$libproc === false ? null : self::$libproc;
        }

        self::$libproc = false;
        if (HostPlatform::current() !== HostPlatform::MacOs || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            $libproc = @\FFI::cdef(
                'struct proc_fdinfo { int32_t proc_fd; uint32_t proc_fdtype; };
                 int proc_listpids(uint32_t type, uint32_t typeinfo, void *buffer, int buffersize);
                 int proc_pidinfo(int pid, int flavor, uint64_t arg, void *buffer, int buffersize);
                 int proc_pidfdinfo(int pid, int fd, int flavor, void *buffer, int buffersize);
                 int proc_name(int pid, void *buffer, uint32_t buffersize);',
            );
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }

        self::$libproc = $libproc;

        return $libproc;
    }
}
