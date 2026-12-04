<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DirectoryMaker;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see DirectoryMaker::ensureDirectoryExists}. "make sure this directory exists
 * before I write into it", tolerant of a concurrent creator.
 *
 * The behaviors pinned: the no-op guards (blank path, already-a-directory), recursive
 * creation of a missing nested path, and the failure case. A path that cannot become a
 * directory (a plain file already sits there) raises rather than silently continuing.
 */
final class DirectoryMakerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private DirectoryMaker $maker;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('dm');
        $this->maker = new DirectoryMaker();
    }

    public function testABlankPathIsANoOp(): void
    {
        $this->maker->ensureDirectoryExists('');

        // Reaching here without an exception (and without an mkdir('') attempt) is the point.
        $this->addToAssertionCount(1);
    }

    public function testAnExistingDirectoryIsLeftAlone(): void
    {
        $this->maker->ensureDirectoryExists($this->tempDir);

        self::assertDirectoryExists($this->tempDir);
    }

    public function testCreatesAMissingDirectory(): void
    {
        $target = $this->tempDir . '/created';
        self::assertDirectoryDoesNotExist($target);

        $this->maker->ensureDirectoryExists($target);

        self::assertDirectoryExists($target);
    }

    public function testCreatesAMissingNestedPathRecursively(): void
    {
        // None of a/b/c exist → only a recursive mkdir reaches the leaf.
        $target = $this->tempDir . '/a/b/c';

        $this->maker->ensureDirectoryExists($target);

        self::assertDirectoryExists($target);
    }

    public function testThrowsWhenThePathIsOccupiedByAFile(): void
    {
        $path = $this->tempDir . '/its-a-file';
        file_put_contents($path, 'x');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to create directory: ' . $path);

        $this->maker->ensureDirectoryExists($path);
    }

    /**
     * The failed mkdir raises no diagnostic, which is the whole of a lab finding.
     *
     * A task worker boots through `bin/_cli_bootstrap.php`, whose `set_error_handler`
     * turns any unsuppressed warning or notice into a captured BootError and `exit(1)`. And it
     * is never restored, so it governs the worker's whole life. An unsuppressed
     * `mkdir(): File exists` from the lost race this class exists to tolerate therefore
     * kills the job rather than warning about it. Measured on a Windows guest with the
     * library on an SMB share: the install failed twice with the worker gone and a
     * staging file left behind, and passed on the same fixture once the `@` was there.
     *
     * The occupied-by-a-file path is the same `mkdir()` call and the same suppression, and
     * it is the one a test can reach without a second process.
     *
     *  `#[WithoutErrorHandler]` is required, not decorative. With PHPUnit's own handler in
     * front, this test never sees the warning at all and passes whether the `@` is there or
     * not. A test that mirrors the code instead of pinning it. Verified both ways with the
     * attribute in place: red on a bare `mkdir`, green with the suppression.
     */
    #[WithoutErrorHandler]
    public function testTheFailedMkdirRaisesNoDiagnostic(): void
    {
        $path = $this->tempDir . '/its-a-file';
        file_put_contents($path, 'x');

        // The handler is `bin/_cli_bootstrap.php`'s, in shape: it declines a diagnostic the
        // caller suppressed and captures every other one. A test handler without that first
        // line captures a suppressed warning too -- PHP calls a user handler either way --
        // and would report this fix as absent while it is working.
        $seen = [];
        set_error_handler(static function (int $severity, string $message) use (&$seen): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            $seen[] = $severity . ': ' . $message;

            return true;
        });

        //  `finally`, not `catch`. The assertion has to run after the call and the call
        // throws, and a bare `catch` is refused by the gate's own rule (a caught exception
        // that is neither logged nor translated to a Result). `finally` runs before the
        // exception propagates, so `expectException` still takes the throw.
        $this->expectException(RuntimeException::class);

        try {
            $this->maker->ensureDirectoryExists($path);
        } finally {
            restore_error_handler();
            self::assertSame([], $seen, 'the lost-race mkdir must raise no diagnostic: the '
                . "task worker's boot error handler turns one into exit(1)");
        }
    }

    //  Lab finding: the stale directory lease

    /**
     * A create the SMB client refuses from a stale lease succeeds after the relist.
     *
     * Round two's cell 22 died on `Failed to create directory:
     * \host\share\XferTrash/Remux/<title>` seconds after another machine emptied the
     * trash root, and the four-way mkdir probe run immediately afterwards could not
     * reproduce it, because by then the lease had expired on its own. The seam below is
     * what makes the sequence reproducible: a create that fails once and then works.
     */
    public function testACreateRefusedOnceSucceedsAfterTheParentIsRelisted(): void
    {
        $attempts = 0;
        $relists = 0;
        $order = [];

        $maker = new DirectoryMaker(
            maker: static function (string $directory) use (&$attempts, &$order): bool {
                $attempts++;
                $order[] = 'create';
                return $attempts > 1;
            },
            relister: static function (string $directory) use (&$relists, &$order): void {
                $relists++;
                $order[] = 'relist';
            },
        );

        $maker->ensureDirectoryExists($this->tempDir . '/leased/Remux/A Title (1999)');

        self::assertSame(2, $attempts, 'the create is retried exactly once');
        self::assertSame(1, $relists);
        self::assertSame(
            ['create', 'relist', 'create'],
            $order,
            'the parent is relisted BETWEEN the two creates, which is the whole fix',
        );
    }

    /** make() answers with the outcome instead of raising, after the same one retry. */
    public function testMakeAnswersFalseWhenTheCreateKeepsFailing(): void
    {
        $attempts = 0;
        $maker = new DirectoryMaker(
            maker: static function (string $directory) use (&$attempts): bool {
                $attempts++;
                return false;
            },
            relister: static function (string $directory): void {},
        );

        self::assertFalse($maker->make($this->tempDir . '/never'));
        self::assertSame(2, $attempts);
        self::assertTrue((new DirectoryMaker())->make($this->tempDir . '/made/nested'));
        self::assertDirectoryExists($this->tempDir . '/made/nested');
    }

    /**
     * A create that never succeeds still raises, with the message unchanged.
     *
     * The attempt bound is asserted inside the seam rather than after the call, because
     * the throw is the subject and nothing after it runs.
     */
    public function testACreateThatKeepsFailingStillRaisesAfterOneRetry(): void
    {
        $attempts = 0;
        $path = $this->tempDir . '/never/going/to/exist';

        $maker = new DirectoryMaker(
            maker: static function (string $directory) use (&$attempts): bool {
                $attempts++;
                self::assertLessThanOrEqual(2, $attempts, 'one create, one retry, no more');
                return false;
            },
            relister: static function (string $directory): void {},
        );

        // Callers and the lab record both quote this sentence; the retry does not reword it.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to create directory: ' . $path);

        $maker->ensureDirectoryExists($path);
    }

    /** A create that works first time costs no relist and no second attempt. */
    public function testTheHappyPathNeitherRelistsNorRetries(): void
    {
        $attempts = 0;
        $relists = 0;

        $maker = new DirectoryMaker(
            maker: static function (string $directory) use (&$attempts): bool {
                $attempts++;
                return true;
            },
            relister: static function (string $directory) use (&$relists): void {
                $relists++;
            },
        );

        $maker->ensureDirectoryExists($this->tempDir . '/fresh');

        self::assertSame(1, $attempts);
        self::assertSame(0, $relists, 'the relist belongs to the failure path only');
    }

    /**
     * The real relister reads the nearest ancestor that exists, and the retry then works.
     *
     * Driven with the production listing rather than a stand-in, so the walk itself is
     * covered: the target sits four levels below a directory that does exist, so the walk
     * has to climb past three absent levels to find it. The create succeeds on the retry,
     * which is the shape a stale lease produces once the lease is dropped.
     */
    public function testTheRealRelistClimbsToTheNearestAncestorAndTheRetryThenWorks(): void
    {
        $attempts = 0;
        $target = $this->tempDir . '/a/b/c/d';

        $maker = new DirectoryMaker(
            maker: static function (string $directory) use (&$attempts): bool {
                $attempts++;
                return $attempts > 1 && mkdir($directory, 0777, true);
            },
        );

        $maker->ensureDirectoryExists($target);

        self::assertSame(2, $attempts, 'the real relist returned and the retry ran');
        self::assertDirectoryExists($target);
        self::assertDirectoryExists($this->tempDir, 'the walk must not disturb what exists');
    }


    /** A refused create says which folder the system refused and what it said. */
    public function testARefusalSaysWhatTheSystemSaid(): void
    {
        $blocker = $this->tempDir . '/its-a-file';
        file_put_contents($blocker, 'x');

        $refusal = $this->maker->refusal($blocker . '/Season 01');

        self::assertStringStartsWith('the system refused it: ', $refusal);
        self::assertStringNotContainsString('mkdir()', $refusal);
        self::assertSame('', $this->maker->refusal($this->tempDir . '/fine'));
        self::assertFalse($this->maker->make($blocker . '/Season 01'));
    }

    public function testARefusalWithNothingSaidStillNamesTheRefusal(): void
    {
        $maker = new DirectoryMaker(maker: static fn(string $directory): bool => false, relister: static function (string $directory): void {});

        self::assertSame('the system refused it', $maker->refusal($this->tempDir . '/never'));
    }
}
