<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Backup\SettingsBundle\MachineBundleSection;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Tmdb\TmdbAddress;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbConnectionTester;
use App\Connections\Tmdb\TmdbCredential;
use App\Connections\Tmdb\TmdbModule;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/**
 * TMDB's address is its own unless a development install names another in config.json, which a
 * lab stand-in answers, so a lab guest that holds no provider key and reaches no TMDB can still
 * show a fetch that changes a title's text.
 */
final class TmdbAddressTest extends TestCase
{
    private const string V3_KEY = '0123456789abcdef0123456789abcdef';

    private const string STAND_IN = 'http://192.168.1.50:8099/3';

    public function testTmdbsOwnAddressIsUsedWhileDevelopmentModeIsOff(): void
    {
        self::assertSame(TmdbModule::BASE_URL, (new TmdbAddress(self::config(false, self::STAND_IN)))->baseUrl());
        self::assertSame(TmdbModule::BASE_URL, (new TmdbAddress())->baseUrl());
    }

    public function testADevelopmentInstallSendsTmdbsRequestsToTheAddressConfigJsonNames(): void
    {
        self::assertSame(self::STAND_IN, (new TmdbAddress(self::config(true, self::STAND_IN . '/')))->baseUrl());
        self::assertSame(TmdbModule::BASE_URL, (new TmdbAddress(self::config(true, '')))->baseUrl());
    }

    #[DataProvider('notWebAddresses')]
    public function testAnAddressThatIsNoWebAddressLeavesTmdbsOwn(string $address): void
    {
        self::assertSame(TmdbModule::BASE_URL, (new TmdbAddress(self::config(true, $address)))->baseUrl());
    }

    /** @return iterable<string, array{string}> */
    public static function notWebAddresses(): iterable
    {
        yield 'no scheme' => ['192.168.1.50:8099/3'];
        yield 'another scheme' => ['ftp://192.168.1.50/3'];
        yield 'a file' => ['file:///etc/passwd'];
        yield 'no host' => ['http:///3'];
        yield 'words' => ['the stand-in'];
    }

    /**
     * The address receives the TMDB key every request carries, so a web login can never set it,
     * and no settings bundle or restore carries it to another install.
     */
    public function testOnlyAPersonEditingConfigJsonSetsTheAddress(): void
    {
        self::assertSame(SettingsRegistry::STORE_FILE, SettingsRegistry::storeFor(TmdbAddress::SETTING));
        self::assertContains(TmdbAddress::SETTING, SettingsRegistry::HAND_EDITED_KEYS);
        self::assertContains(TmdbAddress::SETTING, MachineBundleSection::NEVER_TRAVELS);
    }

    public function testTheClientAndTheConnectionTestSendTheirRequestsToTheAddress(): void
    {
        $clock   = new RecordingSleeper();
        $address = new TmdbAddress(self::config(true, self::STAND_IN));
        $http    = TmdbFixtures::client([TmdbFixtures::response('authentication'), TmdbFixtures::response('authentication')]);

        $client = new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), new SpyLogger()), $address);
        $read = $client->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/authentication', [], new MetadataProviderPass());
        $tester = new TmdbConnectionTester(new ConnectionHttp($http, new SpyLogger()), new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), $address);
        $check = $tester->test(TmdbModule::TYPE, ['api_key' => self::V3_KEY], []);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertTrue($check->isSuccess(), $check->getMessage());
        self::assertCount(2, $http->sent);
        self::assertStringStartsWith(self::STAND_IN . '/authentication?', $http->sent[0]['url']);
        self::assertStringStartsWith(self::STAND_IN . '/authentication?', $http->sent[1]['url']);
    }

    private static function config(bool $developmentMode, string $address): Config
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturnCallback(static fn(string $key): bool => $key === 'development_mode' && $developmentMode);
        $config->method('fileSettingString')->willReturnCallback(static fn(string $key): string => $key === TmdbAddress::SETTING ? $address : '');

        return $config;
    }
}
