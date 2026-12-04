<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Core\Platform\HostPlatform;

/**
 * Windows's TCP socket table, read through `GetExtendedTcpTable` in iphlpapi over FFI, with each socket's process.
 *
 * Every process of the Server runs with one token: the signed-in user's on the Desktop shape,
 * and NetworkService carrying `NT SERVICE\tabularr` on the Service shape. Another program
 * running as NetworkService carries its own service's identity instead, and the folder grants
 * go to `NT SERVICE\tabularr` for that reason. So a process is the Server when its token's user
 * is this process's and it carries every service identity this process's token carries. A
 * process this account may not open is another account's.
 *
 * Null from {@see onPort()} means FFI could not answer: the extension is missing or refused,
 * iphlpapi would not load, or a table still did not fit after {@see GROW_ATTEMPTS} tries.
 */
final class IpHelperPortSocketTable implements PortSocketTable
{
    /** `TCP_TABLE_OWNER_PID_LISTENER`, the listening sockets with their owning pids. */
    private const int TABLE_LISTENERS = 3;

    /** `TCP_TABLE_OWNER_PID_CONNECTIONS`, every socket that is not listening, with its owning pid. */
    private const int TABLE_CONNECTIONS = 4;

    private const int AF_INET = 2;

    private const int AF_INET6 = 23;

    /** `MIB_TCP_STATE_LISTEN` and `MIB_TCP_STATE_ESTAB`. */
    private const int STATE_LISTEN = 2;

    private const int STATE_ESTABLISHED = 5;

    private const int NO_ERROR = 0;

    private const int ERROR_NOT_SUPPORTED = 50;

    private const int ERROR_INSUFFICIENT_BUFFER = 122;

    /** How many times a table that grew between the size query and the read is asked again. */
    private const int GROW_ATTEMPTS = 8;

    /** Bytes of headroom past the size the call last asked for, so a table that grows a little still fits. */
    private const int SPARE_BYTES = 4096;

    /** The size of one `MIB_TCPROW_OWNER_PID` and one `MIB_TCP6ROW_OWNER_PID`. */
    private const int ROW_V4 = 24;

    private const int ROW_V6 = 56;

    private const int PROCESS_QUERY_LIMITED_INFORMATION = 0x1000;

    private const int TOKEN_QUERY = 0x0008;

    private const int TOKEN_USER = 1;

    private const int TOKEN_GROUPS = 2;

    /** @var array{iphlpapi: \FFI, kernel32: \FFI, advapi32: \FFI}|false|null The bindings, false once this process found they cannot be made. */
    private static array|false|null $bindings = null;

    /** @var array{user: string, services: list<string>}|false|null This process's own token, false once it could not be read. */
    private static array|false|null $own = null;

    public function onPort(int $port): ?array
    {
        $bindings = self::bindings();
        if ($bindings === null) {
            return null;
        }

        $sockets = [];
        try {
            foreach ([self::TABLE_LISTENERS, self::TABLE_CONNECTIONS] as $class) {
                foreach ([self::AF_INET, self::AF_INET6] as $family) {
                    $table = self::table($bindings['iphlpapi'], $family, $class);
                    if ($table === null) {
                        return null;
                    }
                    foreach (self::rows($table, $family, $port) as $socket) {
                        $sockets[] = $socket;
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

    public function isServer(int $owner): bool
    {
        $bindings = self::bindings();
        $own = self::own();
        if ($bindings === null || $own === null) {
            return false;
        }

        try {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            $process = $bindings['kernel32']->OpenProcess(self::PROCESS_QUERY_LIMITED_INFORMATION, 0, $owner);
            if (!$process instanceof \FFI\CData || \FFI::isNull($process)) {
                return false;
            }
            $theirs = self::tokenOf($bindings, $process);
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            $bindings['kernel32']->CloseHandle($process);
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return false;
        }

        return $theirs !== null && self::sameServer($own, $theirs);
    }

    /**
     * Whether a token belongs to the same Server as this process's: the same user, and every service identity this one carries.
     *
     * @param array{user: string, services: list<string>} $own
     * @param array{user: string, services: list<string>} $theirs
     */
    public static function sameServer(array $own, array $theirs): bool
    {
        if ($own['user'] === '' || $theirs['user'] !== $own['user']) {
            return false;
        }

        return array_diff($own['services'], $theirs['services']) === [];
    }

    /**
     * The listeners and established connections on `$port` in one table's bytes.
     *
     * The table is the bytes `GetExtendedTcpTable` wrote: a 4-byte row count, then the rows.
     * Both row types hold each port in network byte order in the low 16 bits of a word.
     *
     * @return list<PortSocket>
     */
    public static function rows(string $table, int $family, int $port): array
    {
        $header = unpack('V', substr($table, 0, 4));
        $count = is_array($header) && is_int($header[1] ?? null) ? $header[1] : 0;
        $size = $family === self::AF_INET ? self::ROW_V4 : self::ROW_V6;
        $count = min($count, intdiv(max(0, strlen($table) - 4), $size));

        $sockets = [];
        for ($index = 0; $index < $count; $index++) {
            $row = substr($table, 4 + $index * $size, $size);
            if ($family === self::AF_INET) {
                $fields = unpack('Vstate/a4local/VlocalPort/a4remote/VremotePort/Vpid', $row);
            } else {
                $fields = unpack('a16local/VlocalScope/VlocalPort/a16remote/VremoteScope/VremotePort/Vstate/Vpid', $row);
            }
            if (!is_array($fields)) {
                continue;
            }
            $localPort = self::port(self::word($fields, 'localPort'));
            $state = self::word($fields, 'state');
            if ($localPort !== $port || ($state !== self::STATE_LISTEN && $state !== self::STATE_ESTABLISHED)) {
                continue;
            }
            $sockets[] = new PortSocket(
                $state === self::STATE_LISTEN,
                self::text($fields['local'] ?? ''),
                $localPort,
                self::text($fields['remote'] ?? ''),
                self::port(self::word($fields, 'remotePort')),
                self::word($fields, 'pid'),
            );
        }

        return $sockets;
    }

    /** @param array<array-key, mixed> $fields */
    private static function word(array $fields, string $name): int
    {
        $value = $fields[$name] ?? 0;

        return is_int($value) ? $value : 0;
    }

    /** A port as the table stores it, in network byte order in the low 16 bits. */
    private static function port(int $stored): int
    {
        return (($stored & 0xFF) << 8) | (($stored >> 8) & 0xFF);
    }

    private static function text(mixed $bytes): string
    {
        $address = is_string($bytes) && (strlen($bytes) === 4 || strlen($bytes) === 16) ? inet_ntop($bytes) : false;

        return is_string($address) ? $address : '';
    }

    /**
     * One table's bytes, or null when the call refused the read.
     *
     * A family the machine has no stack for answers an empty table.
     */
    private static function table(\FFI $iphlpapi, int $family, int $class): ?string
    {
        $size = $iphlpapi->new('uint32_t');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        $status = @$iphlpapi->GetExtendedTcpTable(null, \FFI::addr($size), 0, $family, $class, 0);
        if ($status === self::ERROR_NOT_SUPPORTED) {
            return "\0\0\0\0";
        }

        for ($attempt = 0; $attempt < self::GROW_ATTEMPTS && $status === self::ERROR_INSUFFICIENT_BUFFER; $attempt++) {
            // @phpstan-ignore property.notFound (a scalar FFI\CData exposes its value as cdata)
            $needed = $size->cdata;
            $bytes = (is_int($needed) ? $needed : 0) + self::SPARE_BYTES;
            $buffer = $iphlpapi->new('uint8_t[' . $bytes . ']');
            // @phpstan-ignore property.notFound (a scalar FFI\CData exposes its value as cdata)
            $size->cdata = $bytes;
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            $status = @$iphlpapi->GetExtendedTcpTable(\FFI::addr($buffer), \FFI::addr($size), 0, $family, $class, 0);
            if ($status === self::NO_ERROR) {
                return \FFI::string($buffer, max(0, $bytes));
            }
        }

        return $status === self::NO_ERROR ? "\0\0\0\0" : null;
    }

    /**
     * This process's own token, read once.
     *
     * @return array{user: string, services: list<string>}|null
     */
    private static function own(): ?array
    {
        if (self::$own !== null) {
            return self::$own === false ? null : self::$own;
        }

        self::$own = false;
        $bindings = self::bindings();
        if ($bindings === null) {
            return null;
        }
        try {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            $process = $bindings['kernel32']->GetCurrentProcess();
            $own = $process instanceof \FFI\CData ? self::tokenOf($bindings, $process) : null;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }
        if ($own === null) {
            return null;
        }

        self::$own = $own;

        return $own;
    }

    /**
     * A process's token user and the service identities among its groups, as SID bytes.
     *
     * @param array{iphlpapi: \FFI, kernel32: \FFI, advapi32: \FFI} $bindings
     * @return array{user: string, services: list<string>}|null
     */
    private static function tokenOf(array $bindings, \FFI\CData $process): ?array
    {
        $advapi32 = $bindings['advapi32'];
        $token = $advapi32->new('HANDLE');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        if (@$advapi32->OpenProcessToken($process, self::TOKEN_QUERY, \FFI::addr($token)) === 0) {
            return null;
        }

        try {
            $user = self::information($advapi32, $token, self::TOKEN_USER);
            $groups = self::information($advapi32, $token, self::TOKEN_GROUPS);
        } finally {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            $bindings['kernel32']->CloseHandle($advapi32->cast('void*', $token));
        }
        if ($user === null || $groups === null) {
            return null;
        }

        $userSid = self::sidAt($advapi32, $advapi32->cast('SID_AND_ATTRIBUTES*', \FFI::addr($user))[0]);
        $list = $advapi32->cast('TOKEN_GROUPS*', \FFI::addr($groups));
        // @phpstan-ignore property.nonObject (a pointer FFI\CData indexes to its struct)
        $count = $list[0]->GroupCount;
        // @phpstan-ignore offsetAccess.nonOffsetAccessible, property.nonObject, argument.type (the first group's address, taken by reference)
        $first = $advapi32->cast('SID_AND_ATTRIBUTES*', \FFI::addr($list[0]->Groups[0]));
        $services = [];
        for ($index = 0; $index < (is_int($count) ? $count : 0); $index++) {
            $sid = self::sidAt($advapi32, $first[$index]);
            if (self::isServiceSid($sid)) {
                $services[] = $sid;
            }
        }

        return ['user' => $userSid, 'services' => $services];
    }

    /** One `GetTokenInformation` answer in a buffer of the size it asked for, or null. */
    private static function information(\FFI $advapi32, #[\SensitiveParameter] \FFI\CData $token, int $class): ?\FFI\CData
    {
        $needed = $advapi32->new('uint32_t');
        $handle = $advapi32->cast('void*', $token);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        @$advapi32->GetTokenInformation($handle, $class, null, 0, \FFI::addr($needed));
        // @phpstan-ignore property.notFound (a scalar FFI\CData exposes its value as cdata)
        $size = $needed->cdata;
        if (!is_int($size) || $size <= 0) {
            return null;
        }
        $buffer = $advapi32->new('uint8_t[' . $size . ']');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        if (@$advapi32->GetTokenInformation($handle, $class, \FFI::addr($buffer), $size, \FFI::addr($needed)) === 0) {
            return null;
        }

        return $buffer;
    }

    /** The SID bytes one `SID_AND_ATTRIBUTES` names. */
    private static function sidAt(\FFI $advapi32, mixed $entry): string
    {
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $sid = $entry instanceof \FFI\CData ? $entry->Sid : null;
        if (!$sid instanceof \FFI\CData || \FFI::isNull($sid)) {
            return '';
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        $length = $advapi32->GetLengthSid($sid);

        return is_int($length) && $length > 0 ? \FFI::string($advapi32->cast('char*', $sid), $length) : '';
    }

    /** Whether SID bytes name a service identity, `S-1-5-80-...`. */
    public static function isServiceSid(string $sid): bool
    {
        if (strlen($sid) < 12 || ord($sid[0]) !== 1 || ord($sid[1]) < 1 || substr($sid, 2, 6) !== "\0\0\0\0\0\x05") {
            return false;
        }
        $first = unpack('V', substr($sid, 8, 4));

        return is_array($first) && ($first[1] ?? null) === 80;
    }

    /**
     * The iphlpapi, kernel32 and advapi32 bindings, created once per process, or null when FFI cannot load them.
     *
     * Every FFI call is `@`-suppressed as well as caught, as {@see \App\Core\Diagnostics\IpHelperTcpListeners} says why.
     *
     * @return array{iphlpapi: \FFI, kernel32: \FFI, advapi32: \FFI}|null
     */
    private static function bindings(): ?array
    {
        if (self::$bindings !== null) {
            return self::$bindings === false ? null : self::$bindings;
        }

        self::$bindings = false;
        if (!HostPlatform::current()->isWindows() || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            $bindings = [
                'iphlpapi' => @\FFI::cdef(
                    'uint32_t GetExtendedTcpTable(void *pTcpTable, uint32_t *pdwSize, int bOrder, uint32_t ulAf, int TableClass, uint32_t Reserved);',
                    'iphlpapi.dll',
                ),
                'kernel32' => @\FFI::cdef(
                    'void *OpenProcess(uint32_t dwDesiredAccess, int bInheritHandle, uint32_t dwProcessId);
                     int CloseHandle(void *hObject);
                     void *GetCurrentProcess(void);',
                    'kernel32.dll',
                ),
                'advapi32' => @\FFI::cdef(
                    'typedef void *HANDLE;
                     typedef struct { void *Sid; uint32_t Attributes; } SID_AND_ATTRIBUTES;
                     typedef struct { uint32_t GroupCount; SID_AND_ATTRIBUTES Groups[1]; } TOKEN_GROUPS;
                     int OpenProcessToken(void *ProcessHandle, uint32_t DesiredAccess, HANDLE *TokenHandle);
                     int GetTokenInformation(void *TokenHandle, int TokenInformationClass, void *TokenInformation, uint32_t TokenInformationLength, uint32_t *ReturnLength);
                     uint32_t GetLengthSid(void *pSid);',
                    'advapi32.dll',
                ),
            ];
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }

        self::$bindings = $bindings;

        return $bindings;
    }
}
