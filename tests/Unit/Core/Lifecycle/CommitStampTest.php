<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\CommitStamp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * {@see CommitStamp} is what stops a copied install being unidentifiable.
 *
 * The reader is driven against temp files rather than against the repository this suite is
 * running inside, and that is the point of {@see CommitStamp::readFrom()} taking a path:
 * the tree's own stamp is whatever the hooks last wrote, so asserting against it would be
 * asserting against live local state. The cases that matter are the ones a real deployment
 * produces. No stamp at all, a stamp that arrived through a file copy, and a file that is
 * present but not an answer. And none of those exist in this checkout on demand.
 *
 *  Nothing here compares the stamp to `git rev-parse`. The file is legitimately stale
 * between hook firings (edit a file, and the tree no longer matches its own stamp exactly),
 * so such a test would flake on a working checkout while proving nothing about the
 * deployments this exists for, which have no git to compare against in the first place.
 */
final class CommitStampTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function tearDown(): void
    {
        // The memo is process-wide; leaving a resolved value behind would make a later
        // test's first call cheap in a way the real first call never is.
        CommitStamp::forget();
        parent::tearDown();
    }

    public function testATwoLineStampReportsBothValues(): void
    {
        $stamp = CommitStamp::readFrom($this->stampFile("a0bfb83\n1845\n"));

        self::assertSame('a0bfb83', $stamp['commit']);
        self::assertSame('1845', $stamp['build']);
    }

    /**
     * A hash with no count line is still a commit. There is no one-line legacy reader:
     * missing line 2 is the same independent check as a garbage line 2.
     */
    public function testAHashOnlyFileStillYieldsTheHash(): void
    {
        $stamp = CommitStamp::readFrom($this->stampFile("a0bfb83\n"));

        self::assertSame('a0bfb83', $stamp['commit']);
        self::assertSame('', $stamp['build']);
    }

    /**
     * A second hash on line 2 is not a build number.
     *
     * Two lines is the valid *shape*, but line 2 must be a positive integer
     * (`/^[1-9][0-9]*$/`), not hex. A leftover or hand-edited file that put another
     * abbreviation there still names the commit; the count is refused rather than
     * trusted into a version string. The commit stands because the two lines are
     * validated independently, not as one blob.
     */
    public function testASecondHashOnLineTwoIsNotABuildNumber(): void
    {
        $stamp = CommitStamp::readFrom($this->stampFile("a0bfb83\nb1c2d3e"));

        self::assertSame('a0bfb83', $stamp['commit']);
        self::assertSame('', $stamp['build']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function junkCountProvider(): array
    {
        return [
            'empty count line'   => ["a0bfb83\n\n"],
            'whitespace count'   => ["a0bfb83\n   \n"],
            'zero'               => ["a0bfb83\n0"],
            'leading zero'       => ["a0bfb83\n01845"],
            'letters'            => ["a0bfb83\nabc"],
            'signed'             => ["a0bfb83\n+1845"],
            'a second hash'      => ["a0bfb83\nb1c2d3e"],
        ];
    }

    #[DataProvider('junkCountProvider')]
    public function testAJunkCountYieldsEmptyBuildAndKeepsTheCommit(string $contents): void
    {
        $stamp = CommitStamp::readFrom($this->stampFile($contents));

        self::assertSame('a0bfb83', $stamp['commit']);
        self::assertSame('', $stamp['build']);
    }

    /**
     * Lines are validated independently: a garbage hash does not discard a valid count.
     */
    public function testAValidCountSurvivesAGarbageHash(): void
    {
        $stamp = CommitStamp::readFrom($this->stampFile("not-a-hash\n1845\n"));

        self::assertSame('', $stamp['commit']);
        self::assertSame('1845', $stamp['build']);
    }

    /**
     * A full SHA-1 is as valid as an abbreviation.
     *
     * The hooks write `rev-parse --short`, but the file is plain text at the root of the
     * tree and a deployment script that stamps it with a full hash is doing nothing wrong.
     * Refusing that would silently degrade such an install to `dev`.
     */
    public function testAFullLengthHashIsAlsoAStamp(): void
    {
        $full = str_repeat('abcdef01', 5);
        $stamp = CommitStamp::readFrom($this->stampFile($full . "\n1845\n"));

        self::assertSame($full, $stamp['commit']);
        self::assertSame('1845', $stamp['build']);
    }

    /**
     * Surrounding whitespace is trimmed, including a CRLF ending.
     *
     * The file crosses machines by design. Written by a shell hook on one box, read by PHP
     * on another after a sync. And a Windows editor or an SMB copy is enough to add the
     * `\r`. An untrimmed value would put a stray carriage return into the middle of the
     * boot banner's box and into a JSON payload.
     */
    public function testSurroundingWhitespaceIsNotPartOfTheAnswer(): void
    {
        $stamp = CommitStamp::readFrom($this->stampFile("  a0bfb83\r\n  1845\r\n"));

        self::assertSame('a0bfb83', $stamp['commit']);
        self::assertSame('1845', $stamp['build']);
    }

    public function testATreeWithNoStampHasNoAnswer(): void
    {
        $stamp = CommitStamp::readFrom(sys_get_temp_dir() . '/commit-stamp-absent-' . uniqid());

        self::assertSame('', $stamp['commit']);
        self::assertSame('', $stamp['build']);
    }

    /**
     * Anything that is not a bare hash on line 1 is no commit at all.
     *
     * The value is rendered straight into a log line and into `GET /api/v1/system/status`, so the
     * failure mode being closed off here is a file whose contents become a sentence someone
     * then has to read as a commit. Every row is something a real mishap produces: a
     * truncated write, a shell error captured instead of output, a path, a branch name.
     *
     * Two lines with a valid hash on line 1 is no longer junk. That is the valid shape,
     * and a second hash on line 2 is a junk *count* ({@see testASecondHashOnLineTwoIsNotABuildNumber()}).
     *
     * @return array<string, array{string}>
     */
    public static function junkProvider(): array
    {
        return [
            'empty file'         => [''],
            'whitespace only'    => ["\n\n"],
            'too short'          => ['a0bfb'],
            'too long'           => [str_repeat('a', 41)],
            'uppercase'          => ['A0BFB83'],
            'not hex'            => ['zzzzzzz'],
            'a branch name'      => ['master'],
            'an error message'   => ['fatal: not a git repository'],
            'a path'             => ['/home/media/scripts'],
        ];
    }

    #[DataProvider('junkProvider')]
    public function testOnlyABareHashCountsAsACommit(string $contents): void
    {
        $stamp = CommitStamp::readFrom($this->stampFile($contents));

        self::assertSame('', $stamp['commit']);
        self::assertSame('', $stamp['build']);
    }

    /**
     * The answer is memoized, so a process reads the file once.
     *
     * `GET /api/v1/system/status` is what a monitor polls and it renders this value on every
     * request; under FrankenPHP worker mode that is one stat and one read per request,
     * forever, to re-derive a value that cannot change while the process lives.
     */
    public function testTheAnswerIsMemoizedRatherThanReread(): void
    {
        $firstCommit = CommitStamp::commit();
        $firstBuild = CommitStamp::build();

        for ($i = 0; $i < 200; $i++) {
            self::assertSame($firstCommit, CommitStamp::commit());
            self::assertSame($firstBuild, CommitStamp::build());
        }
    }

    /**
     * A cleared memo resolves again to the same answer for both fields.
     *
     * {@see CommitStamp::forget()} exists only for tests, and a helper that quietly returned
     * something different on the second pass would make every test that uses it lie about
     * the state it set up.
     */
    public function testForgettingTheMemoResolvesToTheSameAnswer(): void
    {
        $firstCommit = CommitStamp::commit();
        $firstBuild = CommitStamp::build();
        CommitStamp::forget();

        self::assertSame($firstCommit, CommitStamp::commit());
        self::assertSame($firstBuild, CommitStamp::build());
    }

    /** The path the app reads is the root of the tree, not somewhere under `src/`. */
    public function testTheStampIsLookedForAtTheTopOfTheTree(): void
    {
        self::assertSame(
            dirname(__DIR__, 4) . '/' . CommitStamp::FILENAME,
            CommitStamp::defaultPath(),
        );
    }

    /** Write a stamp file in a temporary directory, and return its path. */
    private function stampFile(string $contents): string
    {
        $path = $this->createTemporaryDirectory('commit-stamp') . '/commit-stamp.txt';
        file_put_contents($path, $contents);

        return $path;
    }
}
