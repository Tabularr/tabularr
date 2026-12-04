<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;
use PHPUnit\Framework\TestCase;

/** Only a processing queue verdict carries a connection type. */
final class FileUseVerdictTest extends TestCase
{
    public function testAProcessingQueueCarriesItsConnectionTypeAndKeepsItsReason(): void
    {
        $verdict = FileUseVerdict::inUse('probe', 'Queued for conversion', FileUseCause::ProcessingQueue, connectionType: 'fakeprocessor');

        self::assertSame(FileUseCause::ProcessingQueue, $verdict->cause);
        self::assertSame('fakeprocessor', $verdict->connectionType);
        self::assertSame('Queued for conversion (probe)', $verdict->describe());
    }

    public function testTheOtherChecksDoNotCarryAConnectionType(): void
    {
        foreach (FileUseCause::cases() as $cause) {
            if ($cause->carriesConnectionType()) {
                continue;
            }
            $verdict = FileUseVerdict::inUse('probe', 'Busy', $cause, connectionType: 'fakeprocessor');

            self::assertSame($cause, $verdict->cause);
            self::assertNull($verdict->connectionType);
        }
    }

    public function testTheConnectionTypeIsOptional(): void
    {
        self::assertNull(FileUseVerdict::inUse('probe', 'Busy', FileUseCause::ProcessingQueue)->connectionType);
        self::assertNull(FileUseVerdict::inUse('probe', 'Busy')->connectionType);
        self::assertNull(FileUseVerdict::free('probe')->connectionType);
        self::assertNull(FileUseVerdict::unknown('probe', 'Offline')->connectionType);
    }
    public function testDescribeNamesTheSourceOnceEvenWhenItsCaseDiffers(): void
    {
        foreach (FileUseCause::cases() as $cause) {
            self::assertSame('tdarr has it staged or queued', FileUseVerdict::inUse('Tdarr', 'tdarr has it staged or queued', $cause)->describe());
            self::assertSame('busy (probe)', FileUseVerdict::inUse('probe', 'busy', $cause)->describe());
        }
    }

}
