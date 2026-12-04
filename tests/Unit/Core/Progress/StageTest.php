<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Progress;

use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use PHPUnit\Framework\TestCase;

/**
 * The counter cell of a checklist row.
 *
 * A finished media server row counts no units, and its figure used to ride in the note, so
 * the message cell read `71 titles, 3,707 files · done` beside an empty counter cell.
 */
final class StageTest extends TestCase
{
    public function testACountedStageShowsDoneOverTotal(): void
    {
        $stage = new Stage('reconcile', 'Files', StageState::Done, 138_229, 138_229);

        self::assertSame('138,229 / 138,229', $stage->countLabel());
    }

    public function testAStageWithNoTotalShowsItsFigure(): void
    {
        $stage = new Stage('plex', 'Plex', StageState::Done, figure: '71 titles, 3,707 files');

        self::assertSame('71 titles, 3,707 files', $stage->countLabel());
    }

    public function testAStageWithNeitherShowsNothing(): void
    {
        self::assertSame('', (new Stage('plex', 'Plex', StageState::Active, null, null, 'Music'))->countLabel());
        self::assertSame('', (new Stage('plex', 'Plex', StageState::Done, 0, 0))->countLabel());
    }

    public function testACountWinsOverAFigure(): void
    {
        $stage = new Stage('sonarr', 'Sonarr', StageState::Done, 60, 60, '', null, '3 titles, 4 files');

        self::assertSame('60 / 60', $stage->countLabel());
    }

    public function testTheFigureSurvivesTheStoredSnapshotAndTheTimer(): void
    {
        $stage = (new Stage('emby', 'Emby', StageState::Done, figure: '54 titles, 2,764 files'))->withElapsedMs(24_000);
        $json = json_encode((new StageSnapshot([$stage]))->toArray(), JSON_THROW_ON_ERROR);
        $restored = StageSnapshot::fromJson($json, $problem)->stages[0];

        self::assertSame('54 titles, 2,764 files', $restored->figure);
        self::assertSame(24_000, $restored->elapsedMs);
        self::assertSame('', $restored->note);
    }

    public function testAChecklistWrittenBeforeTheFigureReadsAsNone(): void
    {
        $stage = Stage::fromArray(['key' => 'plex', 'label' => 'Plex', 'state' => 'done', 'note' => '']);

        self::assertSame('', $stage->figure);
        self::assertSame('', $stage->countLabel());
    }
}
