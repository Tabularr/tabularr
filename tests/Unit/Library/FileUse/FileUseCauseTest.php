<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\FileUse\FileUseCause;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/** File-use counts name processing connections and keep the checks in their declared order. */
final class FileUseCauseTest extends TestCase
{
    public function testTdarrKeepsItsExactTextBeforeTheOtherChecks(): void
    {
        self::assertSame(
            '1,234 in progress or queued in Tdarr, 2 flagged by an encoder temp file, 3 with an incomplete media tail, 4 recently modified, 5 reported in use',
            FileUseCause::formatCounts([
                'other' => 5,
                'recent_modification' => 4,
                'incomplete_tail' => 3,
                'encoder_sibling' => 2,
                'tdarr' => 1234,
            ]),
        );
    }

    public function testEncoderAndMediaServerLabelsAndOrderComeFromTheInstalledCatalog(): void
    {
        $originalDescriptors = FakeConnectionModule::$descriptors;
        try {
            FakeConnectionModule::$descriptors = [
                new ConnectionTypeDescriptor('zprocessor', ConnectionRole::Processing, 'Frame Forge', 9001, null, null),
                new ConnectionTypeDescriptor('aprocessor', ConnectionRole::Processing, 'Queue Works', 9002, null, null),
                new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'Fake Server', 9003, null, ScanRequests::Off),
            ];
            ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);

            self::assertSame(
                '1 in progress or queued in Tdarr, 2 in progress or queued in Frame Forge, 3 in progress or queued in Queue Works, 6 playing in Fake Server, 4 flagged by an encoder temp file, 5 recently modified',
                FileUseCause::formatCounts([
                    'recent_modification' => 5,
                    'aprocessor' => 3,
                    'fakeserver' => 6,
                    'encoder_sibling' => 4,
                    'zprocessor' => 2,
                    'tdarr' => 1,
                ]),
            );
        } finally {
            FakeConnectionModule::$descriptors = $originalDescriptors;
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testEmptyAndNonPositiveCountsProduceNoPhrase(): void
    {
        self::assertSame('', FileUseCause::formatCounts([]));
        self::assertSame('', FileUseCause::formatCounts([
            'tdarr' => 0,
            'encoder_sibling' => -1,
            'unknown' => 2,
        ]));
    }
}
