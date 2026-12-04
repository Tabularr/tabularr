<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tdarr;

use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Tdarr\TdarrConnectionTester;
use App\Connections\Tdarr\TdarrModule;
use App\Connections\Tdarr\TdarrQueueProbe;
use PHPUnit\Framework\TestCase;

/** The Tdarr module declares the one processing type, which cannot be told about changed files. */
final class TdarrModuleTest extends TestCase
{
    public function testItDeclaresItsTypesWithTodaysLabelsPortsAndFileChangeDefaults(): void
    {
        self::assertEquals(
            [
                new ConnectionTypeDescriptor('tdarr', ConnectionRole::Processing, 'Tdarr', 8265, 'tdarr', null, apiKeyUse: ApiKeyUse::Optional, headerTag: null),
            ],
            TdarrModule::descriptors(),
        );
    }

    public function testEveryIconItNamesShipsWithTheApp(): void
    {
        foreach (TdarrModule::descriptors() as $descriptor) {
            self::assertNotNull($descriptor->logo, $descriptor->type);
            self::assertFileExists(dirname(__DIR__, 4) . '/web/assets/img/logos/' . $descriptor->logo . '.svg');
        }
    }

    public function testItListsTheConnectionProbesOfItsTypes(): void
    {
        $services = TdarrModule::services();
        foreach ([
            TdarrConnectionTester::class,
            TdarrQueueProbe::class,
        ] as $service) {
            self::assertContains($service, $services);
        }
    }
}
