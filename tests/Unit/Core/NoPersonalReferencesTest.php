<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Docs\PrivateNotes;

/**
 * The tree names roles and platforms, never one person or one machine.
 *
 * A comment that says "the owner's library" or "measured on this box" reads as a
 * personal project rather than an application, and the reader it is written for has
 * neither. The substitutions are in `DEPERSONALIZE_SPEC.md` in the private notes: the person
 * using the app is "the user", evidence measured somewhere becomes the platform it was
 * measured on, and a default with no UI is "developer-curated". Every number, date and
 * version in a measurement stays; only the attribution goes.
 *
 * The sweep is a 584-line diff nobody can review, so the wording cannot reach `master`.
 *
 * `\bowner\b` on its own is not banned. "the owner of the lock", "one owner per key"
 * and the `owner-only` file mode are ownership as a concept and stay. So does "the
 * author", meaning whoever wrote the code at hand.
 *
 * This file holds only the generic wording. The names, addresses and secrets it bans, the
 * identity strings named files may keep, and the paths a pattern does not apply to are in
 * {@see PRIVATE_LIST}, which `git archive` leaves out, so the test itself names no one. A path
 * a pattern skips is a file or a folder whose own record keeps what the pattern bans, such as
 * the figures of the changelog's old entries.
 *
 * Matching is a line at a time, so a phrase wrapped across a line break is invisible
 * here. The first sweep found 18 of those and fixed them by hand. A follow-up sweep
 * should join each line to its successor before matching.
 */
final class NoPersonalReferencesTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /**
     * Directories scanned, with the floor of files each must yield.
     *
     * The floors exist because {@see filesIn()} returns `[]` for a path it cannot resolve:
     * a renamed directory would empty the scan and this gate would report clean about a
     * tree it never opened. Set well under the real counts so ordinary churn never trips
     * them.
     */
    private const array SCANNED_DIRS = [
        'src' => 900,
        'bin' => 10,
        'web' => 150,
        'tools' => 15,
        'tests' => 1200,
        'deploy' => 40,
        'desktop' => 20,
        'docs' => 60,
        'site' => 25,
        'brand' => 5,
        'api' => 2,
        'examples' => 1,
        '.github' => 4,
        'presets' => 150,
        'feedback' => 20,
    ];

    /**
     * Files at the repository root that are scanned too, named one by one.
     *
     * A glob here would sweep in every generated and vendored file the root also holds, so
     * the list is explicit and a new root-level document has to be added to it. `.claude`
     * carries `launch.json` alone, and a checkout keeps its own untracked settings beside it.
     */
    private const array SCANNED_FILES = [
        'CHANGELOG.md',
        'CLAUDE.md',
        'AGENTS.md',
        'README.md',
        'CONTRIBUTING.md',
        'CODE_OF_CONDUCT.md',
        'SECURITY.md',
        'NOTICE',
        'eslint.config.mjs',
        'playwright.config.mjs',
        'stylelint.config.cjs',
        '.gitignore',
        '.gitattributes',
        'phpstan.neon',
        'phpunit.xml.dist',
        'Caddyfile.template',
        '.dockerignore',
        'composer.json',
        'package.json',
        'package-lock.json',
        'tsconfig.json',
        'vitest.config.js',
        '.php-cs-fixer.dist.php',
        '.claude/launch.json',
    ];

    /**
     * Text extensions, plus every extension-less file. `deploy/` carries its scripts and
     * packaging metadata without one (`control`, `postinst`, the git hooks), and those are
     * exactly the files the identity items live in.
     */
    private const array EXTENSIONS = [
        'php', 'js', 'mjs', 'ts', 'css', 'md', 'rs', 'sh', 'ps1', 'py', 'toml', 'json',
        'xml', 'ini', 'yaml', 'yml', 'html', 'txt', 'iss', 'cs', 'cmd', 'log', 'patch',
        'service', 'container', 'desktop', 'spec', 'template', 'manifest', 'policy', 'plist',
        'c', 'srt', 'nfo', 'csv', 'sql', 'svg', 'rb', 'neon', 'containerfile', 'htaccess',
        'install', 'lock',
    ];

    /**
     * Generic banned wording, matched a line at a time and case-insensitively.
     *
     * @var array<string, string>
     */
    private const array PATTERNS = [
        'owner' => '/\bthe owner\b|\bowner\'s\b|owner-curated|owner-configurable/i',
        'dev-box' => '/\bdev box\b|\bthis box\b|this project\'s( own)? dev box/i',
        'local-path' => '~(?:C:)?[/\\\\]home[/\\\\]administrator\b|C:[/\\\\]Users[/\\\\]Administrator|\bH:[/\\\\]~i',
    ];

    /**
     * The identifying patterns and their per-file exemptions, as `patterns` and `exemptText`.
     *
     * The list lives in the private notes, the sibling repository named after the main
     * checkout with `-private` appended. It is required whenever that repository exists, so
     * a moved or broken list fails the test rather than shrinking it to the generic rules. A
     * clone with no private notes beside it runs the generic rules alone.
     */
    private const string PRIVATE_LIST = 'personal-references.php';

    /**
     * This file has to spell every banned pattern out in order to ban it. The list of common
     * passwords is a third party's data, shipped unchanged, and a first name in it is a password.
     * Font Awesome's search terms are a third party's data too, which the solid catalog carries
     * as published, and a word in them such as christian is a search term.
     */
    private const array EXEMPT_FILES = [
        'tests/Unit/Core/NoPersonalReferencesTest.php',
        'src/Web/Security/CommonPasswords/Top304Thousand-probable-v2.txt',
        'tools/font-awesome-free-6.5.1-search-terms.json',
        'web/assets/js/app/font-awesome-solid-catalog.js',
    ];

    /** Build output. */
    private const array EXEMPT_DIRS = [
        'desktop/target/',
        'deploy/linux/dist/',
        // The macOS runtime the release keeps in these build folders is a binary whose bytes match by chance.
        'deploy/macos/dist/',
        'deploy/macos/build-cache/',
        'deploy/notices/dist/',
        'node_modules/',
        'site/vendor/',
        'site/build/',
    ];

    public function testTheTreeNamesNoPersonAndNoMachine(): void
    {
        [$patterns, $exemptText, $exemptPaths] = $this->rules();
        $offenders = $this->offenders($patterns, $exemptText, $exemptPaths);

        self::assertSame(
            [],
            $offenders,
            "The tree must not name one person or one machine — see DEPERSONALIZE_SPEC.md in the private notes.\n"
            . "\"the owner\" is \"the user\" when it means the person using the app, and the\n"
            . "platform when it introduces a measurement (\"measured on a Windows 10 host\").\n"
            . "Keep every number, date and version. Ownership of a lock, a row or a key is\n"
            . "not personal and needs no rewrite.\n  "
            . implode("\n  ", array_slice($offenders, 0, 40))
            . (count($offenders) > 40 ? sprintf("\n  ... and %d more", count($offenders) - 40) : ''),
        );
    }

    /**
     * A pattern that names a path does not apply to the file or to the folder's files, and it
     * still applies everywhere else, as the private list's figures skip only the changelog.
     */
    public function testAPatternSkipsOnlyThePathsItNames(): void
    {
        $patterns = ['changelog-title' => '/^# Changelog$/', 'other' => '/x/'];

        self::assertSame($patterns, self::patternsFor('CHANGELOG.md', $patterns, ['changelog-title' => ['docs/']]));
        self::assertSame(['other' => '/x/'], self::patternsFor('CHANGELOG.md', $patterns, ['changelog-title' => ['CHANGELOG.md']]));
        self::assertSame(['other' => '/x/'], self::patternsFor('docs/README.md', $patterns, ['changelog-title' => ['docs/']]));
        self::assertSame($patterns, self::patternsFor('docs-old/README.md', $patterns, ['changelog-title' => ['docs/']]), 'A folder names the files under it, not a sibling that shares its name.');
        self::assertSame([], $this->offenders(['changelog-title' => '/^# Changelog$/'], [], ['changelog-title' => ['CHANGELOG.md']]));
    }

    /**
     * Each path a pattern skips names a pattern of the list and a file or folder the scan reads,
     * so a renamed path or pattern fails rather than lingers.
     */
    public function testEachSkippedPathNamesAPatternAndAScannedPath(): void
    {
        [$patterns, , $exemptPaths] = $this->rules();
        if ($exemptPaths === []) {
            self::markTestSkipped('No pattern of the list skips a path.');
        }

        $problems = [];
        foreach ($exemptPaths as $name => $paths) {
            if (!isset($patterns[$name])) {
                $problems[] = $name . ': no pattern of the list has this name';
            }
            foreach ($paths as $path) {
                $scanned = str_ends_with($path, '/')
                    ? is_dir(self::REPO_ROOT . '/' . $path) && array_key_exists(explode('/', $path)[0], self::SCANNED_DIRS)
                    : is_file(self::REPO_ROOT . '/' . $path) && $this->isScanned($path);
                if (!$scanned) {
                    $problems[] = sprintf('%s: %s is not a file or folder the scan reads', $name, $path);
                }
            }
        }

        self::assertSame([], $problems, 'Fix the exempt paths in ' . self::PRIVATE_LIST . " in the private notes.\n  " . implode("\n  ", $problems));
    }

    /**
     * Every banned line the scan finds with these rules, as `path:line: pattern: text`.
     *
     * @param array<string, string> $patterns
     * @param array<string, list<string>> $exemptText
     * @param array<string, list<string>> $exemptPaths Each pattern's paths it does not apply to,
     *        a file, or a folder ending in `/`.
     * @return list<string>
     */
    private function offenders(array $patterns, array $exemptText, array $exemptPaths): array
    {
        $root = realpath(self::REPO_ROOT);
        self::assertNotFalse($root, 'repo root not resolvable');
        $offenders = [];

        foreach (self::SCANNED_DIRS as $dir => $floor) {
            $files = $this->filesIn(self::REPO_ROOT . '/' . $dir);

            self::assertGreaterThanOrEqual(
                $floor,
                count($files),
                sprintf(
                    'Only %d file(s) found under %s/ — expected at least %d. The scan has '
                    . 'collapsed, so this gate is no longer reading the tree it claims to '
                    . 'police. Fix the path before trusting a green run.',
                    count($files),
                    $dir,
                    $floor,
                ),
            );

            foreach ($files as $path) {
                $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
                if (in_array($relative, self::EXEMPT_FILES, true) || $this->inExemptDir($relative)) {
                    continue;
                }

                $source = file_get_contents($path);
                if ($source === false) {
                    continue;
                }

                foreach ($this->hitsIn($source, self::patternsFor($relative, $patterns, $exemptPaths), $exemptText[$relative] ?? []) as $hit) {
                    $offenders[] = $relative . ':' . $hit;
                }
            }
        }

        foreach (self::SCANNED_FILES as $relative) {
            $source = file_get_contents(self::REPO_ROOT . '/' . $relative);

            self::assertNotFalse(
                $source,
                sprintf(
                    '%s is listed as scanned but could not be read. A renamed or deleted '
                    . 'root file must leave this list, not be reported clean.',
                    $relative,
                ),
            );

            foreach ($this->hitsIn($source, self::patternsFor($relative, $patterns, $exemptPaths), $exemptText[$relative] ?? []) as $hit) {
                $offenders[] = $relative . ':' . $hit;
            }
        }

        return $offenders;
    }

    /**
     * The patterns that apply to the file at `$relative`: every one but those that name it or a
     * folder above it.
     *
     * @param array<string, string> $patterns
     * @param array<string, list<string>> $exemptPaths
     * @return array<string, string>
     */
    private static function patternsFor(string $relative, array $patterns, array $exemptPaths): array
    {
        return array_filter(
            $patterns,
            static function (string $name) use ($relative, $exemptPaths): bool {
                foreach ($exemptPaths[$name] ?? [] as $path) {
                    if ($relative === $path || (str_ends_with($path, '/') && str_starts_with($relative, $path))) {
                        return false;
                    }
                }

                return true;
            },
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Each exemption is a credit line's own text, found in a file the scan reads.
     *
     * An exemption is removed from a line before matching, so a bare name would let that
     * name through on any line of its file. Each must keep at least four letters or digits
     * once every banned pattern is taken out of it, which is the context that ties it to
     * the credit. It must hold banned text, or it exempts nothing, and appear in a file the
     * scan reads, so a stale one fails rather than lingers.
     */
    public function testEachExemptionIsACreditLineFoundInItsFile(): void
    {
        [$patterns, $exemptText] = $this->rules();
        if ($exemptText === []) {
            self::markTestSkipped('No private notes beside this clone, so no exemptions to check.');
        }

        $problems = [];
        foreach ($exemptText as $relative => $literals) {
            $source = @file_get_contents(self::REPO_ROOT . '/' . $relative);
            if ($source === false) {
                $problems[] = $relative . ': the file is gone, so its exemption is stale';
                continue;
            }
            if (!$this->isScanned($relative)) {
                $problems[] = $relative . ': the scan does not read this file, so its exemption is stale';
            }
            foreach ($literals as $index => $literal) {
                $context = preg_replace(array_values($patterns), '', $literal) ?? '';
                if ($context === $literal) {
                    $problems[] = sprintf('%s exemption %d: holds no banned text, so it exempts nothing', $relative, $index);
                }
                if (preg_match_all('/[\p{L}\p{N}]/u', $context) < 4) {
                    $problems[] = sprintf('%s exemption %d: too little context around the banned text', $relative, $index);
                }
                if (!str_contains($source, $literal)) {
                    $problems[] = sprintf('%s exemption %d: not found in the file', $relative, $index);
                }
            }
        }

        self::assertSame([], $problems, 'Fix the exemptions in ' . self::PRIVATE_LIST . " in the private notes.\n  " . implode("\n  ", $problems));
    }

    /**
     * The generic patterns plus the private list's, the private list's exemptions, and the paths
     * each of its patterns skips, its optional `exemptPaths`.
     *
     * @return array{array<string, string>, array<string, list<string>>, array<string, list<string>>}
     */
    private function rules(): array
    {
        $notes = PrivateNotes::locate(self::REPO_ROOT);
        if ($notes === null) {
            return [self::PATTERNS, [], []];
        }

        $path = $notes . '/' . self::PRIVATE_LIST;
        self::assertFileExists($path, $path . ' is missing, so the identifying patterns would go unchecked.');
        $list = require $path;
        self::assertIsArray($list);
        self::assertIsArray($list['patterns'] ?? null, self::PRIVATE_LIST . ' has no patterns.');
        self::assertNotSame([], $list['patterns'], self::PRIVATE_LIST . ' has no patterns.');
        self::assertIsArray($list['exemptText'] ?? null, self::PRIVATE_LIST . ' has no exemptText.');

        /** @var array<string, string> $patterns */
        $patterns = $list['patterns'];
        /** @var array<string, list<string>> $exemptText */
        $exemptText = $list['exemptText'];
        self::assertIsArray($list['exemptPaths'] ?? [], self::PRIVATE_LIST . "'s exemptPaths is not a list.");
        /** @var array<string, list<string>> $exemptPaths */
        $exemptPaths = $list['exemptPaths'] ?? [];

        return [self::PATTERNS + $patterns, $exemptText, $exemptPaths];
    }

    /**
     * Every banned line in `$source`, reported as `line number: pattern: text`.
     *
     * @param array<string, string> $patterns
     * @param list<string> $allowedText literals removed from each line before matching
     * @return list<string>
     */
    private function hitsIn(string $source, array $patterns, array $allowedText): array
    {
        usort($allowedText, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $hits = [];
        $lineNumber = 0;

        foreach (explode("\n", $source) as $line) {
            $lineNumber++;
            $probe = $allowedText === [] ? $line : str_ireplace($allowedText, '', $line);

            foreach ($patterns as $name => $pattern) {
                if (preg_match($pattern, $probe) === 1) {
                    $hits[] = $lineNumber . ': ' . $name . ': ' . trim($line);
                }
            }
        }

        return $hits;
    }

    /** Whether the scan reads the file at `$relative`, as {@see testTheTreeNamesNoPersonAndNoMachine()} picks files. */
    private function isScanned(string $relative): bool
    {
        if (in_array($relative, self::SCANNED_FILES, true)) {
            return true;
        }
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

        return array_key_exists(explode('/', $relative)[0], self::SCANNED_DIRS)
            && str_contains($relative, '/')
            && ($extension === '' || in_array($extension, self::EXTENSIONS, true))
            && !in_array($relative, self::EXEMPT_FILES, true)
            && !$this->inExemptDir($relative);
    }

    private function inExemptDir(string $relative): bool
    {
        foreach (self::EXEMPT_DIRS as $prefix) {
            if (str_contains($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function filesIn(string $dir): array
    {
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($real, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $extension = strtolower($file->getExtension());
            if ($file->isFile() && ($extension === '' || in_array($extension, self::EXTENSIONS, true))) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
