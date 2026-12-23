<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * What a cue sheet says of the audio files it describes: for each `FILE` line, the file's name and
 * its tracks in their order, with each track's number and title, and the disc the sheet names in
 * `REM DISCNUMBER`.
 *
 * A whole album ripped to one file, `Album.flac` with `Album.cue` beside it, holds every track of the
 * album, and the cue sheet is where each track starts. Rippers write the sheet in UTF-8, with or
 * without its byte order mark, or in the Windows code page of the person who ripped it, so text that
 * is not UTF-8 is read as Windows-1252. A sheet often names the file the rip was made to, such as
 * `CDImage.wav`, after the file was encoded again to another container, so
 * {@see self::fileFor()} matches a sheet's file by its name, then by its name with another
 * extension, then by the sheet's own name, as players do. A sheet written on Windows can hold a path
 * with backslashes, and a name on Linux or a Mac can hold a backslash itself, so the name is kept
 * whole and what follows its last backslash is tried after it.
 */
final readonly class CueSheet
{
    /** The largest cue sheet read, far above the few kilobytes of a sheet of a hundred tracks. */
    public const int MAX_BYTES = 1_048_576;

    /**
     * @param list<array{name: string, tracks: list<array{number: int, title: ?string}>}> $files
     */
    private function __construct(
        public int $disc,
        public array $files,
    ) {}

    /** @return Result<self> */
    public static function read(string $path): Result
    {
        $bytes = FileRead::contents($path, self::MAX_BYTES);
        if ($bytes->isFailure()) {
            return $bytes;
        }

        return Result::successWithObject(self::parse($bytes->getValue()), 'Cue sheet read.', LogLevel::Debug);
    }

    public static function parse(string $text): self
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $disc = 1;
        /** @var list<string> $names */
        $names = [];
        /** @var list<list<array{number: int, title: ?string}>> $tracks */
        $tracks = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            $last = count($names) - 1;
            if (preg_match('/^REM\s+DISCNUMBER\s+(\d+)/i', $line, $match) === 1) {
                $disc = max(1, (int) $match[1]);
            } elseif (preg_match('/^FILE\s+(?:"(.*)"|(\S+))(?:\s+\S+)?$/i', $line, $match) === 1) {
                $name = self::after('/', $match[1] !== '' ? $match[1] : ($match[2] ?? ''));
                if ($name !== '') {
                    $names[] = $name;
                    $tracks[] = [];
                }
            } elseif ($last >= 0 && preg_match('/^TRACK\s+(\d+)\s+AUDIO/i', $line, $match) === 1) {
                $tracks[$last][] = ['number' => (int) $match[1], 'title' => null];
            } elseif ($last >= 0 && $tracks[$last] !== [] && preg_match('/^TITLE\s+(?:"(.*)"|(.+))$/i', $line, $match) === 1) {
                $title = trim($match[1] !== '' ? $match[1] : ($match[2] ?? ''));
                $at = count($tracks[$last]) - 1;
                $tracks[$last][$at] = ['number' => $tracks[$last][$at]['number'], 'title' => $title === '' ? null : $title];
            }
        }
        $files = [];
        foreach ($names as $index => $name) {
            $files[] = ['name' => $name, 'tracks' => $tracks[$index] ?? []];
        }

        return new self($disc, $files);
    }

    /**
     * The tracks of the sheet's file that is `$audioName`, the name of an audio file beside the
     * sheet, or null where the sheet names no such file: a file of that name, else of that name with
     * another extension, each tried as the whole name and then as what follows its last backslash,
     * else the one file of a sheet whose own name `$sheetName` has the same name
     * without its extension. `$key` gives the key a name is compared by in its folder, so a folder
     * that ignores letter case matches in any case.
     *
     * @param \Closure(string): string $key
     * @return list<array{number: int, title: ?string}>|null
     */
    public function fileFor(string $audioName, string $sheetName, \Closure $key): ?array
    {
        $whole = static fn(string $name): string => $name;
        $cut = static fn(string $name): string => self::after('\\', $name);
        $stem = static fn(string $name): string => preg_replace('/(?<=.)\.[^.]*$/s', '', $name) ?? $name;
        foreach ([[$whole, $whole], [$cut, $whole], [$whole, $stem], [$cut, $stem]] as [$named, $part]) {
            foreach ($this->files as $file) {
                if ($key($part($named($file['name']))) === $key($part($audioName))) {
                    return $file['tracks'];
                }
            }
        }
        if (count($this->files) === 1 && $key($stem($sheetName)) === $key($stem($audioName))) {
            return $this->files[0]['tracks'];
        }

        return null;
    }

    /** What follows the last `$separator` of this text, or the whole text without one. */
    private static function after(string $separator, string $text): string
    {
        $at = strrpos($text, $separator);

        return $at === false ? $text : substr($text, $at + 1);
    }
}
