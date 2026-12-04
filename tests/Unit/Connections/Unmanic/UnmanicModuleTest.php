<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Unmanic;

use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Unmanic\UnmanicConnectionTester;
use App\Connections\Unmanic\UnmanicModule;
use App\Connections\Unmanic\UnmanicQueueProbe;
use PHPUnit\Framework\TestCase;

/** The Unmanic module declares one processing type that needs no API key. */
final class UnmanicModuleTest extends TestCase
{
    public function testItDeclaresOneKeylessEncoderType(): void
    {
        self::assertEquals(
            [new ConnectionTypeDescriptor('unmanic', ConnectionRole::Processing, 'Unmanic', 8888, 'unmanic', null, apiKeyUse: ApiKeyUse::None)],
            UnmanicModule::descriptors(),
        );
    }

    public function testItListsItsTesterAndQueueProbe(): void
    {
        self::assertSame([UnmanicConnectionTester::class, UnmanicQueueProbe::class], UnmanicModule::services());
    }
}
