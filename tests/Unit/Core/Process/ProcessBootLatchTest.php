<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ProcessBootLatch;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The latch is what makes "once per boot" true for a FrankenPHP worker pool, whose
 * threads share a PID but not a single PHP static. So the marker file, not a
 * `static bool`, is the thing being tested. Its failure direction is tested too: a
 * latch that cannot write must let the banner through rather than silence it.
 */
final class ProcessBootLatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('boot-latch') . '/boot-latch';
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        foreach (scandir($this->directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            unlink($this->directory . '/' . $entry);
        }
    }

    private function latch(): ProcessBootLatch
    {
        return new ProcessBootLatch($this->directory . '/boot-banner.pid');
    }

    public function testFirstClaimSucceedsAndCreatesTheMarker(): void
    {
        self::assertTrue($this->latch()->claim(4242));
        self::assertFileExists($this->directory . '/boot-banner.pid');
        self::assertSame('4242', file_get_contents($this->directory . '/boot-banner.pid'));
    }

    /**
     *  The reason the class exists: every thread of a `worker num 4` pool reaches
     * the banner call with the same PID, and only one may get through.
     */
    public function testRepeatedClaimsFromTheSamePidAreRefused(): void
    {
        $latch = $this->latch();

        self::assertTrue($latch->claim(4242));
        self::assertFalse($latch->claim(4242));
        self::assertFalse($latch->claim(4242));
        // A separate instance, as each worker thread builds its own container.
        self::assertFalse($this->latch()->claim(4242));
    }

    /** A restart is a new process, and its boot deserves its own banner. */
    public function testADifferentPidClaimsAgain(): void
    {
        self::assertTrue($this->latch()->claim(4242));
        self::assertTrue($this->latch()->claim(4243));
        self::assertSame('4243', file_get_contents($this->directory . '/boot-banner.pid'));
        self::assertFalse($this->latch()->claim(4243));
    }

    /** A longer PID must not leave digits of the previous one behind. */
    public function testMarkerIsTruncatedNotOverwrittenInPlace(): void
    {
        self::assertTrue($this->latch()->claim(4242424));
        self::assertTrue($this->latch()->claim(77));

        self::assertSame('77', file_get_contents($this->directory . '/boot-banner.pid'));
        self::assertFalse($this->latch()->claim(77));
    }

    /** getmypid() can return false; an unusable identity must not cost the banner. */
    public function testAnUnusablePidClaims(): void
    {
        self::assertTrue($this->latch()->claim(0));
        self::assertTrue($this->latch()->claim(0));
    }

    /**
     *  Claim, don't suppress. A marker that cannot be created is a banner printed
     * more than once; a marker that fails closed is a boot diagnostic that silently
     * never appears. Much the worse of the two.
     */
    public function testClaimsWhenTheMarkerCannotBeWritten(): void
    {
        // A path whose parent is a FILE, so neither mkdir() nor fopen() can succeed
        // on any platform. Unlike a chmod-based fixture, which does nothing on
        // Windows and nothing at all when the suite runs as root.
        $blocker = $this->createTemporaryDirectory('boot-latch-blocker') . '/boot-latch-blocker';
        file_put_contents($blocker, 'not a directory');

        try {
            $latch = new ProcessBootLatch($blocker . '/nested/boot-banner.pid');

            self::assertTrue($latch->claim(4242));
            self::assertTrue($latch->claim(4242));
        } finally {
            unlink($blocker);
        }
    }
}
