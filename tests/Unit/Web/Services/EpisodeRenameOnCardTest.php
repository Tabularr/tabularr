<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\EpisodeRenameState;
use App\MetadataProvider\EpisodeRename\SeriesRenamePlan;
use App\MetadataProvider\EpisodeRename\SeriesRenameStop;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Services\EpisodeRenameOnCard;
use PHPUnit\Framework\TestCase;

/**
 * 523 3 FILES-ON-DISK-OFFERS-A-RENAME-THE-TASK-STOPS: the card plans the rename of its series as the
 * Files on Disk panel's button queues it, so the panel says what the run will do, and it plans only
 * where the panel would offer the rename.
 */
final class EpisodeRenameOnCardTest extends TestCase
{
    public function testTheCardOpenOnTabularrsOrderPlansTheRenameAsTheTaskRunsIt(): void
    {
        $asked = [];
        $planner = self::createStub(EpisodeRenamePlanner::class);
        $planner->method('plan')->willReturnCallback(static function (int $titleId, string $order, bool $seasonFolders, bool $inPart) use (&$asked): Result {
            $asked[] = [$titleId, $order, $seasonFolders, $inPart];
            $conflict = static fn(string $path): EpisodeRenameFile => new EpisodeRenameFile(1, $path, 1, [17], [1], EpisodeRenameState::Conflict, 1, [9]);

            return Result::successWithObject(new SeriesRenamePlan(1, 'Jellystone!', '/tv/Jellystone!', 'Aired', SeriesRenameStop::files(EpisodeRenameState::Conflict), ['/a.mkv' => $conflict('/a.mkv'), '/b.mkv' => $conflict('/b.mkv')]));
        });
        $onCard = new EpisodeRenameOnCard($planner, new ResultHandler(self::createStub(LoggerInterface::class)));

        $row = $onCard->forCard(self::row(tabularr: 0), 'themoviedb|aired:');
        self::assertSame([[1, 'series', true, false]], $asked, 'The task\'s own options, on this series alone.');
        self::assertSame(['Two files would both be S01E09 in this order.', 0], [$row->renameStop, $row->renameFiles]);

        foreach (['' => self::row(tabularr: 0), 'themoviedb|dvd:' => self::row(tabularr: 0), 'themoviedb|aired:' => self::row(tabularr: 1)] as $order => $other) {
            self::assertNull($onCard->forCard($other, (string) $order)->renameFiles);
        }
        self::assertNull($onCard->forCard(self::row(tabularr: 0, managedBy: 'Sonarr'), 'themoviedb|aired:')->renameFiles, 'The panel says what Sonarr would do.');
        self::assertCount(1, $asked, 'A closed card, a card on another order, and a series Sonarr manages plan nothing.');
    }

    private static function row(int $tabularr, string $managedBy = ''): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(
            1,
            'Jellystone!',
            2021,
            '/tv/Jellystone!',
            'continuing',
            EpisodeOrderGroup::Needs,
            [1 => 2],
            [
                new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 9], new EpisodeOrderScore(0, 2, 0, 0, null), false),
                new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:', [1 => 18], new EpisodeOrderScore(2, 0, 0, 0, null), false),
            ],
            '',
            '',
            '',
            true,
            managedBy: $managedBy,
            usedBy: [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', $tabularr)],
        );
    }
}
