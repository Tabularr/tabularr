<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A released version's block of `CHANGELOG.md` and its row of `tools/released-schemas.json` stay as
 * its tag holds them.
 *
 * `CHANGELOG.md` merges with `union`, so a branch cut before a release commit and landed after it
 * adds its entry to the released block. The file still parses, the released notes name a change that
 * is not in them, and the next release never names it. docs/VERSIONING.md "Changelog" has the rule.
 *
 * A release tag is one whose own commit records its version, and only a tag that `HEAD` contains
 * counts, so an urgent fix may reach another branch later.
 */
final class ReleaseTagTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The hash of each block or row that was corrected on purpose, by its tag and its file. The
     * failure names both.
     *
     * @var array<string, string>
     */
    private const array CORRECTED = [
        // The size of one person's library became "more than 500,000 files" or "a large library".
        'v0.2.0-beta CHANGELOG.md' => '937cd74ac71fce57',
        'v0.3.0-beta CHANGELOG.md' => 'd5bf20fce2401713',
    ];

    private const string HEAD = "# Changelog\n\n## [Unreleased]\n";
    private const string FIRST = "\n## [0.1.0-beta] - 2026-12-01\n\n### Added\n\n- **UI — First.** The first release.\n";
    private const string WORK = "\n### Added\n\n- **UI — Work.** In the next release.\n";
    private const string LATE = "- **UI — Late.** Landed after the release.\n";

    /** What a commit in a scratch repository needs, without a git process for each setting. */
    private const array SCRATCH = [
        'GIT_AUTHOR_NAME'     => 'Release Test',
        'GIT_AUTHOR_EMAIL'    => 'release@example.invalid',
        'GIT_COMMITTER_NAME'  => 'Release Test',
        'GIT_COMMITTER_EMAIL' => 'release@example.invalid',
        'GIT_CONFIG_COUNT'    => '2',
        'GIT_CONFIG_KEY_0'    => 'core.autocrlf',
        'GIT_CONFIG_VALUE_0'  => 'false',
        'GIT_CONFIG_KEY_1'    => 'core.hooksPath',
        'GIT_CONFIG_VALUE_1'  => '.git/no-hooks',
    ];

    private string $repo = '';

    /** Git writes its objects read-only, and Windows refuses to unlink a read-only file. */
    protected function tearDown(): void
    {
        if ($this->repo === '') {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->repo, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
    }

    /** One case for each release, so a landing sees a new problem while an older one stands. */
    #[DataProvider('releaseTags')]
    public function testAReleaseIsAsItsTagHoldsIt(?string $tag): void
    {
        $changed = $tag === null ? [] : self::changedIn(dirname(__DIR__, 3), self::CORRECTED);

        self::assertSame(
            [],
            array_values(array_filter($changed, static fn(string $problem): bool => str_contains($problem, "'" . $tag . ' '))),
            'A late entry belongs under "## [Unreleased]". See docs/VERSIONING.md "Changelog".',
        );
    }

    /** @return iterable<string, array{string|null}> */
    public static function releaseTags(): iterable
    {
        yield 'no release' => [null];
        $root = dirname(__DIR__, 3);
        foreach (file_exists($root . '/.git') ? self::tags($root) : [] as $tag) {
            yield $tag => [$tag];
        }
    }

    /** The case the rule is for: cut before the release commit and landed after its tag. */
    public function testABranchCutBeforeATaggedReleaseCannotJoinIt(): void
    {
        $this->repository();
        $this->branch('late', self::HEAD . self::WORK . self::LATE . self::FIRST);
        $this->release('0.2.0-beta');
        $this->git(['tag', '-a', 'v0.2.0-beta', '-m', 'Release']);

        $this->git(['merge', '--no-ff', '-m', 'late', 'late']);

        self::assertChanged('0.2.0-beta', self::changedIn($this->repo));
    }

    public function testTheBranchLandsOnceItsEntryIsUnderUnreleased(): void
    {
        $this->repository();
        $this->branch('late', self::HEAD . self::WORK . self::LATE . self::FIRST);
        $this->release('0.2.0-beta');
        $this->git(['tag', 'v0.2.0-beta']);
        $this->git(['switch', 'late']);
        $this->git(['merge', '--no-edit', 'master']);
        self::assertChanged('0.2.0-beta', self::changedIn($this->repo));
        $this->commit(
            self::HEAD . "\n### Added\n\n" . self::LATE . "\n## [0.2.0-beta] - 2026-12-20\n" . self::WORK . self::FIRST,
            ['0.1.0-beta', '0.2.0-beta'],
        );

        self::assertSame([], self::changedIn($this->repo));
    }

    /** A fix to the candidate lands in the candidate's own block until the tag. */
    public function testABlockWithNoTagIsOpen(): void
    {
        $this->repository();
        $this->release('0.2.0-beta');
        $this->commit(
            self::HEAD . "\n## [0.2.0-beta] - 2026-12-20\n" . self::WORK . "\n### Fixed\n\n- **UI — Fix.** To the candidate.\n" . self::FIRST,
            ['0.1.0-beta', '0.2.0-beta'],
        );

        self::assertSame([], self::changedIn($this->repo));
    }

    /** A release taken back within hours is written again, and its second tag closes the block it holds. */
    public function testAReleaseTakenBackIsOpenUntilItsSecondTag(): void
    {
        $this->repository();
        $this->release('0.2.0-beta');
        $this->git(['tag', '-a', 'v0.2.0-beta', '-m', 'Release']);
        $again = self::HEAD . "\n## [0.2.0-beta] - 2026-12-21\n" . self::WORK . self::LATE . self::FIRST;
        $this->commit($again, ['0.1.0-beta', '0.2.0-beta']);
        self::assertChanged('0.2.0-beta', self::changedIn($this->repo));

        $this->git(['tag', '-d', 'v0.2.0-beta']);
        self::assertSame([], self::changedIn($this->repo));

        $this->git(['tag', '-a', 'v0.2.0-beta', '-m', 'Release again']);
        self::assertSame([], self::changedIn($this->repo));
        $this->commit(str_replace(self::LATE, '', $again), ['0.1.0-beta', '0.2.0-beta']);
        self::assertChanged('0.2.0-beta', self::changedIn($this->repo));
    }

    /** An urgent fix is released by itself, and the trunk does not hold it until the merge back. */
    public function testATagTheTrunkDoesNotContainMayArriveLater(): void
    {
        $this->repository();
        $this->git(['switch', '-c', 'fix']);
        $this->commit(
            self::HEAD . "\n## [0.1.1-beta] - 2026-12-05\n\n### Fixed\n\n- **UI — Urgent.** Fixed.\n" . self::FIRST,
            ['0.1.0-beta', '0.1.1-beta'],
        );
        $this->git(['tag', 'v0.1.1-beta']);
        $this->git(['switch', 'master']);
        self::assertSame([], self::changedIn($this->repo));

        $this->git(['merge', '--no-ff', '-m', 'back', 'fix']);

        self::assertSame([], self::changedIn($this->repo));
        self::assertStringContainsString('## [0.1.1-beta]', (string) file_get_contents($this->repo . '/CHANGELOG.md'));
    }

    public function testAReleasedBlockCannotBeRemoved(): void
    {
        $this->repository();
        $this->commit(self::HEAD . self::WORK, ['0.1.0-beta']);

        self::assertChanged('0.1.0-beta', self::changedIn($this->repo));
    }

    public function testBlankLinesAndLineEndingsDoNotCount(): void
    {
        $this->repository();
        $this->commit(str_replace("\n", "\r\n", self::HEAD . "\n" . self::FIRST . "\n\n"), ['0.1.0-beta']);

        self::assertSame([], self::changedIn($this->repo));
    }

    /** A tag from before the record is no release of the policy's. */
    public function testATagWhoseCommitRecordsNoReleaseClosesNothing(): void
    {
        $this->repository([]);
        $this->commit(self::HEAD . self::WORK, []);

        self::assertSame([], self::changedIn($this->repo));
    }

    public function testACorrectionOnPurposeNamesTheBlockItLeaves(): void
    {
        $this->repository();
        $corrected = str_replace('The first release.', 'The first public release.', self::FIRST);
        $this->commit(self::HEAD . $corrected, ['0.1.0-beta']);
        $problems = self::changedIn($this->repo);
        self::assertChanged('0.1.0-beta', $problems);
        if (preg_match("/'(v0\\.1\\.0-beta CHANGELOG\\.md)' => '([0-9a-f]{16})'/", $problems[0], $match) !== 1) {
            self::fail($problems[0]);
        }

        self::assertSame([], self::changedIn($this->repo, [$match[1] => $match[2]]));

        $this->commit(self::HEAD . $corrected . self::LATE, ['0.1.0-beta']);
        self::assertChanged('0.1.0-beta', self::changedIn($this->repo, [$match[1] => $match[2]]));
    }

    /** An edited step and its edited hash agree with each other, and only the tag tells. */
    public function testAReleasedRowOfTheRecordCannotChangeOrGo(): void
    {
        $this->repository();
        $this->commit(self::HEAD . self::WORK . self::FIRST, ['0.1.0-beta', '0.2.0-beta']);
        self::assertSame([], self::changedIn($this->repo));

        $this->commit(self::HEAD . self::WORK . self::FIRST, ['0.1.0-beta'], 200);
        self::assertChanged('0.1.0-beta', self::changedIn($this->repo), 'tools/released-schemas.json');

        $this->commit(self::HEAD . self::WORK . self::FIRST, []);
        self::assertChanged('0.1.0-beta', self::changedIn($this->repo), 'tools/released-schemas.json');
    }

    /**
     * Each release whose block or row is not the one its tag holds, with what to do about it.
     *
     * @param array<string, string> $corrected
     * @return list<string>
     */
    private static function changedIn(string $root, array $corrected = []): array
    {
        $tags = self::tags($root);
        $wanted = [];
        foreach ($tags as $tag) {
            $wanted[] = 'refs/tags/' . $tag . ':CHANGELOG.md';
            $wanted[] = 'refs/tags/' . $tag . ':tools/released-schemas.json';
        }
        $blobs = $wanted === [] ? [] : self::blobs($root, $wanted);
        $changelog = (string) file_get_contents($root . '/CHANGELOG.md');
        $record = (string) file_get_contents($root . '/tools/released-schemas.json');

        $problems = [];
        foreach ($tags as $i => $tag) {
            $version = substr($tag, 1);
            $row = self::row($blobs[2 * $i + 1] ?? '', $version);
            if ($row === '') {
                continue;
            }
            $compared = [
                'CHANGELOG.md'                => [self::block($blobs[2 * $i] ?? '', $version), self::block($changelog, $version)],
                'tools/released-schemas.json' => [$row, self::row($record, $version)],
            ];
            foreach ($compared as $file => [$then, $now]) {
                $hash = substr(hash('sha256', $now), 0, 16);
                if ($then !== $now && ($corrected[$tag . ' ' . $file] ?? null) !== $hash) {
                    $problems[] = sprintf(
                        "%s of %s is not as its tag holds it. A correction on purpose adds '%s %s' => '%s' to CORRECTED.",
                        $file,
                        $version,
                        $tag,
                        $file,
                        $hash,
                    );
                }
            }
        }

        return $problems;
    }

    /**
     * The version tags that `HEAD` contains.
     *
     * @return list<string>
     */
    private static function tags(string $root): array
    {
        $tags = preg_split('/\R/', self::gitIn($root, ['tag', '--merged', 'HEAD', '--list', 'v[0-9]*']), -1, PREG_SPLIT_NO_EMPTY);

        return $tags === false ? [] : $tags;
    }

    /** A version's row of the record as text, or nothing. */
    private static function row(string $record, string $version): string
    {
        $json = json_decode($record, true);
        foreach (is_array($json) && is_array($json['releases'] ?? null) ? $json['releases'] : [] as $row) {
            if (is_array($row) && ($row['version'] ?? null) === $version) {
                return json_encode($row, JSON_THROW_ON_ERROR);
            }
        }

        return '';
    }

    /** A version's lines in a changelog, without the blank ones. */
    private static function block(string $changelog, string $version): string
    {
        $block = [];
        $inside = false;
        foreach (explode("\n", $changelog) as $line) {
            if (str_starts_with($line, '## ')) {
                $inside = str_starts_with($line, '## [' . $version . ']');
            }
            if ($inside && trim($line) !== '') {
                $block[] = rtrim($line);
            }
        }

        return implode("\n", $block);
    }

    /**
     * Reads the blobs in one process, so the test stays fast with many tags.
     *
     * @param list<string> $names
     * @return list<string|null> Null for a path the commit does not hold.
     */
    private static function blobs(string $root, array $names): array
    {
        $output = self::gitIn($root, ['cat-file', '--batch'], implode("\n", $names) . "\n");
        $blobs = [];
        $offset = 0;
        foreach ($names as $name) {
            $end = strpos($output, "\n", $offset);
            self::assertIsInt($end, 'git cat-file ended before ' . $name);
            $header = substr($output, $offset, $end - $offset);
            $offset = $end + 1;
            if (preg_match('/ blob (\d+)$/', $header, $match) !== 1) {
                $blobs[] = null;
                continue;
            }
            $blobs[] = substr($output, $offset, (int) $match[1]);
            $offset += (int) $match[1] + 1;
        }

        return $blobs;
    }

    /** @param list<string> $problems */
    private static function assertChanged(string $version, array $problems, string $file = 'CHANGELOG.md'): void
    {
        self::assertCount(1, $problems);
        self::assertStringContainsString($file . ' of ' . $version . ' is not as its tag holds it', $problems[0]);
    }

    /**
     * A scratch repository whose `master` released 0.1.0-beta, with this one's union merge.
     *
     * @param list<string> $recorded
     */
    private function repository(array $recorded = ['0.1.0-beta']): void
    {
        $attributes = (string) file_get_contents(dirname(__DIR__, 3) . '/.gitattributes');
        self::assertStringContainsString("\nCHANGELOG.md merge=union\n", $attributes);

        $this->repo = $this->createTemporaryDirectory('release-tag');
        mkdir($this->repo . '/tools');
        file_put_contents($this->repo . '/.gitattributes', "CHANGELOG.md merge=union\n");
        $this->git(['init', '-b', 'master']);
        $this->commit(self::HEAD . self::WORK . self::FIRST, $recorded);
        $this->git(['tag', 'v0.1.0-beta']);
    }

    /** The release commit: everything under Unreleased moves under the version's heading. */
    private function release(string $version): void
    {
        $this->commit(self::HEAD . "\n## [" . $version . "] - 2026-12-20\n" . self::WORK . self::FIRST, ['0.1.0-beta', $version]);
    }

    /** A branch of `master` whose one commit writes a changelog. */
    private function branch(string $name, string $changelog): void
    {
        $this->git(['switch', '-c', $name]);
        $this->commit($changelog, ['0.1.0-beta']);
        $this->git(['switch', 'master']);
    }

    /** @param list<string> $recorded The versions of the release record. */
    private function commit(string $changelog, array $recorded, int $schema = 199): void
    {
        file_put_contents($this->repo . '/CHANGELOG.md', $changelog);
        $releases = array_map(static fn(string $version): array => ['version' => $version, 'main' => $schema], $recorded);
        file_put_contents($this->repo . '/tools/released-schemas.json', json_encode(['releases' => $releases], JSON_THROW_ON_ERROR));
        if (!file_exists($this->repo . '/.git/index')) {
            $this->git(['add', '.']);
        }
        $this->git(['commit', '-a', '-m', 'Change']);
    }

    /** @param list<string> $args */
    private function git(array $args): void
    {
        self::gitIn($this->repo, $args, '', self::SCRATCH);
    }

    /**
     * Runs git with argv rather than a shell string, and answers its output.
     *
     * Input, output, and errors are nameless files, so a large blob cannot fill a pipe nobody reads.
     *
     * @param list<string> $args
     * @param array<string, string> $env
     */
    private static function gitIn(string $root, array $args, string $input = '', array $env = []): string
    {
        [$in, $out, $err] = [tmpfile(), tmpfile(), tmpfile()];
        $environment = ProcessEnvironment::forChild($env);
        if ($in === false || $out === false || $err === false || !$environment->isSuccess()) {
            self::fail('git could not be started.');
        }
        fwrite($in, $input);
        rewind($in);
        $process = proc_open(['git', ...$args], [$in, $out, $err], $pipes, $root, $environment->getValue());
        $code = is_resource($process) ? proc_close($process) : -1;
        rewind($out);
        rewind($err);
        if ($code !== 0) {
            self::fail('git ' . implode(' ', $args) . "\n" . stream_get_contents($err));
        }

        return (string) stream_get_contents($out);
    }
}
