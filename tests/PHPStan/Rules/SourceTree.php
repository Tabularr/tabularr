<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Utils\PathNormalizer;

/**
 * Places an analyzed file relative to the application source folder, or to any other
 * directory of the repository.
 *
 * A path matches from the repository root. A substring test such as `/src/` would also match
 * a checkout that sits inside a folder of that name, and put every file in scope.
 */
final class SourceTree
{
    /** The application source folder, relative to the repository root. */
    public const string DIRECTORY = 'src';

    private static ?string $repositoryRoot = null;

    private function __construct() {}

    /** The repository root these rules belong to, normalized. */
    public static function repositoryRoot(): string
    {
        if (self::$repositoryRoot === null) {
            $root = \dirname(__DIR__, 3);
            self::$repositoryRoot = PathNormalizer::normalize(realpath($root) ?: $root);
        }

        return self::$repositoryRoot;
    }

    /**
     * The path of `$file` below the source folder, or null when `$file` lies outside it.
     *
     * @param string|null $root A normalized repository root, the real one when null.
     */
    public static function relativePath(string $file, ?string $root = null): ?string
    {
        return self::pathBelow($file, self::DIRECTORY, $root);
    }

    /**
     * The path of `$file` below `$directory`, or null when `$file` lies outside it.
     *
     * @param string $directory A directory relative to the repository root, such as `bin`.
     *        Surrounding slashes and Windows separators are ignored.
     * @param string|null $root A normalized repository root, the real one when null.
     */
    public static function pathBelow(string $file, string $directory, ?string $root = null): ?string
    {
        $directory = trim(PathNormalizer::normalize($directory), '/');
        if ($directory === '') {
            return null;
        }
        $prefix = ($root ?? self::repositoryRoot()) . '/' . $directory . '/';
        $file = PathNormalizer::normalize($file);

        return str_starts_with($file, $prefix) ? substr($file, \strlen($prefix)) : null;
    }
}
