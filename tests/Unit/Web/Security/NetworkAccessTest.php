<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\SettingsRegistry;
use App\Web\Security\NetworkAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Parsing `security_network_access`, where a value nobody meant must never widen access. */
final class NetworkAccessTest extends TestCase
{
    /** @return iterable<string, array{string, NetworkAccess}> */
    public static function settingValues(): iterable
    {
        yield 'local_only'                => ['local_only', NetworkAccess::LocalOnly];
        yield 'anywhere'                  => ['anywhere', NetworkAccess::Anywhere];
        yield 'case and whitespace'       => ['  AnyWhere ', NetworkAccess::Anywhere];
        yield 'an unknown value'          => ['everywhere', NetworkAccess::LocalOnly];
        yield 'blank'                     => ['', NetworkAccess::LocalOnly];
        yield 'a near miss of anywhere'   => ['any where', NetworkAccess::LocalOnly];
    }

    #[DataProvider('settingValues')]
    public function testFromSetting(string $value, NetworkAccess $expected): void
    {
        self::assertSame($expected, NetworkAccess::fromSetting($value));
    }

    /** The registry default is the narrow answer, which is what an upgrade starts at. */
    public function testTheRegistryDefaultIsLocalOnly(): void
    {
        self::assertSame(NetworkAccess::LocalOnly->value, SettingsRegistry::defaultFor('security_network_access'));
    }
}
