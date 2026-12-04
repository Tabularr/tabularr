<?php

declare(strict_types=1);

namespace Tests\Support\Config;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Web\Config\WebSettingsReader;

/** Builds web readers over a real Config and optionally hydrates repository settings. */
trait BuildsWebSettings
{
    protected function settingsConfig(): Config
    {
        return new Config([], dirname(__DIR__, 3) . '/src/Config/.config.json.template');
    }

    protected function webSettings(?AppSettingsRepository $repository = null, ?Config $config = null): WebSettingsReader
    {
        $config ??= $this->settingsConfig();
        if ($repository !== null) {
            $cache = self::createStub(VersionedCache::class);
            $cache->method('get')->willReturnCallback(static fn(string $namespace, string $key, callable $loader): mixed => $loader());
            $handler = new ResultHandler(self::createStub(LoggerInterface::class));
            $result = (new ConfigSettingsHydrator($repository, $handler, $cache, new ConfigDocumentLoader()))
                ->hydrate($config)->log($handler, __METHOD__);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }
        return new WebSettingsReader($config);
    }
}
