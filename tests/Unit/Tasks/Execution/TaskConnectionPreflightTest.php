<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskConnectionPreflight;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * Run Task labels a task with the connected services that serve it and refuses it when none
 * does. A media manager is narrowed by the task's media kinds, a per-server task by its server
 * type, and a task that declares no connection is never labeled or refused.
 */
final class TaskConnectionPreflightTest extends TestCase
{
    public function testTheLabelsNameTheConnectedServicesThatServeTheTask(): void
    {
        $preflight = new TaskConnectionPreflight(StubConnectionRegistry::withTypes('sonarr', 'lidarr', 'plex')->providers());
        $sonarr = ['type' => 'sonarr', 'label' => 'Sonarr'];

        self::assertSame([$sonarr], $preflight->connectedServices(self::definition([ConnectionRole::MediaManager], [MediaKind::Series, MediaKind::Movie])));
        self::assertSame([$sonarr, ['type' => 'lidarr', 'label' => 'Lidarr']], $preflight->connectedServices(self::definition([ConnectionRole::MediaManager])));
        self::assertSame([['type' => 'plex', 'label' => 'Plex']], $preflight->connectedServices(self::definition([ConnectionRole::MediaServer])));
        self::assertSame([], $preflight->connectedServices(self::definition([])));
    }

    public function testATaskIsRefusedWhenNoServingServiceIsConnected(): void
    {
        $preflight = new TaskConnectionPreflight(StubConnectionRegistry::withTypes('lidarr')->providers());
        $definition = self::definition([ConnectionRole::MediaManager], [MediaKind::Series]);

        self::assertSame('No Sonarr is connected', $preflight->missing($definition));
        self::assertSame('Find Things cannot run: no Sonarr is connected. ' . TaskConnectionPreflight::FIX_HINT, $preflight->refusal($definition));
        self::assertSame('No Plex, Jellyfin, or Emby is connected', $preflight->missing(self::definition([ConnectionRole::MediaServer])));
    }

    public function testAnEnabledConnectionWithNoApiKeyIsNamedInTheRefusal(): void
    {
        $definition = self::definition([ConnectionRole::MediaManager], [MediaKind::Series]);
        $keyless = new TaskConnectionPreflight(StubConnectionRegistry::of([StubConnectionRegistry::connection('sonarr', apiKey: '')])->providers());

        self::assertSame('The connection "Sonarr" has no API key', $keyless->missing($definition));
        self::assertSame(TaskConnectionPreflight::FIX_KEY, $keyless->fix($definition));
        self::assertSame(
            'Find Things cannot run: the connection "Sonarr" has no API key. Enter the key under ' . NameMark::of(SettingsPath::Connections->value) . '.',
            $keyless->refusal($definition),
        );

        $other = new TaskConnectionPreflight(StubConnectionRegistry::of([StubConnectionRegistry::connection('lidarr', apiKey: '')])->providers());
        self::assertSame('No Sonarr is connected', $other->missing($definition));
        self::assertSame(TaskConnectionPreflight::FIX_ADD, $other->fix($definition));
    }

    public function testATaskNeedingNoConnectionIsNeverRefused(): void
    {
        $preflight = new TaskConnectionPreflight(StubConnectionRegistry::empty()->providers());

        self::assertNull($preflight->missing(self::definition([])));
        self::assertNull($preflight->refusal(self::definition([])));
    }

    public function testAPerServerTaskNeedsItsOwnServer(): void
    {
        $preflight = new TaskConnectionPreflight(StubConnectionRegistry::withTypes('plex')->providers());
        $jellyfin = self::definition([ConnectionRole::MediaServer], [], 'jellyfin');

        self::assertSame('No Jellyfin is connected', $preflight->missing($jellyfin));
        self::assertNull($preflight->missing(self::definition([ConnectionRole::MediaServer], [], 'plex')));
    }

    /**
     * @param list<ConnectionRole> $roles
     * @param list<MediaKind> $kinds
     */
    private static function definition(array $roles, array $kinds = [], ?string $mediaServerType = null): TaskDefinition
    {
        return new TaskDefinition(
            '0c0ffee2',
            'App\\Tasks\\User\\Find\\FindThings',
            'Find Things',
            'desc',
            true,
            true,
            1,
            TaskDefinition::SCOPE_USER,
            [],
            [],
            mediaServerType: $mediaServerType,
            requiredConnections: $roles,
            connectionKinds: $kinds,
        );
    }
}
