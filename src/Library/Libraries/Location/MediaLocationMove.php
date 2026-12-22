<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;

/**
 * One media location change: every stored path at or under `$oldPrefix` moves to the same
 * tail under `$newPrefix`. Both prefixes are in {@see PathNormalizer::normalize()} form, so
 * a drive root reads `Z:` and joins its tail as `Z:/tail`.
 *
 * `$libraryId` scopes the move to one library, and 0 moves every library under the old
 * prefix. A scoped move is refused when the old prefix covers another library's path.
 *
 * The match is byte-wise and case-sensitive, the same test the stored paths and
 * {@see PathNormalizer::prefixRange()} use. docs/PATHS.md "Change Media Location" is the design.
 */
final readonly class MediaLocationMove
{
    private function __construct(
        public string $oldPrefix,
        public string $newPrefix,
        public int    $libraryId,
    ) {}

    /**
     * The move two typed paths describe, or the reason they describe none. Each is trimmed,
     * normalized and must be absolute, and the two may not overlap, because a rewrite would
     * then match its own output.
     *
     * @return Result<self>
     */
    public static function fromInput(string $oldPrefix, string $newPrefix, int $libraryId = 0): Result
    {
        $old = PathNormalizer::normalize(trim($oldPrefix));
        $new = PathNormalizer::normalize(trim($newPrefix));
        if ($old === '' || $new === '') {
            return self::refuse('Both the current location and the new location are required, and neither may be a filesystem root such as /.');
        }
        if (!PathNormalizer::isAbsolute($old) || !PathNormalizer::isAbsolute($new)) {
            return self::refuse('Both locations must be absolute paths, such as /media/library or Z:/library.');
        }
        if (PathNormalizer::pathsOverlap($old, $new)) {
            return self::refuse(sprintf('The new location %s overlaps the current location %s. Choose a location outside it.', $new, $old));
        }

        if ($libraryId < 0) {
            return self::refuse('The library the move is scoped to is not valid.');
        }

        return Result::successWithObject(new self($old, $new, $libraryId), 'Media location move validated.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The path this move gives `$path`, or null when `$path` lies outside the old prefix.
     * A path is normalized first, so a config value spelled with backslashes still matches.
     */
    public function rewrite(string $path): ?string
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === $this->oldPrefix) {
            return $this->newPrefix;
        }
        if ($normalized === '' || !str_starts_with($normalized, $this->oldPrefix . '/')) {
            return null;
        }

        return $this->newPrefix . substr($normalized, strlen($this->oldPrefix));
    }

    /**
     * The value this move gives a string a JSON column or an app setting stores, or null when
     * it lies outside the old prefix. A value spelled in the stored form keeps its tail byte
     * for byte, so the backslash of a regular expression such as `.*\.mkv` and a trailing slash
     * survive. A value spelled with backslashes is a Windows path and moves as {@see rewrite()}.
     */
    public function rewriteStored(string $value): ?string
    {
        if ($value === $this->oldPrefix) {
            return $this->newPrefix;
        }
        if (str_starts_with($value, $this->oldPrefix . '/')) {
            return $this->newPrefix . substr($value, strlen($this->oldPrefix));
        }

        return $this->rewrite($value);
    }

    /**
     * The key this move gives a stored path key, a path in the spelling {@see PathNormalizer::onDiskKey()}
     * gives it, or null when the key lies outside the old prefix.
     */
    public function rewriteKey(string $key): ?string
    {
        $old = PathNormalizer::onDiskKey($this->oldPrefix);
        if ($key === $old) {
            return PathNormalizer::onDiskKey($this->newPrefix);
        }
        if ($old === '' || !str_starts_with($key, $old . '/')) {
            return null;
        }

        return PathNormalizer::onDiskKey($this->newPrefix) . substr($key, strlen($old));
    }

    /** Whether `$path` is the old prefix or lies under it. */
    public function covers(string $path): bool
    {
        return $this->rewrite($path) !== null;
    }

    /**
     * The 1-based character position where a stored path's tail starts, for SQLite's
     * `substr()`, which counts characters rather than bytes.
     */
    public function tailStart(): int
    {
        return mb_strlen($this->oldPrefix, 'UTF-8') + 1;
    }

    /**
     * The deepest folder every one of `$paths` is or lies under, or '' when they share only a
     * filesystem root or nothing. It is the old location the Change Media Location dialog
     * suggests, because it moves every library path at once.
     *
     * @param list<string> $paths
     */
    public static function sharedFolder(array $paths): string
    {
        $shared = null;
        foreach ($paths as $path) {
            $segments = explode('/', PathNormalizer::normalize($path));
            if ($shared === null) {
                $shared = $segments;
                continue;
            }
            $length = 0;
            while ($length < count($shared) && $length < count($segments) && $shared[$length] === $segments[$length]) {
                $length++;
            }
            $shared = array_slice($shared, 0, $length);
        }

        // A server name alone, `//server`, names no folder, so a share needs its share name.
        $folder = implode('/', $shared ?? []);
        if (trim($folder, '/') === ''
            || !PathNormalizer::isAbsolute($folder)
            || (str_starts_with($folder, '//') && substr_count($folder, '/') < 3)) {
            return '';
        }

        return $folder;
    }

    /** Whether the new prefix is a Windows path, where the 260-character limit and reserved names apply. */
    public function targetsWindows(): bool
    {
        return preg_match('#^[A-Za-z]:#', $this->newPrefix) === 1 || str_starts_with($this->newPrefix, '//');
    }

    /** @return Result<never> */
    private static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
