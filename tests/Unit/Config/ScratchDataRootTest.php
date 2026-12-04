<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\ScratchDataRoot;
use App\Config\SettingsRegistry;
use App\Realtime\Mercure\MercureSettingsFactory;
use PHPUnit\Framework\TestCase;

/**
 * A data root a tool makes for itself names a port no Tabularr serves on.
 *
 * Tabularr publishes its events to the Mercure hub at the port its config.json names, and a copy of
 * a config.json that names none takes the default, 7676, which is the Tabularr installed on a
 * developer's computer. A corpus run on such a root sent its task events to that hub on 2026-12-03.
 */
final class ScratchDataRootTest extends TestCase
{
    public function testAScratchRootNamesAPortNoTabularrServesOn(): void
    {
        $config = ScratchDataRoot::config(['global_config' => ['server.port' => 7676, 'db_dir' => ''], 'libraries' => []]);

        $global = $config['global_config'] ?? null;
        self::assertIsArray($global);
        self::assertSame(ScratchDataRoot::PORT, $global['server.port'] ?? null);
        self::assertSame('', $global['db_dir'] ?? null);
        self::assertSame([], $config['libraries'] ?? null);
        self::assertNotSame(SettingsRegistry::defaultInt('server.port'), ScratchDataRoot::PORT);
        self::assertSame('http://127.0.0.1:1/.well-known/mercure', MercureSettingsFactory::hubUrlForPort(ScratchDataRoot::PORT));
    }

    public function testAConfigWithNoSettingsGetsThePortToo(): void
    {
        self::assertSame(['global_config' => ['server.port' => ScratchDataRoot::PORT]], ScratchDataRoot::config([]));
    }

    /** Every tool here that writes a data root of its own writes it through the one helper. */
    public function testTheToolsThatMakeADataRootNameTheScratchPort(): void
    {
        foreach (['tools/table-bench.php', 'tests/Support/Library/BootsTheAppOnItsOwnRoot.php'] as $file) {
            $source = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
            self::assertIsString($source);
            self::assertStringContainsString('ScratchDataRoot::config(', $source, $file);
        }
    }
}
