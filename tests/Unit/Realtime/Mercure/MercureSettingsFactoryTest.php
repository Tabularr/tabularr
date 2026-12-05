<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\MercureConfigDefaults;
use App\Realtime\Mercure\MercureSettingsFactory;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MercureSettingsFactoryTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    private const array MERCURE_ENV_KEYS = [
        'MERCURE_HUB_URL', 'MERCURE_SUBSCRIBE_URL',
        'MERCURE_PUBLISHER_JWT_KEY', 'MERCURE_SUBSCRIBER_JWT_KEY',
        'MERCURE_JWT', 'MERCURE_PUBLISH_ENABLED',
    ];

    protected function setUp(): void
    {
        // The factory resolves env → config.json; isolate these tests from any
        // MERCURE_* env vars a sibling test may have set via propagateToEnvironment().
        foreach (self::MERCURE_ENV_KEYS as $key) {
            putenv($key);
        }
        $this->pinTemporaryDataRoot();
    }

    protected function tearDown(): void
    {
        foreach (self::MERCURE_ENV_KEYS as $key) {
            putenv($key);
        }
        $this->unpinTemporaryDataRoot();
    }

    /**
     * A config.json that names `$port`, served by a Caddyfile rendered into the data root on that
     * port, as every installed Tabularr renders one before its server starts.
     *
     * @return Config&Stub
     */
    private function configWith(MercureConfigDefaults $defaults, int $port = 7676): Config
    {
        self::renderCaddyfile($port);
        $config = self::createStub(Config::class);
        $config->method('getMercureConfigDefaults')->willReturn($defaults);
        $config->method('fileSettingInt')->willReturnMap([['server.port', $port]]);

        return $config;
    }

    private static function renderCaddyfile(int $port): void
    {
        $path = AppDataRoot::caddyfilePath();
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, "{
	admin off
}

:{$port} {
	root * /app/web
}
");
    }

    /**
     * A command on a data root no server of this install renders a Caddyfile into, such as
     * bin/migrate.php on a copy of a database, publishes nowhere. Its config.json names the
     * default port, 7676, which is the port of the Tabularr installed on the same computer, and
     * that install's hub refused the publish with a 401.
     */
    public function testWithoutARenderedCaddyfileNothingIsPublished(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getMercureConfigDefaults')->willReturn(new MercureConfigDefaults('', 'pub', 'sub', ''));
        $config->method('fileSettingInt')->willReturnMap([['server.port', 7676]]);

        $settings = (new MercureSettingsFactory($config))->create();

        self::assertSame('', $settings->hubUrl);
        self::assertFalse($settings->enabled);
        self::assertFalse($settings->canQueryPresence());
        self::assertSame('', $settings->subscribeBaseUrl);
    }

    /** A development server that renders its Caddyfile elsewhere names its own hub in the environment. */
    public function testWithoutARenderedCaddyfileTheEnvironmentStillNamesTheHub(): void
    {
        putenv('MERCURE_HUB_URL=http://localhost:8351/.well-known/mercure');
        $config = self::createStub(Config::class);
        $config->method('getMercureConfigDefaults')->willReturn(new MercureConfigDefaults('', 'pub', '', ''));
        $config->method('fileSettingInt')->willReturnMap([['server.port', 7676]]);

        $settings = (new MercureSettingsFactory($config))->create();

        self::assertSame('http://127.0.0.1:8351/.well-known/mercure', $settings->hubUrl);
        self::assertTrue($settings->enabled);
    }

    /**
     * Tabularr publishes to its own Caddy site, so the hub address is the loopback address on the
     * port its rendered Caddyfile names. A config.json an earlier version wrote still names the
     * hub on 7676, and that key is not read, so a port changed in one edit carries live updates
     * with it once the restart renders the Caddyfile again.
     */
    public function testTheHubIsThisSitesLoopbackAddressOnTheRenderedPort(): void
    {
        self::renderCaddyfile(7777);
        $directory = $this->createTemporaryDirectory('mercure-hub-port');
        file_put_contents($directory . '/config.json', (string) json_encode([
            'schema_version' => 4,
            'global_config' => [
                'server.port' => 7777,
                'mercure_hub_url' => 'http://127.0.0.1:7676/.well-known/mercure',
                'mercure_publisher_jwt_key' => 'pub',
            ],
        ], JSON_THROW_ON_ERROR));

        $settings = (new MercureSettingsFactory(new Config([], $directory . '/config.json')))->create();

        self::assertSame('http://127.0.0.1:7777/.well-known/mercure', $settings->hubUrl);
        self::assertSame('http://127.0.0.1:7777/.well-known/mercure/subscriptions', $settings->subscriptionsApiUrl());
    }

    public function testCreatesSettingsFromConfig(): void
    {
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'test-key-123',
            '',
            '',
        ));

        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertStringContainsString('127.0.0.1', $settings->hubUrl);
        $this->assertNull($settings->jwt);
        $this->assertSame('test-key-123', $settings->publisherKey);
        $this->assertTrue($settings->enabled);
        $this->assertTrue($settings->isLoopbackHub());
    }

    /**
     * The hub URL is canonicalised to 127.0.0.1 so the server-side publish bypasses any
     * proxy. A bracketed IPv6 loopback hub was not recognized as loopback at all, so it
     * was left alone, and then failed the proxy-bypass decision downstream too, since
     * that asked the same broken question a second time.
     */
    public function testABracketedIpv6LoopbackHubIsCanonicalised(): void
    {
        putenv('MERCURE_HUB_URL=http://[::1]:7676/.well-known/mercure');
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'test-key-123',
            '',
            '',
        ));

        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertSame('http://127.0.0.1:7676/.well-known/mercure', $settings->hubUrl);
        $this->assertTrue($settings->isLoopbackHub());
    }

    /** The control: a routable IPv6 hub must be left exactly as configured. */
    public function testARoutableIpv6HubIsLeftAlone(): void
    {
        putenv('MERCURE_HUB_URL=http://[2001:db8::1]:7676/.well-known/mercure');
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'test-key-123',
            '',
            '',
        ));

        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertSame('http://[2001:db8::1]:7676/.well-known/mercure', $settings->hubUrl);
        $this->assertFalse($settings->isLoopbackHub());
    }

    public function testCreatesSettingsWithPrebuiltJwt(): void
    {
        putenv('MERCURE_HUB_URL=https://mercure.example.com/.well-known/mercure');
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            '',
            '',
            'eyJhbGciOiJIUzI1NiJ9.prebuilt-jwt',
        ));

        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertSame('https://mercure.example.com/.well-known/mercure', $settings->hubUrl);
        $this->assertSame('eyJhbGciOiJIUzI1NiJ9.prebuilt-jwt', $settings->jwt);
        $this->assertNull($settings->publisherKey);
        $this->assertFalse($settings->isLoopbackHub());
    }

    /** With no key in config.json nothing signs, and the hub still has its address on the port. */
    public function testCreatesSettingsWithNoKeys(): void
    {
        $config = $this->configWith(new MercureConfigDefaults('', '', '', ''), 9123);

        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertSame('http://127.0.0.1:9123/.well-known/mercure', $settings->hubUrl);
        $this->assertNull($settings->jwt);
        $this->assertNull($settings->publisherKey);
        $this->assertNull($settings->subscriberKey);
        $this->assertFalse($settings->canQueryPresence());
    }

    public function testSubscribeBaseFallsBackToHubUrl(): void
    {
        putenv('MERCURE_HUB_URL=https://mercure.example.com/.well-known/mercure');
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            '',
            '',
            '',
        ));

        $settings = (new MercureSettingsFactory($config))->create();

        // No explicit subscribe URL → falls back to the (non-loopback) resolved hub URL.
        $this->assertSame('https://mercure.example.com/.well-known/mercure', $settings->subscribeBaseUrl);
    }

    public function testPublishDisabledViaEnv(): void
    {
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'key',
            '',
            '',
        ));

        putenv('MERCURE_PUBLISH_ENABLED=0');
        $settings = (new MercureSettingsFactory($config))->create();
        $this->assertFalse($settings->enabled);
    }

    /**
     * config.json is the sole store for the mercure_* keys. The app_settings overlay
     * is deliberately not consulted, so restoring a database backup can never
     * resurrect another deployment's hub URL or keys.
     */
    public function testDoesNotConsultTheDatabaseSettingsOverlay(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getMercureConfigDefaults')->willReturn(new MercureConfigDefaults(
            '',
            'file-key',
            '',
            '',
        ));
        $config->method('fileSettingInt')->willReturnMap([['server.port', 7676]]);
        $config->expects($this->never())->method('getStringSetting');
        self::renderCaddyfile(7676);

        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertSame('http://127.0.0.1:7676/.well-known/mercure', $settings->hubUrl);
        $this->assertSame('file-key', $settings->publisherKey);
    }

    /** A development server whose Caddy listens on another port names its hub in the environment. */
    public function testEnvOverridesTheAddressOnServerPort(): void
    {
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'file-key',
            '',
            '',
        ));

        putenv('MERCURE_HUB_URL=https://from-env.example.com/.well-known/mercure');
        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertSame('https://from-env.example.com/.well-known/mercure', $settings->hubUrl);
    }

    public function testResolvesSubscriberKeyAndEnablesPresenceQuery(): void
    {
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'pub-key',
            'sub-key',
            '',
        ));

        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertSame('sub-key', $settings->subscriberKey);
        $this->assertTrue($settings->canQueryPresence());
        $this->assertSame(
            'http://127.0.0.1:7676/.well-known/mercure/subscriptions',
            $settings->subscriptionsApiUrl(),
        );
    }

    /** The environment's keys win over config.json's, for a hub the install does not provision. */
    public function testTheEnvironmentsKeysWinOverConfigJson(): void
    {
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'file-jwt-key',
            'file-jwt-sub',
            '',
        ));

        putenv('MERCURE_PUBLISHER_JWT_KEY=env-pub-key');
        putenv('MERCURE_SUBSCRIBER_JWT_KEY=env-sub-key');
        $settings = (new MercureSettingsFactory($config))->create();

        $this->assertSame('env-pub-key', $settings->publisherKey);
        $this->assertSame('env-sub-key', $settings->subscriberKey);
    }

    /** A child has only its environment, so what a process exports is what its child resolves. */
    public function testAChildResolvesTheKeysItsParentPropagated(): void
    {
        $blank = $this->configWith(new MercureConfigDefaults('', '', '', ''));
        putenv('MERCURE_PUBLISHER_JWT_KEY=pub');
        putenv('MERCURE_SUBSCRIBER_JWT_KEY=sub');
        $parent = (new MercureSettingsFactory($blank))->create();
        putenv('MERCURE_PUBLISHER_JWT_KEY');
        putenv('MERCURE_SUBSCRIBER_JWT_KEY');

        $parent->propagateToEnvironment();
        $child = (new MercureSettingsFactory($blank))->create();

        $this->assertSame('pub', $child->publisherKey);
        $this->assertSame('sub', $child->subscriberKey);
    }

    /**
     * Env and config.json values are trimmed before the "is it set?" test. A trailing
     * space in a config.json string or an env var set from a shell heredoc otherwise
     * makes a blank value read as configured, and a hub URL of `" "` is a publisher
     * that posts to nowhere and reports success.
     *
     * Kills `MercureSettingsFactory.php:88:UnwrapTrim` and `:93:UnwrapTrim`.
     */
    public function testBlankEnvAndConfigValuesAreTrimmedBeforeBeingBelieved(): void
    {
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            '  cfg-key  ',
            '',
            '',
        ));
        putenv('MERCURE_PUBLISHER_JWT_KEY=   ');
        putenv('MERCURE_HUB_URL=  https://mercure.example.com/.well-known/mercure  ');

        $settings = (new MercureSettingsFactory($config))->create();

        self::assertSame('https://mercure.example.com/.well-known/mercure', $settings->hubUrl);
        self::assertSame('cfg-key', $settings->publisherKey, 'A whitespace-only env var must not win.');
    }

    /**
     * The loopback rewrite REBUILDS the URL, so each part it reads has to be the part it
     * found and not the fallback beside it. Inverting any of the three `?:` expressions
     * gives a URL that still looks plausible. `http://` on an `https` hub, the default
     * hub path in place of a custom one, an invented query, and the publisher then
     * posts to an address the hub does not serve.
     *
     * {@see testCreatesSettingsFromConfig()} cannot see it: its hub URL uses the scheme,
     * path and (absent) query the fallbacks already name.
     *
     * Kills `MercureSettingsFactory.php:106:Ternary`, `:108:Ternary` and `:109:Ternary`.
     */
    public function testTheLoopbackRewriteKeepsTheSchemePathAndQueryItFound(): void
    {
        putenv('MERCURE_HUB_URL=https://localhost:7676/hub?tenant=main');
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'k',
            '',
            '',
        ));

        $settings = (new MercureSettingsFactory($config))->create();

        self::assertSame('https://127.0.0.1:7676/hub?tenant=main', $settings->hubUrl);
    }

    /**
     * `MERCURE_PUBLISH_ENABLED` is read off an environment variable, which is text a
     * person typed: `TRUE`, `True` and ` true ` all mean true, and only the lowercased,
     * trimmed value is in the accepted list.
     *
     * Kills `MercureSettingsFactory.php:125:UnwrapTrim` and `:130:UnwrapStrToLower`.
     */
    public function testThePublishToggleIsCaseInsensitiveAndTrimmed(): void
    {
        $config = $this->configWith(new MercureConfigDefaults(
            '',
            'k',
            '',
            '',
        ));

        putenv('MERCURE_PUBLISH_ENABLED=TRUE');
        self::assertTrue((new MercureSettingsFactory($config))->create()->enabled, 'TRUE');

        putenv('MERCURE_PUBLISH_ENABLED=  true  ');
        self::assertTrue((new MercureSettingsFactory($config))->create()->enabled, 'padded true');

        putenv('MERCURE_PUBLISH_ENABLED=  0  ');
        self::assertFalse((new MercureSettingsFactory($config))->create()->enabled, 'padded 0');
    }

}
