<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\FileFlows;

use App\Connections\FileFlows\FileFlowsConnectionTester;
use App\Connections\FileFlows\FileFlowsModule;
use App\Connections\FileFlows\FileFlowsQueueProbe;
use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\TestCase;

/** The FileFlows module declares one processing type whose API key is the API token. */
final class FileFlowsModuleTest extends TestCase
{
    public function testItDeclaresOneEncoderTypeThatNeedsAKey(): void
    {
        self::assertEquals(
            [new ConnectionTypeDescriptor('fileflows', ConnectionRole::Processing, 'FileFlows', 19200, 'fileflows', null, apiKeyLocation: new ApiKeyLocation(SettingsPath::of('Config', 'API'), '/config/api'), credentialName: 'API token')],
            FileFlowsModule::descriptors(),
        );
        self::assertSame(ApiKeyUse::Required, FileFlowsModule::descriptors()[0]->apiKeyUse);
    }

    public function testItListsItsTesterAndQueueProbe(): void
    {
        self::assertSame([FileFlowsConnectionTester::class, FileFlowsQueueProbe::class], FileFlowsModule::services());
    }
}
