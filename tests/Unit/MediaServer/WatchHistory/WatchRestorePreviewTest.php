<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory;

use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestorePreview;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchRestoreRequest;
use App\MediaServer\WatchHistory\WatchState;
use PHPUnit\Framework\TestCase;

/** What a dry run leaves for the dialog. */
final class WatchRestorePreviewTest extends TestCase
{
    public function testItReadsBackAsItWasWrittenAndCountsMoreThanItKeeps(): void
    {
        $report = new WatchRestoreReport();
        $preview = new WatchRestorePreview(9, 1_000, new WatchRestoreRequest(['1'], [7], true, true));
        for ($i = 0; $i < WatchRestorePreview::LINES + 5; $i++) {
            $line = new WatchRestoreLine('1', 'Robin', 'Episode ' . $i, new WatchState(true, 2, 500, 90_000, 8.0), new WatchState(), WatchRestoreAction::Change);
            $report->add($line);
            $preview->add($line);
        }
        foreach ([WatchRestoreAction::PlayedSince, WatchRestoreAction::AlreadyMore, WatchRestoreAction::OutsideTheSave, null] as $action) {
            $line = new WatchRestoreLine('2', 'Robin', 'Some Show', new WatchState(true, 1), $action === null ? null : new WatchState(true, 2), $action, $action === null ? 'The file is not on the server.' : '');
            $report->add($line);
            $preview->add($line);
        }
        $lost = new WatchRestoreLine('2', 'Robin', 'Marked by hand', new WatchState(false, 1, 500, 90_000), new WatchState(true, 1, 500), WatchRestoreAction::Change, '', new WatchState(false, 1, 500, 90_000));
        for ($i = 0; $i < WatchRestorePreview::LOSSES + 3; $i++) {
            $report->add($lost);
            $preview->add($lost);
        }
        $report->addUnread(new UnreadWatchAccount('Sam', 'Gone.', '3', true));
        $preview->finish($report);

        $read = WatchRestorePreview::fromArray($preview->toArray());

        self::assertEquals($preview, $read);
        self::assertCount(WatchRestorePreview::LINES, $read->lines(WatchRestorePreview::CHANGE));
        self::assertSame([205, 3, 1], array_map($read->total(...), [WatchRestorePreview::CHANGE, WatchRestorePreview::LEFT, WatchRestorePreview::MISSING]));
        self::assertSame(WatchRestorePreview::LOSSES + 3, $read->total(WatchRestorePreview::LOSE));
        self::assertCount(WatchRestorePreview::LOSSES, $read->lines(WatchRestorePreview::LOSE), 'They are listed after any number of other changes.');
        self::assertSame('Marked by hand', $read->lines(WatchRestorePreview::LOSE)[0]->label);
        self::assertSame(['Robin', 'Robin'], array_column($read->report()->counts(), 'name'), 'Two accounts of one name stay two.');
    }
}
