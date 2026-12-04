<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Connections\Registry\ScanRequests;
use PHPUnit\Framework\TestCase;

/** Connection choices survive serialization without the retired media server flag. */
final class ScanRequestsTest extends TestCase
{
    public function testMediaManagersDefaultAllAndIgnoreTheRetiredFlag(): void
    {
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            foreach ([[], ['scan_requests' => 'invalid']] as $choice) {
                $result = (new ConfigNormalizer())->normalizeConnections(['manager' => [
                    'type' => $type, 'address' => 'host', 'notify_on_changes' => false, ...$choice,
                ]]);
                self::assertTrue($result->isSuccess());
                self::assertSame(ScanRequests::All, $result->getValue()['manager']->scanRequests);
                self::assertArrayNotHasKey('notify_on_changes', $result->getValue()['manager']->toArray());
            }
        }
    }

    public function testMissingOrInvalidChoicesDefaultOffAndIgnoreTheRetiredFlag(): void
    {
        foreach ([[], ['scan_requests' => 'invalid']] as $choice) {
            $result = (new ConfigNormalizer())->normalizeConnections(['server' => [
                'type' => 'plex', 'address' => 'host', 'notify_on_changes' => true, ...$choice,
            ]]);
            self::assertTrue($result->isSuccess());
            self::assertSame(ScanRequests::Off, $result->getValue()['server']->scanRequests);
            self::assertArrayNotHasKey('notify_on_changes', $result->getValue()['server']->toArray());
        }
    }

    public function testChoicesSurviveSaveAndReloadWithOffOmitted(): void
    {
        $normalizer = new ConfigNormalizer();
        foreach (['plex', 'jellyfin', 'emby', 'sonarr', 'radarr', 'lidarr'] as $type) {
            foreach (ScanRequests::cases() as $choice) {
                $result = $normalizer->normalizeConnections(['server' => [
                    'type' => $type, 'address' => 'host', 'scan_requests' => $choice->value,
                    'notify_on_changes' => true,
                ]]);
                self::assertTrue($result->isSuccess());
                $connection = $result->getValue()['server'];
                self::assertSame($choice, $connection->scanRequests);
                self::assertArrayNotHasKey('notify_on_changes', $connection->toArray());
                $blob = $connection->toConfigArray();
                self::assertArrayNotHasKey('notify_on_changes', $blob);
                self::assertSame($choice !== \App\Connections\Registry\ConnectionTypeCatalog::scanRequestsDefault($type), isset($blob['scan_requests']));
                $reload = $normalizer->normalizeConnections(['server' => $blob]);
                self::assertTrue($reload->isSuccess());
                self::assertSame($choice, $reload->getValue()['server']->scanRequests);
            }
        }
    }
}
