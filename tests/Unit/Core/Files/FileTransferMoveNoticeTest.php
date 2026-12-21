<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\MoveNotice;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;

/**
 * A move that Sonarr or Radarr makes because a run asked for it reaches the run's move notice as theirs, so
 * a stopped run writes it down as told to them and never asks them to rescan a folder they moved themselves,
 * while a move the task makes itself, and a batch written down ahead, reach it as the task's own.
 */
final class FileTransferMoveNoticeTest extends TestCase
{
    public function testAMoveSonarrOrRadarrMakesIsAnnouncedAsTheirs(): void
    {
        $notice = new class implements MoveNotice {
            /** @var list<array{string|null, string, bool}> */
            public array $files = [];

            /** @var list<list<array{string, string}>> */
            public array $ahead = [];

            public function beforeFileMove(?string $source, string $destination, bool $byMediaManager = false): void
            {
                $this->files[] = [$source, $destination, $byMediaManager];
            }

            public function beforeFolderMove(string $source, string $destination, bool $byMediaManager = false): void {}

            public function beforeFileMovesAhead(array $moves): void
            {
                $this->ahead[] = $moves;
            }
        };
        $transfer = FileTransferFactory::sameDeviceTelling($notice);

        $transfer->announceMove('/tv/Old/e1.mkv', '/tv/New/e1.mkv');
        $transfer->announceMovesAhead([['/tv/Old/e2.mkv', '/tv/New/e2.mkv']]);
        $transfer->announceMovesAhead([]);

        self::assertSame([['/tv/Old/e1.mkv', '/tv/New/e1.mkv', true]], $notice->files);
        self::assertSame([[['/tv/Old/e2.mkv', '/tv/New/e2.mkv']]], $notice->ahead, 'an empty batch tells nothing');
    }
}
