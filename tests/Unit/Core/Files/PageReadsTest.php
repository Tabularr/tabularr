<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\PageReads;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Windows refuses to move a video while a program reads it, so a move asks the long reads a page
 * waits for to end, and only the reads of what moves.
 */
#[CoversClass(PageReads::class)]
final class PageReadsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $runtime = '';

    protected function setUp(): void
    {
        $this->runtime = $this->createTemporaryDirectory('page-reads');
    }

    public function testAMoveAsksTheReadsOfTheFileAndOfAFolderAboveItAndNoOther(): void
    {
        $reads = $this->reads(HostPlatform::Windows);
        $answers = $reads->during('/tv/Show/Season 01/one.mkv', function (\Closure $moves) use ($reads): array {
            $before = $moves();
            $this->askFor($reads, '/tv/Show/Season 01/two.mkv');
            $other = $moves();
            $this->askFor($reads, '/tv/Show/Season 0');
            $sameStart = $moves();
            $this->askFor($reads, '/tv/Show');

            return [$before, $other, $sameStart, $moves()];
        });

        self::assertSame([false, false, false, true], $answers);
        self::assertSame([], glob($this->runtime . '/page-reads/*'), 'A read that ended leaves nothing behind.');
    }

    /** The wait ends as soon as the read does, and a read whose process died is cleared away without a wait. */
    public function testAReadThatEndedHoldsNoMove(): void
    {
        $folder = $this->runtime . '/page-reads';
        mkdir($folder);
        file_put_contents($folder . '/7-dead.path', '/tv/one.mkv');
        file_put_contents($folder . '/7-dead.lock', '');

        $started = hrtime(true);
        $this->reads(HostPlatform::Windows)->letGoOf('/tv/one.mkv');

        self::assertLessThan(1_000, intdiv(hrtime(true) - $started, 1_000_000));
        self::assertSame([], glob($folder . '/*'));
    }

    /** Linux and macOS move a file that is being read, so the read goes on there and nothing is written. */
    public function testOnOtherSystemsTheReadGoesOn(): void
    {
        foreach ([HostPlatform::Linux, HostPlatform::MacOs] as $host) {
            $reads = $this->reads($host);
            $asked = $reads->during('/tv/one.mkv', function (\Closure $moves) use ($reads): bool {
                $reads->letGoOf('/tv/one.mkv');

                return $moves();
            });

            self::assertFalse($asked);
            self::assertDirectoryDoesNotExist($this->runtime . '/page-reads');
        }
    }

    /** Asks for the file as a move does, without the wait for a read that this very process runs. */
    private function askFor(PageReads $reads, string $path): void
    {
        new \ReflectionMethod($reads, 'ask')->invoke($reads, $path);
    }

    private function reads(HostPlatform $host): PageReads
    {
        return new PageReads(FileTransferFactory::silentLogger(), $host, $this->runtime);
    }
}
