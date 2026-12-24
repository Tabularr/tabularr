<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Platform\HostPlatform;

/**
 * The full path of the program a process runs, or '' when the system does not say.
 *
 * The report of a held port names the program that holds it by this path, and it calls the program
 * another copy of Tabularr only when the path is in Tabularr's program folder, because any program
 * can be called frankenphp.
 *
 * Windows answers through `QueryFullProcessImageNameW` in kernel32 over FFI, for any process an
 * administrator may open, and with no FFI, as under `frankenphp php-cli` before its php.ini exists,
 * it answers ''. Linux answers from `/proc/<pid>/exe`, which root may read for every process and
 * any other account for its own. macOS answers '', so a test whose process numbers are made up asks
 * as macOS, and reads no program of the computer it runs on.
 *
 * Every FFI call is `@`-suppressed and wrapped in a catch, for the reason
 * {@see FilesystemTypeReader::ffiDriveType()} gives, because the port check runs before any logger
 * exists and a path it cannot learn only makes the report name the program less fully.
 */
final class ProcessImagePath
{
    /** `PROCESS_QUERY_LIMITED_INFORMATION`, the right that reading the image name needs. */
    private const int QUERY_LIMITED_INFORMATION = 0x1000;

    /** The longest path Windows gives, in UTF-16 code units. */
    private const int LONGEST_PATH = 32768;

    /** The kernel32 binding, false once this process has found it cannot be made. */
    private static \FFI|false|null $kernel32 = null;

    /** @param ?HostPlatform $platform The platform to ask as, or the running host when null. */
    public function __construct(private readonly ?HostPlatform $platform = null) {}

    public function of(int $pid): string
    {
        if ($pid <= 0) {
            return '';
        }

        return match ($this->platform ?? HostPlatform::current()) {
            HostPlatform::Windows => $this->windows($pid),
            HostPlatform::Linux, HostPlatform::Other => $this->linux($pid),
            default => '',
        };
    }

    /**
     * UTF-16 code units as UTF-8, with a surrogate pair as one character. It is written out rather
     * than left to mbstring or iconv, because the port check must run without them.
     *
     * @param list<int> $units
     */
    public static function fromUtf16(array $units): string
    {
        $text = '';
        $count = count($units);
        for ($i = 0; $i < $count; $i++) {
            $point = $units[$i];
            if ($point < 0 || $point > 0xFFFF) {
                continue;
            }
            if ($point >= 0xD800 && $point <= 0xDBFF && $i + 1 < $count && $units[$i + 1] >= 0xDC00 && $units[$i + 1] <= 0xDFFF) {
                $point = 0x10000 + (($point - 0xD800) << 10) + ($units[++$i] - 0xDC00);
            }
            $text .= match (true) {
                $point < 0x80 => chr($point & 0x7F),
                $point < 0x800 => chr(0xC0 | ($point >> 6)) . chr(0x80 | ($point & 0x3F)),
                $point < 0x10000 => chr(0xE0 | ($point >> 12)) . chr(0x80 | (($point >> 6) & 0x3F)) . chr(0x80 | ($point & 0x3F)),
                default => chr(0xF0 | (($point >> 18) & 0x07)) . chr(0x80 | (($point >> 12) & 0x3F)) . chr(0x80 | (($point >> 6) & 0x3F)) . chr(0x80 | ($point & 0x3F)),
            };
        }

        return $text;
    }

    private function linux(int $pid): string
    {
        $link = @readlink('/proc/' . $pid . '/exe');
        if (!is_string($link)) {
            return '';
        }

        // A program whose file was replaced since it started, as an upgrade replaces it, reads so.
        return (string) preg_replace('/ \(deleted\)$/', '', $link);
    }

    private function windows(int $pid): string
    {
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return '';
        }

        try {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            $process = @$kernel32->OpenProcess(self::QUERY_LIMITED_INFORMATION, 0, $pid);
            if (!$process instanceof \FFI\CData || \FFI::isNull($process)) {
                return '';
            }
            try {
                $buffer = @$kernel32->new('uint16_t[' . self::LONGEST_PATH . ']');
                // One element, so the call can write the length it read into it.
                $size = @$kernel32->new('uint32_t[1]');
                $size[0] = self::LONGEST_PATH;
                // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
                if (@$kernel32->QueryFullProcessImageNameW($process, 0, $buffer, $size) === 0) {
                    return '';
                }
                $length = $size[0];
                $units = [];
                for ($i = 0; $i < $length; $i++) {
                    $unit = $buffer[$i];
                    $units[] = is_int($unit) ? $unit : 0;
                }

                return self::fromUtf16($units);
            } finally {
                // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
                @$kernel32->CloseHandle($process);
            }
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process this account may not open, or a binding that misbehaves, has no path to tell.
            return '';
        }
    }

    private static function kernel32(): ?\FFI
    {
        if (self::$kernel32 !== null) {
            return self::$kernel32 === false ? null : self::$kernel32;
        }

        self::$kernel32 = false;
        if (!extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            self::$kernel32 = @\FFI::cdef(
                'typedef void *HANDLE;
                 HANDLE OpenProcess(uint32_t dwDesiredAccess, int32_t bInheritHandle, uint32_t dwProcessId);
                 int32_t QueryFullProcessImageNameW(HANDLE hProcess, uint32_t dwFlags, uint16_t *lpExeName, uint32_t *lpdwSize);
                 int32_t CloseHandle(HANDLE hObject);',
                'kernel32.dll',
            );
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach kernel32 names programs without their paths.
            return null;
        }

        return self::$kernel32;
    }
}
