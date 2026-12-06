<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

use App\Core\Files\SameFile;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Nfo\Writing\NfoMark;

/**
 * Opens one NFO file, reads at most {@see NfoLimits::FILE_BYTES} of it, and parses them.
 *
 * Only a regular file is read. It is opened without blocking and judged by its own handle, so a
 * named pipe or a device under an NFO file's name, or put there after a check of the path, is
 * refused and never waited for. The path's own entry is read before the open, and the open handle
 * must be the file it named, so a link swapped in between is refused. A file that changed while
 * it was read is a failure, and the next scan reads it, and so is one whose path names another
 * size once the bytes are read.
 */
class NfoFileReader
{
    private const int FILE_TYPE = 0o170000;

    private const int REGULAR_FILE = 0o100000;

    private const int LINK = 0o120000;

    /**
     * @param (\Closure(string): (string|false|null))|null $target The file a link leads to, or false
     *        or null for one that is not read. Null reads no link.
     * @param string $installation The installation that reads it, whose own file it may be. '' owns none.
     * @param bool $keepBytes Whether the reading keeps the bytes it read.
     * @param string $place The installation's home, whose earlier installation's file is its own too.
     * @return Result<NfoReading>
     */
    public function read(string $path, ?\Closure $target = null, string $installation = '', bool $keepBytes = false, string $place = ''): Result
    {
        // A name PHP would read as an address, and one it refuses to open, is no file's.
        if (preg_match('~^(?:/|[A-Za-z]:[/\x5C]|\x5C\x5C)~', $path) !== 1 || str_contains($path, "\0")) {
            return self::failure('Not the full path of an NFO file: ' . $path);
        }

        $named = $this->named($path);
        if (is_array($named) && ($named['mode'] & self::FILE_TYPE) === self::LINK) {
            $path = $target === null ? $path : $target($path);
            if (!is_string($path)) {
                return self::failure('The NFO file is a link that is not read.')->withFailureReason($path === false ? NfoReadRefusal::LinkLeadsOut : NfoReadRefusal::Unknown);
            }
            $named = $this->named($path);
        }

        error_clear_last();
        $handle = $this->open($path);
        if ($handle === false) {
            return self::failure('Could not open the NFO file: ' . $path . self::lastError());
        }

        $result = self::readHandle($handle, $path, $named, $installation, $keepBytes, $place);
        fclose($handle);
        if ($result->isFailure() || $result->getValue()->hash === null) {
            return $result;
        }
        // A Windows client of a Samba share whose server changed the file itself hands the old bytes
        // to a handle that agrees with them, while the path already names the new size.
        $now = $this->named($path);

        return is_array($now) && ($now['size'] ?? null) === $result->getValue()->size
            ? $result
            : self::failure('The NFO file changed while it was read: ' . $path);
    }

    /** @return array<array-key, int>|false the path's own entry, which is the link's for a link */
    protected function named(string $path)
    {
        clearstatcache();

        return @lstat(WindowsLongPath::forPhp($path));
    }

    /** @return resource|false */
    protected function open(string $path)
    {
        return @fopen(WindowsLongPath::forPhp($path), 'rbn');
    }

    /**
     * @param resource $handle
     * @param array<array-key, int>|false $named
     * @return Result<NfoReading>
     */
    private static function readHandle($handle, string $path, array|false $named, string $installation, bool $keepBytes, string $place): Result
    {
        $before = fstat($handle);
        if ($before === false) {
            return self::failure('Could not read the size of the NFO file: ' . $path);
        }
        if (($before['mode'] & self::FILE_TYPE) !== self::REGULAR_FILE) {
            return self::failure('Not a regular file, so it was not read as an NFO file: ' . $path);
        }
        if ($named === false || !SameFile::isRegular($before, $named)) {
            return self::failure('The NFO file was replaced while it was opened: ' . $path);
        }
        if ($before['size'] > NfoLimits::FILE_BYTES) {
            return self::success(new NfoReading(NfoDocument::tooLarge(), $before['size'], $before['mtime'], null), $path);
        }

        // A file of the kernel's own, such as one a link to `/proc` names, says it is empty.
        $bytes = $before['size'] === 0 ? '' : self::bytes($handle);
        if ($bytes === null) {
            return self::failure('Could not read the NFO file: ' . $path . self::lastError());
        }
        $after = fstat($handle);
        if ($after === false || strlen($bytes) !== $before['size'] || $after['size'] !== $before['size'] || $after['mtime'] !== $before['mtime']) {
            return self::failure('The NFO file changed while it was read: ' . $path);
        }

        return self::success(
            new NfoReading(NfoParser::parse($bytes), $before['size'], $before['mtime'], hash('xxh128', $bytes, true), NfoMark::holds($bytes, $installation, $place), $keepBytes ? $bytes : null),
            $path,
        );
    }

    /**
     * The file's bytes, at most one more than the limit, or null when the read failed.
     *
     * @param resource $handle
     */
    private static function bytes($handle): ?string
    {
        error_clear_last();
        $bytes = '';
        while (strlen($bytes) <= NfoLimits::FILE_BYTES && !feof($handle)) {
            $chunk = @fread($handle, 65_536);
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /** @return Result<NfoReading> */
    private static function success(NfoReading $reading, string $path): Result
    {
        return Result::successWithObject($reading, 'Read the NFO file: ' . LogText::path($path), LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::fileSystemFailure($message, LogLevel::Notice);
    }

    private static function lastError(): string
    {
        $error = error_get_last();

        return $error === null ? '' : ' (' . $error['message'] . ')';
    }
}
