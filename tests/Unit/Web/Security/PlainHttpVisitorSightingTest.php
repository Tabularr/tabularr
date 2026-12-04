<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\PlainHttpVisitorSighting;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/** The observation behind a health check: a visitor from outside served over plain HTTP. */
final class PlainHttpVisitorSightingTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = UnusedTempPath::with('plain-http-visitor-', '.json');
    }

    protected function tearDown(): void
    {
        UnusedTempPath::sweep($this->path);
    }

    public function testRecordsTheAddress(): void
    {
        $sighting = new PlainHttpVisitorSighting($this->path, '100');

        $sighting->record('203.0.113.9');

        self::assertSame('203.0.113.9', $sighting->addressSeenByThisProcess());
    }

    public function testAnEmptyAddressIsNotRecorded(): void
    {
        (new PlainHttpVisitorSighting($this->path, '100'))->record('');

        self::assertFileDoesNotExist($this->path);
    }

    public function testAnEarlierServerProcessDoesNotCount(): void
    {
        (new PlainHttpVisitorSighting($this->path, '100'))->record('203.0.113.9');

        $afterRestart = new PlainHttpVisitorSighting($this->path, '101');
        self::assertNull($afterRestart->addressSeenByThisProcess());

        $afterRestart->record('198.51.100.7');
        self::assertSame('198.51.100.7', $afterRestart->addressSeenByThisProcess());
    }

    public function testKeepsTheFileWhileTheSameVisitorReturns(): void
    {
        $sighting = new PlainHttpVisitorSighting($this->path, '100');
        $sighting->record('203.0.113.9');
        touch($this->path, 1_000_000);
        clearstatcache();

        $sighting->record('203.0.113.9');
        clearstatcache();

        self::assertSame(1_000_000, filemtime($this->path));
    }

    public function testAnUnreadableFileIsNoSighting(): void
    {
        file_put_contents($this->path, 'not json');

        self::assertNull((new PlainHttpVisitorSighting($this->path, '100'))->addressSeenByThisProcess());
    }
}
