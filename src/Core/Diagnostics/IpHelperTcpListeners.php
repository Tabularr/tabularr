<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Platform\HostPlatform;

/**
 * Reads the Windows TCP listener table through `GetExtendedTcpTable` in iphlpapi over FFI.
 *
 * It is the first reader {@see WindowsPortListenerTable} asks, because `netstat` misreads a
 * table that changes while it is being read. Beside eight processes opening and closing local
 * connections, `netstat -ano -p TCP` exited 0 with its header and no rows in 172 of 233 calls,
 * while a listener was open throughout. This call is told the buffer is too small instead, and
 * grows the buffer until the whole table fits.
 *
 * The table lists sockets in LISTEN and nothing else. A socket that is bound and not listening
 * is not in it under any table class, measured against a bound socket `netstat -q` shows as
 * BOUND, so the port check reads `netstat` for one, as {@see WindowsPortListenerTable} says.
 *
 * Null means FFI could not answer: the extension is missing or refused, which is the case
 * under `frankenphp php-cli` on a bare bundle before its php.ini exists, iphlpapi would not
 * load, or the table still did not fit after {@see GROW_ATTEMPTS} tries. A table with no rows
 * at all is null too, because a running Windows always has listeners, such as 135 and 445.
 */
final class IpHelperTcpListeners
{
    /** `TCP_TABLE_OWNER_PID_LISTENER`, the listening sockets with their owning pids. */
    private const int TABLE_CLASS_LISTENER = 3;

    private const int AF_INET = 2;

    private const int AF_INET6 = 23;

    private const int NO_ERROR = 0;

    private const int ERROR_INSUFFICIENT_BUFFER = 122;

    /** How many times a table that grew between the size query and the read is asked again. */
    private const int GROW_ATTEMPTS = 8;

    /** Rows of headroom past the size the call last asked for, so a table that grows a little still fits. */
    private const int SPARE_ROWS = 64;

    /** The iphlpapi binding, false once this process has found it cannot be made. */
    private static \FFI|false|null $iphlpapi = null;

    /**
     * The sockets listening on `$port` across IPv4 and IPv6, or null when FFI could not read the table.
     *
     * @return list<PortListener>|null With `processName` not yet resolved.
     */
    public function onPort(int $port): ?array
    {
        $iphlpapi = self::iphlpapi();
        if ($iphlpapi === null) {
            return null;
        }

        try {
            $ipv4 = $this->rows($iphlpapi, self::AF_INET, 'MIB_TCPROW_OWNER_PID');
            $ipv6 = $this->rows($iphlpapi, self::AF_INET6, 'MIB_TCP6ROW_OWNER_PID');
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A table FFI cannot read is a question for the netstat fallback, not an answer.
            return null;
        }
        if ($ipv4 === null || $ipv6 === null || $ipv4 === [] && $ipv6 === []) {
            return null;
        }

        $listeners = [];
        foreach ([...$ipv4, ...$ipv6] as $listener) {
            if ($listener->port === $port) {
                $listeners[] = $listener;
            }
        }

        return $listeners;
    }

    /**
     * Every listener of one address family, or null when the call refused the read.
     *
     * The first call asks for the size. Each later one reads into a buffer of that size plus
     * {@see SPARE_ROWS}, and a table that grew past even that answers with the size it needs now.
     * Each row is copied out while the buffer lives, because an element of it read after the
     * buffer is freed reads freed memory.
     *
     * @return list<PortListener>|null
     */
    private function rows(\FFI $iphlpapi, int $family, string $rowType): ?array
    {
        $size = $iphlpapi->new('uint32_t');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in iphlpapi())
        $status = @$iphlpapi->GetExtendedTcpTable(null, \FFI::addr($size), 0, $family, self::TABLE_CLASS_LISTENER, 0);
        $rowSize = \FFI::sizeof($iphlpapi->type($rowType));

        for ($attempt = 0; $attempt < self::GROW_ATTEMPTS && $status === self::ERROR_INSUFFICIENT_BUFFER; $attempt++) {
            $capacity = intdiv(max(0, self::uint($size, 'cdata') - 4), $rowSize) + self::SPARE_ROWS;
            // A byte buffer and fixed typedef arrays rather than a struct declared per size,
            // because an anonymous struct declared again with another size read its fields
            // back as the wrong types.
            $bytes = 4 + $capacity * $rowSize;
            $buffer = $iphlpapi->new('uint8_t[' . $bytes . ']');
            // @phpstan-ignore property.notFound (a scalar FFI\CData exposes its value as cdata)
            $size->cdata = $bytes;
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in iphlpapi())
            $status = @$iphlpapi->GetExtendedTcpTable(\FFI::addr($buffer), \FFI::addr($size), 0, $family, self::TABLE_CLASS_LISTENER, 0);
            if ($status !== self::NO_ERROR) {
                continue;
            }

            $header = $iphlpapi->new('uint32_t');
            \FFI::memcpy($header, $buffer, 4);
            $count = min(self::uint($header, 'cdata'), $capacity);
            if ($count === 0) {
                return [];
            }
            $table = $iphlpapi->new($rowType . '[' . $count . ']');
            // The rows start after the 4-byte count. FFI::addr() takes the element by reference,
            // which is what makes it the element's address rather than a copy of its byte.
            // @phpstan-ignore argument.type (FFI::addr() receives the element by reference as FFI\CData)
            \FFI::memcpy($table, \FFI::addr($buffer[4]), max(0, $count * $rowSize));

            $rows = [];
            for ($index = 0; $index < $count; $index++) {
                $row = $table[$index];
                if (!$row instanceof \FFI\CData) {
                    return null;
                }
                $rows[] = new PortListener(
                    $family === self::AF_INET ? self::ipv4($row) : self::ipv6($row),
                    self::port(self::uint($row, 'dwLocalPort')),
                    self::uint($row, 'dwOwningPid'),
                );
            }

            return $rows;
        }

        return null;
    }

    /** An unsigned field of a struct, or the value of a scalar under `cdata`, as an int. */
    private static function uint(\FFI\CData $data, string $field): int
    {
        $value = $data->{$field};

        return is_int($value) ? $value : 0;
    }

    /** A port as the table stores it, in network byte order in the low 16 bits. */
    private static function port(int $stored): int
    {
        return (($stored & 0xFF) << 8) | (($stored >> 8) & 0xFF);
    }

    /** An IPv4 row's local address, stored in network byte order, written as `netstat` writes it. */
    private static function ipv4(\FFI\CData $row): string
    {
        $address = inet_ntop(pack('V', self::uint($row, 'dwLocalAddr')));

        return is_string($address) ? $address : '0.0.0.0';
    }

    /** An IPv6 row's local address in brackets with its scope, as `netstat` writes `[::]` and `[fe80::1%12]`. */
    private static function ipv6(\FFI\CData $row): string
    {
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $bytes = $row->ucLocalAddr;
        $address = $bytes instanceof \FFI\CData ? inet_ntop(\FFI::string($bytes, 16)) : false;
        $text = is_string($address) ? $address : '::';
        $scope = self::uint($row, 'dwLocalScopeId');

        return '[' . $text . ($scope !== 0 ? '%' . $scope : '') . ']';
    }

    /**
     * The iphlpapi binding, created once per process, or null when FFI cannot load it.
     *
     * Every FFI call is `@`-suppressed as well as caught, as {@see FilesystemTypeReader} says
     * why: a warning out of FFI under an error handler that exits would end the process first.
     */
    private static function iphlpapi(): ?\FFI
    {
        if (self::$iphlpapi !== null) {
            return self::$iphlpapi === false ? null : self::$iphlpapi;
        }

        self::$iphlpapi = false;
        if (!HostPlatform::current()->isWindows() || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            self::$iphlpapi = @\FFI::cdef(
                'typedef struct {
                     uint32_t dwState;
                     uint32_t dwLocalAddr;
                     uint32_t dwLocalPort;
                     uint32_t dwRemoteAddr;
                     uint32_t dwRemotePort;
                     uint32_t dwOwningPid;
                 } MIB_TCPROW_OWNER_PID;
                 typedef struct {
                     uint8_t ucLocalAddr[16];
                     uint32_t dwLocalScopeId;
                     uint32_t dwLocalPort;
                     uint8_t ucRemoteAddr[16];
                     uint32_t dwRemoteScopeId;
                     uint32_t dwRemotePort;
                     uint32_t dwState;
                     uint32_t dwOwningPid;
                 } MIB_TCP6ROW_OWNER_PID;
                 uint32_t GetExtendedTcpTable(void *pTcpTable, uint32_t *pdwSize, int bOrder, uint32_t ulAf, int TableClass, uint32_t Reserved);',
                'iphlpapi.dll',
            );
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach iphlpapi keeps false and reads netstat.
            return null;
        }

        return self::$iphlpapi;
    }
}
