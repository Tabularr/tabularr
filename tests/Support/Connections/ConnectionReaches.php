<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionReach;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\MockObject\Stub;
use Tests\Support\Logging\SpyLogger;

/**
 * A {@see ConnectionReach} whose connection monitor holds the given connections unavailable,
 * by id, and words dates in UTC and the default format. The test hands in the two stubs it
 * creates, because only a test case creates them.
 */
final class ConnectionReaches
{
    /** @param array<string, ConnectionOutage> $outages */
    public static function with(ConnectionHealthLedger&Stub $ledger, Config&Stub $config, array $outages = []): ConnectionReach
    {
        $ledger->method('outages')->willReturnCallback(static function (array $connections) use ($outages): Result {
            $held = [];
            foreach ($connections as $connection) {
                if ($connection instanceof Connection && isset($outages[$connection->id])) {
                    $held[$connection->id] = $outages[$connection->id];
                }
            }

            return Result::successWithArray($held);
        });
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.timezone' ? 'UTC' : SettingsRegistry::defaultFor($key),
        );

        return new ConnectionReach($ledger, new DateFormatterFactory($config, new AutomaticSettings()), new ResultHandler(new SpyLogger()));
    }
}
