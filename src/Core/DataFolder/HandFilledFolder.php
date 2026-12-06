<?php

declare(strict_types=1);

namespace App\Core\DataFolder;

use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\PathNormalizer;

/**
 * A folder of the data root that the user fills by hand with programs the app runs.
 *
 * It lists the regular files at the top level, resolves a file name to its path, and reads or
 * fingerprints a file. A name holding a separator, `.` or `..`, a subfolder, and a link that
 * resolves outside the folder are refused. A file the app may not read is listed, and its read
 * says why. The class has no write, because the app never writes into such a folder.
 */
final class HandFilledFolder
{
    /** The hash a fingerprint is, as `hash()` names it. */
    public const string FINGERPRINT_ALGORITHM = 'sha256';

    /** Characters a file name never holds: both separators, a drive or stream colon, and NUL. */
    private const string PATH_CHARACTERS = "/\\:\0";

    /** @param string $directory The folder, normally an {@see \App\Config\AppDataRoot} path. */
    public function __construct(private readonly string $directory) {}

    /** The folder's path, as the page that lists it shows. */
    public function path(): string
    {
        return PathNormalizer::normalize($this->directory);
    }

    /**
     * The names of the regular files directly inside the folder, in byte order, with the ones
     * the app may not read. A missing folder lists nothing, and neither does any other entry
     * {@see resolve()} refuses.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $entries = @FolderListing::scan($this->directory);
        if ($entries === false) {
            return [];
        }

        $names = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $this->resolve($entry);
            if ($path->isSuccess() || $path->getSubtype() === ResultSubtype::FileSystemFailure) {
                $names[] = $entry;
            }
        }
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * The real path of the file named $name, or a failure naming the rule it breaks.
     *
     * Windows opens a file to name its real path, and refuses when the account has no access to
     * it at all. Such a file gets the failure of its read, and no path.
     *
     * @return Result<string>
     */
    public function resolve(string $name): Result
    {
        if ($name === '' || $name === '.' || $name === '..' || strpbrk($name, self::PATH_CHARACTERS) !== false) {
            return $this->refusal('"' . $name . '" is not the name of a file in ' . $this->path() . '.');
        }

        $folder = PathNormalizer::landingPath($this->directory);
        if ($folder === false || !is_dir($folder)) {
            return Result::fileNotFoundFailure('The folder ' . LogText::path($this->path()) . ' does not exist.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $path = PathNormalizer::join($folder, $name);
        if (!file_exists($path) && !is_link($path)) {
            return Result::fileNotFoundFailure('No file named ' . LogText::name($name) . ' is in ' . LogText::path($this->path()) . '.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Windows answers file_exists() for a dangling link with true, so a link is read as one.
        $real = PathNormalizer::landingPath($path);
        if ($real === false && !is_link($path) && file_exists($path)) {
            if (is_file($path) && !self::opens($path)) {
                return $this->unreadable($name);
            }
            return $this->refusal($name . ' leads to a place Tabularr cannot name.');
        }
        if ($real === false || !file_exists($real)) {
            return $this->refusal($name . ' is a link to a file that does not exist.');
        }
        if (!PathNormalizer::equalsOnDisk(dirname(PathNormalizer::normalize($real)), $folder)) {
            return $this->refusal($name . ' is a link to a file outside ' . $this->path() . '.');
        }
        if (is_dir($real)) {
            return $this->refusal($name . ' is a folder, and only a file directly inside ' . $this->path() . ' is read.');
        }
        if (!is_file($real)) {
            return $this->refusal($name . ' is not a regular file.');
        }

        return Result::successWithString(PathNormalizer::normalize($real), 'Resolved ' . LogText::name($name) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The file's contents and their fingerprint, read once so the two describe the same bytes.
     *
     * @return Result<HandFilledFile>
     */
    public function read(string $name): Result
    {
        $path = $this->resolve($name);
        if ($path->isFailure()) {
            return $path;
        }

        $contents = @file_get_contents($path->getValue());
        if ($contents === false) {
            return $this->unreadable($name);
        }

        return Result::successWithObject(
            new HandFilledFile($name, $path->getValue(), $contents, hash(self::FINGERPRINT_ALGORITHM, $contents)),
            'Read ' . LogText::name($name) . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The SHA-256 of the file named $name, in lowercase hexadecimal.
     *
     * @return Result<string>
     */
    public function fingerprint(string $name): Result
    {
        $path = $this->resolve($name);
        if ($path->isFailure()) {
            return $path;
        }

        $hash = @hash_file(self::FINGERPRINT_ALGORITHM, $path->getValue());
        if ($hash === false) {
            return $this->unreadable($name);
        }

        return Result::successWithString($hash, 'Fingerprinted ' . LogText::name($name) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether the file opens for reading, which its permissions decide. */
    private static function opens(string $path): bool
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            return false;
        }
        fclose($file);

        return true;
    }

    /**
     * The failure of a file the app may not read, the only file system failure of this class.
     *
     * @return Result<never>
     */
    private function unreadable(string $name): Result
    {
        return Result::fileSystemFailure('Could not read ' . LogText::name($name) . ' in ' . LogText::path($this->path()) . '.', LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
