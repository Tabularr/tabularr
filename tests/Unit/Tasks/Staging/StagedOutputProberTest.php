<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Staging\StagedOutputProbe;
use App\Tasks\Staging\StagedOutputProber;
use PHPUnit\Framework\TestCase;

/** Staging reads metadata in memory and tolerates a refused probe. */
final class StagedOutputProberTest extends TestCase
{
    public function testMetadataIsReadForTheRequestedPathAndFailuresReturnNoProbe(): void
    {
        $service = $this->createMock(MediaInfoService::class);
        $service->expects($this->exactly(2))->method('getMediaInfoForPathInMemory')->with('/output.mkv')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new MediaInfoRecord(new MediaInfoGeneral(format: 'Matroska', duration: 12.5))),
            Result::commandFailure('probe refused'),
        );
        $prober = new StagedOutputProber($service, new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertEquals(new StagedOutputProbe('Matroska', 12.5), $prober->probe('/output.mkv'));
        self::assertNull($prober->probe('/output.mkv'));
    }
}
