<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use PHPUnit\Framework\TestCase;

/** Pins provider normalization and gateway selection. */
final class RemoteTagGatewayRegistryTest extends TestCase
{
    /** Provider names select the same gateway regardless of case or surrounding whitespace. */
    public function testProviderNamesNormalizeBeforeSelectingAGateway(): void
    {
        $servarr = self::createStub(RemoteTagGateway::class);
        $plex = self::createStub(RemoteTagGateway::class);
        $registry = new RemoteTagGatewayRegistry(['radarr' => $servarr, 'sonarr' => $servarr, 'lidarr' => $servarr, 'plex' => $plex]);
        foreach ([' SONARR ', ' RADARR ', ' LIDARR '] as $provider) {
            self::assertSame($servarr, $registry->forProvider($provider));
        }
        self::assertSame($plex, $registry->forProvider(' PLEX '));
        self::assertNull($registry->forProvider('jellyfin'));
        self::assertSame(['radarr', 'sonarr', 'lidarr', 'plex'], $registry->types());
    }
}
