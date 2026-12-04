<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LogFileInfo;
use App\Core\Logging\LogFileScope;
use PHPUnit\Framework\TestCase;

/**
 * {@see LogFileScope} decides which files the Settings → Logs table lists. Live is the
 * default, so an unknown or missing query value must fall back to it rather than to All.
 */
final class LogFileScopeTest extends TestCase
{
    public function testEachScopeKeepsItsOwnFiles(): void
    {
        $live = $this->file('app.log', false);
        $archive = $this->file('app.log.20260803-095848.gz', true);

        self::assertTrue(LogFileScope::Live->includes($live));
        self::assertFalse(LogFileScope::Live->includes($archive));
        self::assertFalse(LogFileScope::Archived->includes($live));
        self::assertTrue(LogFileScope::Archived->includes($archive));
        self::assertTrue(LogFileScope::All->includes($live));
        self::assertTrue(LogFileScope::All->includes($archive));
    }

    public function testAnUnknownOrMissingValueFallsBackToLive(): void
    {
        self::assertSame(LogFileScope::Live, LogFileScope::fromQuery(''));
        self::assertSame(LogFileScope::Live, LogFileScope::fromQuery('ARCHIVED'));
        self::assertSame(LogFileScope::Archived, LogFileScope::fromQuery('archived'));
        self::assertSame(LogFileScope::All, LogFileScope::fromQuery('all'));
    }

    public function testTheOptionsListLiveFirstBecauseItIsTheDefault(): void
    {
        self::assertSame(
            [
                ['value' => 'live', 'label' => 'Live'],
                ['value' => 'archived', 'label' => 'Archived'],
                ['value' => 'all', 'label' => 'All'],
            ],
            LogFileScope::options(),
        );
    }

    private function file(string $name, bool $isArchive): LogFileInfo
    {
        return new LogFileInfo($name, '/logs/' . $name, 10, 1750000000, $isArchive, $isArchive);
    }
}
