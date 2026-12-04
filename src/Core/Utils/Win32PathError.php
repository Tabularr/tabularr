<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The Win32 error a path fails to open with, read through ntdll over FFI.
 *
 * PHP on Windows reports every failed open as "No such file or directory". Measured on Windows
 * 11 on 2026-11-11, a deleted folder, a missing share, a missing host, a refused account and a
 * server that dropped every packet all read that way, while `GetFileAttributesW` answered 2,
 * 67, 53, 5 and 53. The code is what tells a file that is gone from storage that is away.
 *
 * The code comes from one call. `NtQueryAttributesFile`, which `GetFileAttributesW` wraps,
 * returns its status, and `RtlNtStatusToDosError` maps that status to the Win32 code as
 * `GetFileAttributesW` does before it sets the thread's last error. Reading `GetLastError` in
 * a second FFI call would let anything PHP runs between the two calls replace it. A relative
 * path, which the NT call cannot take, is still asked the two-call way.
 *
 * Each library is declared once for the process. PHP's FFI remembers, at each struct field
 * assignment in the code, the struct type and the field it last resolved. A scope declared per
 * call frees its types when the call returns, and a later call's type can be built at the freed
 * address while its fields land elsewhere. The remembered field then belongs to freed memory, and
 * the assignment writes the wrong field or fails. A full test run on 2026-11-11 met it as
 * "Object of class FFI\CData could not be converted to int" on `ObjectName`.
 *
 * Everything here is best-effort. A missing FFI extension, `ffi.enable` left at its preload
 * default under a web worker, or a system library that will not load answers null, and the
 * caller carries on without the code. Every FFI call is `@`-suppressed as well as wrapped in a
 * catch, for the reason {@see \App\Core\Diagnostics\FilesystemTypeReader} gives.
 */
final class Win32PathError
{
    /** `GetFileAttributesW`'s answer for a path it could not read. */
    private const int INVALID_FILE_ATTRIBUTES = 0xFFFFFFFF;

    private const string DECLARATIONS = 'uint32_t GetFileAttributesW(const void *n); uint32_t GetLastError(void);'
        . ' int MultiByteToWideChar(uint32_t cp, uint32_t f, const char *s, int n, void *w, int wn);';

    private const string NT_DECLARATIONS = 'typedef struct { uint16_t Length; uint16_t MaximumLength; void *Buffer; } UNICODE_STRING;'
        . ' typedef struct { uint32_t Length; void *RootDirectory; UNICODE_STRING *ObjectName; uint32_t Attributes;'
        . ' void *SecurityDescriptor; void *SecurityQualityOfService; } OBJECT_ATTRIBUTES;'
        . ' typedef struct { int64_t CreationTime; int64_t LastAccessTime; int64_t LastWriteTime; int64_t ChangeTime;'
        . ' uint32_t FileAttributes; } FILE_BASIC_INFORMATION;'
        . ' int32_t NtQueryAttributesFile(OBJECT_ATTRIBUTES *a, FILE_BASIC_INFORMATION *i);'
        . ' uint32_t RtlNtStatusToDosError(int32_t s);';

    /** Win32 names a path case-insensitively, so the NT call is asked the same way. */
    private const int OBJ_CASE_INSENSITIVE = 0x40;

    /** The most bytes a `UNICODE_STRING` holds. */
    private const int UNICODE_STRING_MAX_BYTES = 0xFFFE;

    /** UTF-8, the encoding PHP hands paths in. */
    private const int CP_UTF8 = 65001;

    /** The ntdll scope, false once it failed to load in this process. */
    private static \FFI|false|null $ntdll = null;

    /** The kernel32 scope, false once it failed to load in this process. */
    private static \FFI|false|null $kernel32 = null;

    /** The error opening `$path` fails with, 0 when it opens, or null when FFI cannot ask. */
    public static function codeOf(string $path): ?int
    {
        if (!extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        $native = self::nativePath($path);
        if (!str_starts_with($native, '\\\\?\\')) {
            return self::lastErrorOf($native);
        }

        try {
            $ntdll = self::ntdll();
            if ($ntdll === null) {
                return null;
            }
            $utf16 = mb_convert_encoding('\\??\\' . substr($native, 4), 'UTF-16LE', 'UTF-8');
            if (!is_string($utf16) || $utf16 === '' || strlen($utf16) > self::UNICODE_STRING_MAX_BYTES) {
                return null;
            }
            $bytes = strlen($utf16);
            $buffer = @$ntdll->new('uint8_t[' . $bytes . ']');
            @\FFI::memcpy($buffer, $utf16, $bytes);
            $name = @$ntdll->new('UNICODE_STRING');
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $name->Length = $bytes;
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $name->MaximumLength = $bytes;
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $name->Buffer = @$ntdll->cast('void *', \FFI::addr($buffer));
            $attributes = @$ntdll->new('OBJECT_ATTRIBUTES');
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $attributes->Length = \FFI::sizeof($attributes);
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $attributes->ObjectName = @\FFI::addr($name);
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $attributes->Attributes = self::OBJ_CASE_INSENSITIVE;
            $information = @$ntdll->new('FILE_BASIC_INFORMATION');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            $status = @$ntdll->NtQueryAttributesFile(\FFI::addr($attributes), \FFI::addr($information));
            if (!is_int($status)) {
                return null;
            }
            if ($status >= 0) {
                return 0;
            }
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            $code = @$ntdll->RtlNtStatusToDosError($status);

            return is_int($code) ? $code : null;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach ntdll has no code to give, and the caller
            // judges the path as it did before this existed.
            return null;
        }
    }

    /**
     * The error for a relative path, from `GetFileAttributesW` and then `GetLastError` in a
     * second FFI call, which is the one way to ask Win32 to resolve it against the working folder.
     */
    private static function lastErrorOf(string $native): ?int
    {
        try {
            $kernel32 = self::kernel32();
            if ($kernel32 === null) {
                return null;
            }
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            $units = @$kernel32->MultiByteToWideChar(self::CP_UTF8, 0, $native, -1, null, 0);
            if (!is_int($units) || $units <= 0) {
                return null;
            }
            $wide = @$kernel32->new('uint16_t[' . $units . ']');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            @$kernel32->MultiByteToWideChar(self::CP_UTF8, 0, $native, -1, $wide, $units);
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            $attributes = @$kernel32->GetFileAttributesW($wide);
            if ($attributes !== self::INVALID_FILE_ATTRIBUTES) {
                return 0;
            }
            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            $code = @$kernel32->GetLastError();

            return is_int($code) ? $code : null;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return null;
        }
    }

    /** The ntdll scope for the process, declared on first use. */
    private static function ntdll(): ?\FFI
    {
        if (self::$ntdll === null) {
            try {
                self::$ntdll = @\FFI::cdef(self::NT_DECLARATIONS, 'ntdll.dll');
                // @phpstan-ignore catch.swallowedException
            } catch (\Throwable) {
                // A process whose FFI cannot reach ntdll cannot later, so it asks once.
                self::$ntdll = false;
            }
        }

        return self::$ntdll === false ? null : self::$ntdll;
    }

    /** The kernel32 scope for the process, declared on first use. */
    private static function kernel32(): ?\FFI
    {
        if (self::$kernel32 === null) {
            try {
                self::$kernel32 = @\FFI::cdef(self::DECLARATIONS, 'kernel32.dll');
                // @phpstan-ignore catch.swallowedException
            } catch (\Throwable) {
                // A process whose FFI cannot reach kernel32 cannot later, so it asks once.
                self::$kernel32 = false;
            }
        }

        return self::$kernel32 === false ? null : self::$kernel32;
    }

    /**
     * The spelling Win32 opens past `MAX_PATH`: `\\?\UNC\server\share\...` for a share and
     * `\\?\C:\...` for a drive. `//./UNC/` and `//?/` spellings become the same, and a relative
     * path is left as it is, because the prefix turns off the resolution it needs.
     */
    public static function nativePath(string $path): string
    {
        $native = str_replace('/', '\\', $path);
        foreach (['\\\\?\\', '\\\\.\\'] as $prefix) {
            if (str_starts_with($native, $prefix)) {
                return '\\\\?\\' . substr($native, strlen($prefix));
            }
        }
        if (str_starts_with($native, '\\\\')) {
            return '\\\\?\\UNC\\' . substr($native, 2);
        }
        if (preg_match('/^[A-Za-z]:\\\\/', $native) === 1) {
            return '\\\\?\\' . $native;
        }

        return $native;
    }
}
