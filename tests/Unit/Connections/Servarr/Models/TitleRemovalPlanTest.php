<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Models\TitleRemovalPlan;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/** The removal report names the connection by its catalog label. */
final class TitleRemovalPlanTest extends TestCase
{
    public function testServiceNameUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $meta = ServarrTypeMeta::forType('sonarr');
            self::assertNotNull($meta);
            $context = new ServarrContext($meta, '/tv/Show', 'http://arr', 'key', 1);
            $plan = new TitleRemovalPlan('/tv/Show', $context, 7, null, false);
            self::assertSame('Fake Server', $plan->serviceName());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

}
