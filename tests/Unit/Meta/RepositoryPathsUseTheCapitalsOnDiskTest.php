<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A file of the repository that names another one spells it with the capitals the disk has.
 *
 * Windows and macOS open `tests/fixtures/x.json` when the folder is `tests/Fixtures`, and Linux does
 * not, so a name in other capitals works for its author and fails on GitHub's checks and on a
 * server. The disk's spelling is read from `git ls-files`, because it is the one a Linux checkout gets.
 *
 * Three ways to name a file are read: a path from the repository's root, such as `tests/Fixtures/Hls`;
 * a path from the naming file's own folder, as `__DIR__ . '/../x'`, `resolve(__dirname, "../x")`, and
 * an import write it; and the end of a path, such as `Hls/open-gop.ts`, when it names a whole file.
 * A web address such as `/api/v1` is none of them, because it is no path from the root and has no
 * file at its end. A name put together at run time is not seen here, only on Linux.
 */
final class RepositoryPathsUseTheCapitalsOnDiskTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The files whose text names other files. */
    private const string READ = '/\.(?:php|js|mjs|cjs|ts|json|neon|xml|dist|ya?ml|md|sh|ps1|py|css|toml|rs|iss|Containerfile)$|(?:^|\/)Dockerfile$/';

    /** A run of folder and file names with at least one slash between them. */
    private const string PATH = '~(?:\.{0,2}/)?[A-Za-z0-9_@.\-]+(?:/[A-Za-z0-9_@.\-]+)+|\.{1,2}/[A-Za-z0-9_@.\-]+~';

    /**
     * What stands before a path that starts in the folder of the file that names it. A test that
     * quotes another file's `include __DIR__` in a string names that file's folder, not its own.
     */
    private const string FROM_OWN_FOLDER = '~(?:(?<!"include )__DIR__\s*\.\s*|__dirname,\s*)[\'"]$|(?:\bfrom\s+|\bimport\s*\(?\s*|\bnew URL\(\s*)[\'"]$~';

    /** Below this many files the list is not the repository's, and a pass would mean nothing. */
    private const int TRACKED_FLOOR = 4000;

    /** This file spells paths wrongly in order to test itself. */
    private const string SELF = 'tests/Unit/Meta/RepositoryPathsUseTheCapitalsOnDiskTest.php';

    public function testEveryPathIsSpelledAsItIsOnTheDisk(): void
    {
        $tracked = self::trackedFiles();
        self::assertGreaterThan(self::TRACKED_FLOOR, count($tracked), 'git ls-files returned only ' . count($tracked) . ' paths.');

        $names = self::names($tracked);
        $read = 0;
        $offenders = [];
        foreach ($tracked as $file) {
            if ($file === self::SELF || preg_match(self::READ, $file) !== 1) {
                continue;
            }
            $text = @file_get_contents(self::ROOT . '/' . $file);
            if ($text === false) {
                continue;
            }
            $read++;
            foreach (self::misspelled($file, $text, $names) as $offender) {
                $offenders[] = $offender;
            }
        }

        self::assertGreaterThan(self::TRACKED_FLOOR, $read, 'Too few files were read for a pass to mean anything.');
        self::assertSame([], $offenders, "Linux does not find these, because the disk spells them in other capitals:\n" . implode("\n", $offenders));
    }

    #[DataProvider('texts')]
    public function testAPathInOtherCapitalsIsFound(string $text, ?string $onDisk): void
    {
        $names = self::names(['tests/Fixtures/Hls/open-gop.ts', 'tests/js/a.test.js', 'src/Web/Api/V1/Users.php', 'src/Subtitles/Speech/Reader.php', 'docs/API.md']);

        self::assertSame(
            $onDisk === null ? [] : ['tests/js/a.test.js:2: ' . $onDisk],
            self::misspelled('tests/js/a.test.js', "first line\n" . $text, $names),
        );
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function texts(): iterable
    {
        yield 'a folder beside the file' => ['resolve(__dirname, "../fixtures/Hls", name)', '../fixtures/Hls is tests/Fixtures'];
        yield 'from the folder of a PHP file' => ["__DIR__ . '/../fixtures/hls'", '/../fixtures/hls is tests/Fixtures'];
        yield 'from the root' => ["ROOT . '/tests/fixtures/new.json'", '/tests/fixtures/new.json is tests/Fixtures'];
        yield 'the end of a path' => ["FIXTURES . '/hls/open-gop.ts'", '/hls/open-gop.ts is Hls/open-gop.ts'];
        yield 'in a comment' => ['See docs/Api.md.', 'docs/Api.md is docs/API.md'];
        yield 'spelled as the disk' => ['resolve(__dirname, "../Fixtures/Hls") and docs/API.md.', null];
        yield 'a web address' => ['fetch("/api/v1/users") and "/subtitles/speech"', null];
        yield 'a file that does not exist' => ['tests/other/x.json', null];
    }

    /**
     * Each path of a text that the disk has in other capitals only, with its line and the disk's spelling.
     *
     * @param array{paths: array<string,true>, folded: array<string,string>, ends: array<string,true>, foldedEnds: array<string,string>} $names
     * @return list<string>
     */
    private static function misspelled(string $file, string $text, array $names): array
    {
        $found = [];
        preg_match_all(self::PATH, $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$path, $offset]) {
            $path = rtrim($path, '.');
            $before = substr($text, max(0, $offset - 40), min(40, $offset));
            $own = preg_match(self::FROM_OWN_FOLDER, $before) === 1;
            $onDisk = $own
                ? self::otherwiseSpelled(self::normal(dirname($file) . '/' . $path), $names)
                : self::otherwiseSpelled(self::normal($path), $names) ?? self::endOtherwiseSpelled(self::normal($path), $names);
            if ($onDisk !== null) {
                $found[] = $file . ':' . (substr_count($text, "\n", 0, $offset) + 1) . ': ' . $path . ' is ' . $onDisk;
            }
        }

        return $found;
    }

    /**
     * The first folder or file along a path from the root that the disk has in other capitals only, or null.
     *
     * One name alone is a word as often as a folder, so the answer names at least two.
     *
     * @param array{paths: array<string,true>, folded: array<string,string>, ends: array<string,true>, foldedEnds: array<string,string>} $names
     */
    private static function otherwiseSpelled(string $path, array $names): ?string
    {
        $prefix = '';
        foreach (explode('/', $path) as $name) {
            $prefix .= ($prefix === '' ? '' : '/') . $name;
            if (isset($names['paths'][$prefix])) {
                continue;
            }
            if (!isset($names['folded'][strtolower($prefix)])) {
                return null;
            }
            if (str_contains($prefix, '/')) {
                return $names['folded'][strtolower($prefix)];
            }
        }

        return null;
    }

    /**
     * The file whose path ends in this one when it does so in other capitals only, or null.
     *
     * @param array{paths: array<string,true>, folded: array<string,string>, ends: array<string,true>, foldedEnds: array<string,string>} $names
     */
    private static function endOtherwiseSpelled(string $path, array $names): ?string
    {
        return isset($names['ends'][$path]) ? null : $names['foldedEnds'][strtolower($path)] ?? null;
    }

    /** A path without its empty, `.`, and `..` parts, where `..` takes back the folder before it. */
    private static function normal(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    /**
     * Every folder and file from the root, and every end of a file's path that holds a folder and an extension.
     *
     * @param list<string> $tracked
     * @return array{paths: array<string,true>, folded: array<string,string>, ends: array<string,true>, foldedEnds: array<string,string>}
     */
    private static function names(array $tracked): array
    {
        $paths = [];
        $folded = [];
        $ends = [];
        $foldedEnds = [];
        foreach ($tracked as $file) {
            $parts = explode('/', $file);
            for ($count = count($parts); $count > 0; $count--) {
                $path = implode('/', array_slice($parts, 0, $count));
                if (isset($paths[$path])) {
                    break;
                }
                $paths[$path] = true;
                $folded[strtolower($path)] = $path;
            }
            if (!str_contains($parts[count($parts) - 1], '.')) {
                continue;
            }
            for ($from = 0; $from < count($parts) - 1; $from++) {
                $end = implode('/', array_slice($parts, $from));
                $ends[$end] = true;
                $foldedEnds[strtolower($end)] = $end;
            }
        }

        return ['paths' => $paths, 'folded' => $folded, 'ends' => $ends, 'foldedEnds' => $foldedEnds];
    }

    /** @return list<string> */
    private static function trackedFiles(): array
    {
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg((string) realpath(self::ROOT)) . ' -c core.quotePath=false ls-files 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));

        return $output;
    }
}
