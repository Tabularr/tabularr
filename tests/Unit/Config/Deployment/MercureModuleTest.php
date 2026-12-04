<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\MercureModule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading a FrankenPHP's Mercure module from `build-info`, and whether the app can be served by it.
 *
 * The fixtures are excerpts of `frankenphp build-info` from builds measured on 2026-10-08:
 * the Windows bundle 1.12.6, the Docker image `dunglas/frankenphp:php8.5` at 1.13.0 and the
 * GitHub release asset 1.12.7. The image base `deploy/docker/Dockerfile` pins, 1.13.1, was
 * read on 2026-10-11. Each picks its own Mercure version.
 */
final class MercureModuleTest extends TestCase
{
    private const string WINDOWS_BUNDLE_1_12_6 = "go\tgo1.26.0\n"
        . "path\tgithub.com/dunglas/frankenphp/caddy/frankenphp\n"
        . "dep\tgithub.com/dunglas/frankenphp\tv1.12.6\n"
        . "dep\tgithub.com/dunglas/mercure\tv0.24.2\th1:0uKT5XR/tkaGWhwUlXqjWek/0w+dY1n8HEY9Q8YB0hw=\n"
        . "dep\tgithub.com/dunglas/mercure/caddy\tv0.24.2\th1:QjdJXvyJQaOtrt/LSk4QoCdFmRbyTVMl72bqmAGFPxw=\n"
        . "build\t-ldflags=\"-extldflags=-fuse-ld=lld\"\n";

    private const string DOCKER_1_13_0 = "dep\tgithub.com/dunglas/frankenphp\tv1.13.0\n"
        . "dep\tgithub.com/dunglas/mercure\tv1.0.3\th1:pJuWX2Uo3HzJIBQ9JkOeKllZCub334Vb7EOY59KmTh0=\n"
        . "dep\tgithub.com/dunglas/mercure/caddy\tv1.0.3\th1:UmkOtF8rxW3Runyg8HKZyMuSNoAFi12QtOoi7o5BiIg=\n"
        . "build\t-buildmode=exe\n"
        . "build\t-tags=nobadger,nomysql,nopgx,deprecated_topic,deprecated_claim\n";

    private const string DOCKER_1_13_1 = "dep	github.com/dunglas/frankenphp	v1.13.1
"
        . "dep	github.com/dunglas/mercure	v1.1.1	h1:dcgO9E9bPY/6ZIjyCL+zJz9mFxgP0KQ2mCUjcaUXzR0=
"
        . "dep	github.com/dunglas/mercure/caddy	v1.1.1	h1:J0idZibSp/hJoX5Z8fPXJgEsBMnW1sqedzDzB1bkpBw=
"
        . "build	-tags=nobadger,nomysql,nopgx,deprecated_topic,deprecated_claim
";

    private const string RELEASE_ASSET_1_12_7 = "dep\tgithub.com/dunglas/frankenphp\tv1.12.7\n"
        . "dep\tgithub.com/dunglas/mercure\tv1.0.3\th1:pJuWX2Uo3HzJIBQ9JkOeKllZCub334Vb7EOY59KmTh0=\n"
        . "dep\tgithub.com/dunglas/mercure/caddy\tv1.0.3\th1:UmkOtF8rxW3Runyg8HKZyMuSNoAFi12QtOoi7o5BiIg=\n"
        . "build\t-buildmode=pie\n"
        . "build\t-tags=static_build,nobadger,nomysql,nopgx\n";

    /** Mercure 0.x refuses the issuer block while it parses the Caddyfile. */
    public function testMercureZeroIsRefusedWithTheVersionAndTheFix(): void
    {
        $module = MercureModule::fromBuildInfo('frankenphp.exe', self::WINDOWS_BUNDLE_1_12_6);

        self::assertSame('0.24.2', $module->version);
        $result = $module->check();
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('frankenphp.exe carries Mercure 0.24.2', $result->getMessage());
        self::assertStringContainsString('whose Mercure is 1.x, such as the 1.14.1 the packages bundle.', $result->getMessage());
        self::assertStringContainsString('"frankenphp.exe build-info"', $result->getMessage());
    }

    /** The legacy build tags no longer matter, so a 1.x build with or without them is served. */
    #[DataProvider('mercureOneBuilds')]
    public function testEveryMercureOneBuildIsServed(string $buildInfo, string $version): void
    {
        $module = MercureModule::fromBuildInfo('/usr/local/bin/frankenphp', $buildInfo);

        self::assertSame($version, $module->version);
        $result = $module->check();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('Mercure ' . $version, $result->getMessage());
    }

    /** @return array<string, array{string, string}> */
    public static function mercureOneBuilds(): array
    {
        return [
            'Docker 1.13.0, tagged'        => [self::DOCKER_1_13_0, '1.0.3'],
            'Docker 1.13.1, tagged'        => [self::DOCKER_1_13_1, '1.1.1'],
            'GitHub asset 1.12.7, untagged' => [self::RELEASE_ASSET_1_12_7, '1.0.3'],
        ];
    }

    public function testALaterMajorVersionIsRefused(): void
    {
        $buildInfo = str_replace('v1.0.3', 'v2.0.0', self::DOCKER_1_13_0);

        $result = MercureModule::fromBuildInfo('frankenphp', $buildInfo)->check();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Mercure 2.0.0', $result->getMessage());
        self::assertStringContainsString('the packages bundle, or update Tabularr.', $result->getMessage());
    }

    public function testABinaryWithoutMercureIsRefused(): void
    {
        $module = MercureModule::fromBuildInfo('frankenphp', "dep\tgithub.com/dunglas/frankenphp\tv1.13.0\n");

        self::assertNull($module->version);
        $result = $module->check();
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no Mercure module', $result->getMessage());
    }

    /** The caddy module parses the hub block, so the core module alone is not enough. */
    public function testOnlyTheCaddyModuleCounts(): void
    {
        $module = MercureModule::fromBuildInfo('frankenphp', "dep\tgithub.com/dunglas/mercure\tv1.0.3\n");

        self::assertNull($module->version);
    }

    public function testAReplacedModuleReportsTheReplacementVersion(): void
    {
        $buildInfo = "dep\tgithub.com/dunglas/mercure/caddy\tv0.24.2\n"
            . "=>\tgithub.com/example/mercure/caddy\tv1.0.3\th1:abc=\n"
            . "build\t-tags=deprecated_topic,deprecated_claim\n";

        $module = MercureModule::fromBuildInfo('frankenphp', $buildInfo);

        self::assertSame('1.0.3', $module->version);
    }

    /** @return array<string, array{string}> */
    public static function lineEndings(): array
    {
        return ['LF' => ["\n"], 'CRLF' => ["\r\n"]];
    }

    #[DataProvider('lineEndings')]
    public function testEitherLineEndingParses(string $newline): void
    {
        $module = MercureModule::fromBuildInfo('frankenphp', str_replace("\n", $newline, self::DOCKER_1_13_0));

        self::assertSame('1.0.3', $module->version);
    }

    public function testAReplacedModuleParsesAcrossWindowsLineEndings(): void
    {
        $module = MercureModule::fromBuildInfo('fixture', "dep\tgithub.com/dunglas/mercure/caddy\tv0.24.2\r\n=>\tgithub.com/example/mercure/caddy\tv1.0.3\th1:abc=\r\nbuild\t-tags=deprecated_topic,deprecated_claim\r\n");

        self::assertSame('1.0.3', $module->version);
    }
}
