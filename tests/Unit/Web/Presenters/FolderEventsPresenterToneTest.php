<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Utils\DateFormatterFactory;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\FolderEventsPresenter;
use App\Web\Services\FolderEvents\FolderEvent;
use App\Web\Services\FolderEvents\FolderEventGroup;
use App\Web\Services\FolderEvents\FolderEventKind;
use App\Web\Services\FolderEvents\FolderEventScope;
use App\Web\Services\FolderEvents\FolderFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tone of a folder event's badge, where a file that moved or was renamed is an ordinary event
 * and takes the info tone, because the warning tone means something is wrong or needs care.
 */
final class FolderEventsPresenterToneTest extends TestCase
{
    /** @return iterable<string, array{FolderEventKind, string}> */
    public static function moves(): iterable
    {
        yield 'a move' => [FolderEventKind::Moved, 'Moved'];
        yield 'a rename' => [FolderEventKind::Renamed, 'Renamed'];
    }

    #[DataProvider('moves')]
    public function testAMoveOrARenameTakesTheInfoTone(FolderEventKind $kind, string $label): void
    {
        $row = $this->row(new FolderEventGroup($kind, [new FolderEvent($kind, 1_700_000_000, self::file(1, 'Old.mkv'), self::file(2, 'New.mkv'))]));

        self::assertSame($label, $row['label']);
        self::assertSame(BadgeTone::Info, $row['tone']);
    }

    /** A file that left the library because it moved or was renamed reads as the move itself. */
    public function testARemovalBecauseTheFileMovedTakesTheInfoTone(): void
    {
        $old = self::file(1, 'Old.mkv', 'moved');
        $row = $this->row(new FolderEventGroup(FolderEventKind::Removed, [new FolderEvent(FolderEventKind::Removed, 1_700_000_000, $old, null, reason: 'moved')]));

        self::assertSame('Moved', $row['label']);
        self::assertSame(BadgeTone::Info, $row['tone']);
    }

    /** @return array<string, mixed> */
    private function row(FolderEventGroup $group): array
    {
        $presenter = new FolderEventsPresenter(new TaskRegistry(), new DateFormatterFactory(self::createStub(Config::class), new AutomaticSettings()));
        $rows = $presenter->rows([$group], new FolderEventScope(10, 'D:/TV/Show', 'D:/TV/Show', false), []);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private static function file(int $id, string $name, string $reason = ''): FolderFile
    {
        return new FolderFile($id, 10, 'episode', 'D:/TV/Show/' . $name, $name, 'mkv', 1024, null, '2026-12-05 10:00:00', 1_700_000_000, null, $reason);
    }
}
