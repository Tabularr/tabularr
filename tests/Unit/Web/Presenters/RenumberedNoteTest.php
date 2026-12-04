<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\RenumberedNote;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RenumberedNote::class)]
final class RenumberedNoteTest extends TestCase
{
    public function testALiveRunAndADryRunSayWhatPlexLoses(): void
    {
        $dry = RenumberedNote::fromGroup('Plex', ['episodes' => 151, 'dry_run' => true, 'asked' => true]);
        $live = RenumberedNote::fromGroup('Plex', ['episodes' => 1, 'dry_run' => false, 'asked' => false]);

        self::assertSame('In Plex', $dry?->heading());
        self::assertSame('151 episodes get a new place. Posters and locks set by hand on them are lost. Plex is asked to scan and refresh each series.', $dry->text());
        self::assertSame('1 episode got a new place. Posters and locks set by hand on it are lost. Plex was not asked to scan, because Ask Connections to Rescan is off.', $live?->text());
        self::assertNull(RenumberedNote::fromGroup('Plex', []));
    }
}
