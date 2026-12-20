<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Config\Cli\RunOptions;
use App\Library\Files\MediaFileScopeRepository;
use App\MediaServer\MediaServerService;
use App\MediaServer\Sync\MediaServerAppChangeReads;
use App\MediaServer\Sync\MediaServerOwedReads;
use PHPUnit\Framework\TestCase;

/**
 * The reads a media server owes for the files a run changed are written once the read of those
 * files has ended. A write made while the read's statement is still open runs on the read's
 * snapshot, so a write another task commits meanwhile makes SQLite refuse it at once as
 * "database is locked", with no wait, and the titles of that batch were never read again.
 */
final class MediaServerAppChangeReadsTest extends TestCase
{
    public function testNoReadIsWrittenWhileTheFilesAreStillBeingRead(): void
    {
        /** @var bool $reading Whether the read of the files is open, which the read's callback sets. */
        $reading = false;
        $files = $this->createStub(MediaFileScopeRepository::class);
        $files->method('streamLiveFilesByFolderPaths')->willReturnCallback(
            static function (array $folders, callable $onFile) use (&$reading): bool {
                $reading = true;
                for ($id = 1; $id <= 1_234; $id++) {
                    $onFile($id, '/media/Show/' . $id . '.mkv');
                }
                $reading = false;

                return true;
            },
        );
        $written = [];
        $whileReading = 0;
        $owedReads = $this->createStub(MediaServerOwedReads::class);
        $owedReads->method('recordMisses')->willReturnCallback(
            static function (array $ids, array $services, bool $appChange) use (&$written, &$whileReading, &$reading): int {
                $whileReading += $reading ? 1 : 0;
                $written[] = [count($ids), $services, $appChange];

                return count($ids);
            },
        );
        $options = $this->createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(false);

        (new MediaServerAppChangeReads($files, $owedReads, $options))->record(['/media/Show']);

        self::assertSame(0, $whileReading);
        self::assertSame(
            [[500, MediaServerService::cases(), true], [500, MediaServerService::cases(), true], [234, MediaServerService::cases(), true]],
            $written,
        );
    }

    public function testADryRunWritesNothing(): void
    {
        $owedReads = $this->createMock(MediaServerOwedReads::class);
        $owedReads->expects(self::never())->method('recordMisses');
        $options = $this->createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);

        (new MediaServerAppChangeReads($this->createStub(MediaFileScopeRepository::class), $owedReads, $options))->record(['/media/Show']);
    }
}
