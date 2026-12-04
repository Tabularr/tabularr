<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Writing\ConfigJsonStore;
use App\Core\AppAddress;
use App\Core\Cache\VersionedCache;
use App\Core\Events\EventRecorder;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\ResultHandler;
use App\Web\Security\AppHostNames;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\HostNameGuard;
use App\Web\Security\RefusedHostNames;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * A real {@see HostNameGuard} over stubbed settings, for a test of a class that asks it.
 *
 * The computer is named `debian13` at 192.168.1.56, `$allowed` is Allowed Host Names,
 * `$trustedProxies` is Trusted Proxies and `$appAddress` is Tabularr Address.
 */
trait BuildsHostNameGuard
{
    private function hostNameGuard(string $allowed = '', string $trustedProxies = '', string $appAddress = ''): HostNameGuard
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturnCallback(static fn(string $key): string => match ($key) {
            AppHostNames::SETTING => $allowed,
            AppAddress::KEY       => $appAddress,
            default               => '',
        });
        $config->method('getSecurityTrustedProxies')->willReturn($trustedProxies);

        return new HostNameGuard(
            new AppHostNames(
                new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['debian13', '192.168.1.56']),
                $config,
                new AppAddress($config),
                false,
            ),
            new AuthPolicyFactory($config),
            $config,
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), self::createStub(VersionedCache::class), self::createStub(ResultHandler::class)),
            new RefusedHostNames(sys_get_temp_dir() . '/unused-refused-host-names.json'),
            self::createStub(EventRecorder::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
    }
}
