<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Watch;

use App\Core\Platform\HostPlatform;
use App\Library\Watch\DirectoryChangeWatch;
use App\Library\Watch\Kernel32DirectoryChanges;
use App\Library\Watch\WatchBackend;
use App\Library\Watch\WatchBackendFactory;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Watches a temporary folder through the backend the factory builds on Windows, with the
 * real opener child and the real kernel32 binding.
 */
#[RequiresOperatingSystemFamily('Windows')]
final class DirectoryChangeWatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** How long a wait for a line may last, which only a broken watch reaches. */
    private const int DEADLINE_SECONDS = 30;

    private string $root = '';

    private ?WatchBackend $watch = null;

    protected function setUp(): void
    {
        if (Kernel32DirectoryChanges::shared() === null) {
            self::markTestSkipped('FFI cannot reach kernel32 in this PHP.');
        }
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('directory-change-watch'));
    }

    protected function tearDown(): void
    {
        $this->watch?->stop();
    }

    public function testChangesUnderALocalRootArriveAsInotifyLines(): void
    {
        $watch = $this->startedWatch();

        mkdir($this->root . '/Show/Season 01', 0777, true);
        file_put_contents($this->root . '/Show/Season 01/ep1.mkv', 'x');
        rename($this->root . '/Show/Season 01/ep1.mkv', $this->root . '/Show/Season 01/ep2.mkv');
        mkdir($this->root . '/Show/.tmp');
        file_put_contents($this->root . '/Show/.tmp/remux.mkv', 'x');
        unlink($this->root . '/Show/.tmp/remux.mkv');
        rmdir($this->root . '/Show/.tmp');
        unlink($this->root . '/Show/Season 01/ep2.mkv');
        rmdir($this->root . '/Show/Season 01');

        $lines = $this->linesUntil($watch, 'DELETE,ISDIR|' . $this->root . '/Show/Season 01');

        self::assertSame([
            'CREATE,ISDIR|' . $this->root . '/Show',
            'CREATE,ISDIR|' . $this->root . '/Show/Season 01',
            'CREATE|' . $this->root . '/Show/Season 01/ep1.mkv',
            'MOVED_FROM|' . $this->root . '/Show/Season 01/ep1.mkv',
            'MOVED_TO|' . $this->root . '/Show/Season 01/ep2.mkv',
            'DELETE|' . $this->root . '/Show/Season 01/ep2.mkv',
            'DELETE,ISDIR|' . $this->root . '/Show/Season 01',
        ], array_values(array_unique(array_filter($lines, static fn(string $line): bool => !str_starts_with($line, 'CLOSE_WRITE|')))));
        self::assertContains('CLOSE_WRITE|' . $this->root . '/Show/Season 01/ep1.mkv', $lines);
    }

    /** Deleting a watched root ends its read, and the backend stops with a line naming it. */
    public function testDeletingTheWatchedRootEndsTheBackend(): void
    {
        $watch = $this->startedWatch();

        rmdir($this->root);
        $errors = [];
        $deadline = hrtime(true) + self::DEADLINE_SECONDS * 1e9;
        while ($watch->isRunning() && hrtime(true) < $deadline) {
            $errors = [...$errors, ...$watch->readLines(0.5)['errors']];
        }

        self::assertFalse($watch->isRunning());
        self::assertCount(1, $errors);
        self::assertStringStartsWith('Stopped watching ' . $this->root . ', because Windows ended its change reports', $errors[0]);
    }

    /**
     * A started backend whose root is armed. The opener child answers late under a loaded
     * machine, so the root counts as armed once a probe file's change arrives as a line, and
     * the probe's lines are read to its deletion before the test's own changes start.
     */
    private function startedWatch(): WatchBackend
    {
        $watch = (new WatchBackendFactory(HostPlatform::Windows))->forPaths([$this->root]);
        self::assertInstanceOf(DirectoryChangeWatch::class, $watch);
        $this->watch = $watch;
        self::assertTrue($watch->start()->isSuccess());

        $probe = $this->root . '/probe.txt';
        $armed = false;
        $deadline = hrtime(true) + self::DEADLINE_SECONDS * 1e9;
        for ($write = 0; !$armed && hrtime(true) < $deadline; $write++) {
            file_put_contents($probe, (string) $write);
            $output = $watch->readLines(0.2);
            self::assertSame([], $output['errors']);
            $armed = array_filter($output['events'], static fn(string $line): bool => str_ends_with($line, '|' . $probe)) !== [];
        }
        self::assertTrue($armed, 'The root never reported a change.');
        unlink($probe);
        $this->linesUntil($watch, 'DELETE|' . $probe);
        self::assertTrue($watch->isRunning());

        return $watch;
    }

    /** @return list<string> */
    private function linesUntil(WatchBackend $watch, string $last): array
    {
        $lines = [];
        $deadline = hrtime(true) + self::DEADLINE_SECONDS * 1e9;
        while (!in_array($last, $lines, true) && hrtime(true) < $deadline) {
            $output = $watch->readLines(0.5);
            self::assertSame([], $output['errors']);
            $lines = [...$lines, ...$output['events']];
        }

        return $lines;
    }
}
