<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The smallest file that {@see \App\Core\Process\ExecutableSearch} will read as a real Windows
 * executable of a chosen kind.
 *
 * The thing under test is a header rather than a name. The tool search refuses a GUI build
 * sitting where a command-line tool should be, and the desktop MediaInfo installer ships a
 * `MediaInfo.exe` with the filename the CLI zip uses, so the only way to tell them apart without
 * running them is the PE `Subsystem` field. A test that planted the real thing would need a
 * 10 MB binary in the repository and would only pass on Windows. 182 bytes of header assert the
 * same rule everywhere.
 *
 * Everything not named below is zero filler. The probe reads four fields and no more, so a
 * fixture that satisfied a full PE parser would be pretending to prove something this one
 * already proves.
 */
final class PortableExecutable
{
    /** `IMAGE_SUBSYSTEM_WINDOWS_GUI`, a program that draws a window. */
    public const int SUBSYSTEM_GUI = 2;

    /** `IMAGE_SUBSYSTEM_WINDOWS_CUI`, a program that writes to stdout. Every tool we run. */
    public const int SUBSYSTEM_CONSOLE = 3;

    /** The DOS header is fixed at 64 bytes, and `e_lfanew` is its last field. */
    private const int PE_HEADER_OFFSET = 64;

    /**
     * Plant one, with the platform's executable extension, and return its canonical path.
     *
     * It mirrors what the neighboring `plant()` helpers do with an empty file, so a case can
     * swap one for the other and change nothing but the file's contents.
     */
    public static function plant(string $directory, string $name, int $subsystem): string
    {
        $path = $directory . DIRECTORY_SEPARATOR . $name
            . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');

        file_put_contents($path, self::bytes($subsystem));
        chmod($path, 0o755);

        return (string) realpath($path);
    }

    /** The header bytes alone, for a case that wants to write them somewhere else. */
    public static function bytes(int $subsystem): string
    {
        // 'MZ', 58 bytes of filler, then e_lfanew pointing just past this header.
        $dosHeader = 'MZ' . str_repeat("\0", 58) . pack('V', self::PE_HEADER_OFFSET);

        // PE32+ magic, then filler out to offset 68 of the optional header, where
        // Subsystem sits in both PE32 and PE32+.
        $optionalHeader = pack('v', 0x20B)
            . str_repeat("\0", 66)
            . pack('v', $subsystem)
            . str_repeat("\0", 24);

        return $dosHeader . "PE\0\0" . str_repeat("\0", 20) . $optionalHeader;
    }
}
