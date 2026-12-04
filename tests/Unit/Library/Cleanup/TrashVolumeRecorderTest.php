<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Config;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Cleanup\TrashVolumeRecorder;
use App\Library\Files\TrashLedgerCopies;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerPoller;
use Tests\Support\Files\InProcessTrashSurvey;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * Clean Up Tabularr Data records the volume of each copy trashed before volumes were recorded. Only a copy
 * found on disk gets one, a silent root is left for the next pass, and the pass pages through
 * every row, so copies that never get a volume cannot hide the ones after them.
 */
final class TrashVolumeRecorderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testOnlyCopiesFoundOnDiskUnderAnAnsweringRootGetAVolume(): void
    {
        $base = PathNormalizer::normalize($this->createTemporaryDirectory('volume-recorder'));
        mkdir($base . '/trash/Task', 0777, true);
        mkdir($base . '/held/.trash', 0777, true);
        foreach (['trash/Task/a.mkv', 'trash/Task/d.mkv', 'held/.trash/c.mkv'] as $file) {
            file_put_contents($base . '/' . $file, 'x');
        }
        // Missing copies first in key order, more than one page of them, so a pass that stopped
        // at its first page would never reach the copies that can get a volume.
        $rows = [
            ['kind' => 'copy', 'row_id' => 1, 'trash_path' => $base . '/trash/Task/missing-1.mkv'],
            ['kind' => 'copy', 'row_id' => 2, 'trash_path' => $base . '/trash/Task/missing-2.mkv'],
            ['kind' => 'copy', 'row_id' => 3, 'trash_path' => '/outside/every/root.mkv'],
            ['kind' => 'file', 'row_id' => 4, 'trash_path' => $base . '/held/.trash/c.mkv'],
            ['kind' => 'file', 'row_id' => 5, 'trash_path' => 'Task/a.mkv'],
            ['kind' => 'file', 'row_id' => 6, 'trash_path' => $base . '/trash/Task/d.mkv'],
        ];
        $recorded = [];
        $ledger = self::createStub(TrashLedgerCopies::class);
        $ledger->method('withoutVolume')->willReturnCallback(static function (int $limit, string $afterKind = '', int $afterId = 0) use ($rows): Result {
            $after = array_values(array_filter($rows, static fn(array $row): bool => [$row['kind'], $row['row_id']] > [$afterKind, $afterId]));

            return Result::successWithArray(array_slice($after, 0, $limit));
        });
        $ledger->method('recordVolume')->willReturnCallback(static function (string $kind, int $rowId, string $volume) use (&$recorded): Result {
            $recorded[$kind . ':' . $rowId] = $volume;

            return Result::successWithInt(1);
        });
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($base . '/trash');
        $poller = new HeldPathAnswerPoller();
        $poller->hold($base . '/held/.trash');
        $locations = TrashLocationsFactory::forConfig($config, poller: $poller);

        $result = (new TrashVolumeRecorder($ledger, $locations, new InProcessTrashSurvey($locations, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class), batch: 2))->run();

        $volume = (new VolumeIdentity())->of($base . '/trash/Task');
        if ($volume === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        // The held root's copy waits. The two answered as missing stay unrecorded and do not wait.
        self::assertSame(['recorded' => 2, 'waiting' => 1], $result->getValue());
        self::assertSame(['file:5' => $volume, 'file:6' => $volume], $recorded);
        $asked = array_filter($poller->calls, static fn(array $call): bool => in_array($base . '/held/.trash', $call['paths'], true));
        self::assertCount(1, $asked, 'A silent root is asked once a pass.');
    }

    public function testALedgerReadThatFailsFailsThePass(): void
    {
        $ledger = self::createStub(TrashLedgerCopies::class);
        $ledger->method('withoutVolume')->willReturn(Result::databaseFailure('locked'));
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn('');

        $result = (new TrashVolumeRecorder($ledger, $locations = TrashLocationsFactory::forConfig($config), new InProcessTrashSurvey($locations, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class)))->run();

        self::assertTrue($result->isFailure());
    }
}
