<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\MercureModuleProbe;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Runtime\FakeCommandOutputReader;

/**
 * Which binary the Caddyfile is rendered for, and reading its Mercure module.
 */
final class MercureModuleProbeTest extends TestCase
{
    /** @return array<string, array{?string, string, ?string}> */
    public static function binaries(): array
    {
        return [
            'a named binary wins'          => ['/usr/bin/frankenphp', '/usr/bin/php8.5', '/usr/bin/frankenphp'],
            'the bundled php-cli'          => [null, '/opt/tabularr/runtime/frankenphp/frankenphp', '/opt/tabularr/runtime/frankenphp/frankenphp'],
            'the Windows bundle'           => [null, 'C:\\Program Files\\Tabularr\\runtime\\FrankenPHP.exe', 'C:\\Program Files\\Tabularr\\runtime\\FrankenPHP.exe'],
            'a system PHP reads nothing'   => [null, '/usr/bin/php8.5', null],
            'a blank name falls through'   => ['  ', '/usr/local/bin/frankenphp', '/usr/local/bin/frankenphp'],
            'a lookalike name is not one'  => [null, '/opt/build/frankenphp-gnu', null],
        ];
    }

    #[DataProvider('binaries')]
    public function testTheBinaryIsTheNamedOneElseFrankenPhpsOwnPhpCli(?string $named, string $phpBinary, ?string $expected): void
    {
        self::assertSame($expected, MercureModuleProbe::binaryFor($named, $phpBinary));
    }

    public function testTheRunningBinaryIsPhpBinaryWhenPhpNamesIt(): void
    {
        self::assertSame('C:\\fp\\frankenphp.exe', MercureModuleProbe::runningBinary('C:\\fp\\frankenphp.exe', '/no/such/link'));
    }

    /** FrankenPHP's php-cli on Linux leaves PHP_BINARY empty, and the link is what names it. */
    public function testAnEmptyPhpBinaryFallsBackToTheExecutableLink(): void
    {
        self::assertSame('', MercureModuleProbe::runningBinary('', '/no/such/link'));
    }

    public function testTheProbeAsksTheBinaryForItsBuildInfo(): void
    {
        $reader = new FakeCommandOutputReader([
            '/usr/bin/frankenphp' => Result::successWithString(
                "dep\tgithub.com/dunglas/mercure/caddy\tv1.0.3\nbuild\t-tags=deprecated_topic,deprecated_claim\n",
            ),
        ]);

        $result = (new MercureModuleProbe($reader))->probe('/usr/bin/frankenphp');

        self::assertSame([['/usr/bin/frankenphp', 'build-info']], $reader->commands);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('1.0.3', $result->getValue()->version);
        self::assertSame('/usr/bin/frankenphp', $result->getValue()->binary);
    }

    public function testABuildInfoThatDoesNotRunIsAFailureNamingTheBinary(): void
    {
        $reader = new FakeCommandOutputReader([
            'frankenphp' => Result::commandFailure('"frankenphp build-info" exited with status 1.'),
        ]);

        $result = (new MercureModuleProbe($reader))->probe('frankenphp');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('frankenphp build-info', $result->getMessage());
    }

    public function testNamedBinariesAreTrimmedAndLookalikePrefixesAreRefused(): void
    {
        self::assertSame('/fixture/frankenphp', MercureModuleProbe::binaryFor(' /fixture/frankenphp ', '/php'));
        self::assertNull(MercureModuleProbe::binaryFor(null, '/fixture/notfrankenphp'));
        self::assertNull(MercureModuleProbe::binaryFor(null, '/fixture/notfrankenphp.exe'));
    }

}
