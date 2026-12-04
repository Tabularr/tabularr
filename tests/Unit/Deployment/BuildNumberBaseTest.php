<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The build number is `git rev-list --count HEAD` plus the offset in
 * `deploy/build-number-base`, and this holds every counter to the second half.
 *
 * git counts the history of the repository it is asked about. A republished repository
 * begins after the history that produced the releases before it, so its count restarts near
 * zero and a version built from it is lower than one already shipped. The offset covers
 * that gap. A counter that forgets it produces a number that is merely wrong, in a segment
 * nothing compares, so no build and no other test reports it. See docs/VERSIONING.md,
 * "Build-number base".
 *
 * The sweep below is what makes a new counter fail rather than the four known ones. A
 * script that counts commits has to read the base file, and any other kind of file that
 * mentions the count has to be prose.
 *
 * A counter also ignores replace refs. A copy that attaches the older history with one would
 * count the commits the base already covers, so one commit would have two numbers.
 */
final class BuildNumberBaseTest extends TestCase
{
    private const string COUNT_COMMAND = 'rev-list --count';
    private const string BASE_FILE = 'deploy/build-number-base';
    private const string BASE_MARKER = 'build-number-base';

    /** The scripts that compute a build number. Each adds the base to what git returns. */
    private const array COUNTERS = [
        'deploy/git-hooks/write-commit-stamp.sh',
        'deploy/linux/stage-payload.sh',
        'deploy/build.ps1',
        'deploy/windows/installer/build-installer.ps1',
    ];

    /**
 * Directories whose files describe the counter rather than running it. A hit anywhere
 * else is a counter until someone says otherwise.
 */
    private const array PROSE_PREFIXES = ['docs/', 'src/', 'tests/', 'site/'];

    /** Prose files that are not under one of those directories. */
    private const array PROSE_FILES = ['README.md', '.gitignore', 'CHANGELOG.md', 'CLAUDE.md', 'AGENTS.md'];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->root() . '/' . $relative;
        self::assertFileExists($path, "$relative has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * One owner, holding a number a shell and PowerShell can both add without parsing.
 */
    public function testTheBaseFileHoldsAPlainInteger(): void
    {
        self::assertMatchesRegularExpression(
            '/^\d+\n?$/',
            $this->read(self::BASE_FILE),
            self::BASE_FILE . ' must hold one integer and nothing else. Every reader adds it '
            . 'with shell arithmetic or a PowerShell cast, and neither strips comments.',
        );
    }

    /**
 * @return array<string, array{0: string}>
 */
    public static function counterProvider(): array
    {
        $cases = [];

        foreach (self::COUNTERS as $counter) {
            $cases[$counter] = [$counter];
        }

        return $cases;
    }

    #[DataProvider('counterProvider')]
    public function testEveryKnownCounterReadsTheBaseFile(string $counter): void
    {
        $contents = $this->read($counter);

        self::assertStringContainsString(
            self::COUNT_COMMAND,
            $contents,
            "$counter no longer counts commits. Remove it from this test's list if that is intended.",
        );
        self::assertStringContainsString(
            self::BASE_MARKER,
            $contents,
            "$counter counts commits without adding the base offset. The number it produces is "
            . 'lower than the last released build, and nothing downstream can tell.',
        );
    }

    /**
 * The sweep, and the whole invariant: a file that names the count is a known counter, or
 * it reads the base, or it is prose. A counter added to a kind of file this test has
 * never seen is none of the three and fails here.
 */
    public function testNoOtherFileCountsCommitsWithoutTheBase(): void
    {
        $unaccounted = [];

        foreach ($this->filesMentioningTheCount() as $relative) {
            if (in_array($relative, self::COUNTERS, true) || $this->isProse($relative)) {
                continue;
            }

            // A build file that documents the command and names the base is accounted for.
            // deploy/docker/Dockerfile is the case: it takes the number as a build arg and
            // its header shows the invocation that produces it.
            if (str_contains($this->read($relative), self::BASE_MARKER)) {
                continue;
            }

            $unaccounted[] = $relative;
        }

        self::assertSame(
            [],
            $unaccounted,
            "These files count commits and are neither a known counter nor prose:\n"
            . implode("\n", $unaccounted)
            . "\n\nA counter adds the offset in " . self::BASE_FILE . " and joins this test's "
            . 'COUNTERS list. A document that only mentions the command belongs under one of '
            . 'the prose paths.',
        );
    }

    /**
 * An executable that counts commits is a counter whatever directory it sits in, so the
 * prose paths do not excuse one.
 */
    public function testNoScriptOutsideTheKnownCountersCountsCommits(): void
    {
        $scripts = [];

        foreach ($this->filesMentioningTheCount() as $relative) {
            if (in_array($relative, self::COUNTERS, true)) {
                continue;
            }

            $name = basename($relative);
            $isScript = $name === 'Dockerfile'
                || preg_match('/\.(sh|ps1|bat|cmd|py|mjs|cjs|js)$/', $name) === 1;

            if ($isScript && !str_contains($this->read($relative), self::BASE_MARKER)) {
                $scripts[] = $relative;
            }
        }

        self::assertSame(
            [],
            $scripts,
            "These scripts count commits without the base offset:\n" . implode("\n", $scripts),
        );
    }

    /** A comment may name the command, so only the lines that run it are read. */
    #[DataProvider('counterProvider')]
    public function testEveryKnownCounterIgnoresReplaceRefs(string $counter): void
    {
        $running = [];
        foreach (explode("\n", $this->read($counter)) as $line) {
            if (!str_starts_with(ltrim($line), '#') && str_contains($line, self::COUNT_COMMAND)) {
                $running[] = trim($line);
            }
        }

        self::assertNotSame([], $running, "$counter runs the count nowhere.");
        foreach ($running as $line) {
            self::assertMatchesRegularExpression(
                '/git --no-replace-objects(?: -C \S+)? rev-list --count/',
                $line,
                "$counter counts through replace refs, so a copy that attaches the older history "
                . 'gives a commit another number than the published copy does.',
            );
        }
    }

    /**
 * The PHP side consumes the number the hook and the packaging scripts already offset.
 * Adding the base again there doubles it on every source install.
 */
    public function testThePhpReadersDoNotAddTheBaseASecondTime(): void
    {
        foreach (['src/Core/AppVersion.php', 'src/Core/Lifecycle/CommitStamp.php'] as $reader) {
            self::assertStringNotContainsString(
                self::BASE_MARKER,
                $this->read($reader),
                "$reader reads the base offset. The value it is given was already offset by the "
                . 'hook or the packaging script that wrote it, so adding it again doubles it.',
            );
        }
    }

    /**
 * Repository-relative paths of every text file containing the count command.
 *
 * @return list<string>
 */
    private function filesMentioningTheCount(): array
    {
        $root = $this->root();
        // `.claude` and `.codex` hold other worktrees on the main checkout; each is a whole
        // second tree, and every counter in it would be reported again as an unknown file.
        $skip = [
            '.claude', '.codex', '.git', '.phpunit.cache', 'build', 'coverage', 'data', 'dist', 'node_modules',
            'package', 'runtime', 'var', 'vendor', 'build-cache', 'playwright-report',
            'test-results',
        ];

        $directories = new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS);
        $filtered = new RecursiveCallbackFilterIterator(
            $directories,
            static function (SplFileInfo $file) use ($skip): bool {
                if ($file->isDir()) {
                    return !in_array($file->getBasename(), $skip, true);
                }

                return $file->getSize() > 0 && $file->getSize() < 2_000_000;
            },
        );

        $found = [];

        foreach (new RecursiveIteratorIterator($filtered) as $file) {
            \assert($file instanceof SplFileInfo);

            if (!str_contains((string) file_get_contents($file->getPathname()), self::COUNT_COMMAND)) {
                continue;
            }

            $found[] = strtr(substr($file->getPathname(), strlen($root) + 1), [DIRECTORY_SEPARATOR => '/']);
        }

        sort($found);

        return $found;
    }

    private function isProse(string $relative): bool
    {
        if (in_array($relative, self::PROSE_FILES, true)) {
            return true;
        }

        foreach (self::PROSE_PREFIXES as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
