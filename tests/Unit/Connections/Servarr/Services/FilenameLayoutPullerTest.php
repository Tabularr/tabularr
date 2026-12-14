<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Clients\ServarrNamingConfigClient;
use App\Connections\Servarr\Models\ServarrNamingConfig;
use App\Connections\Servarr\Services\FilenameLayoutPuller;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class FilenameLayoutPullerTest extends TestCase
{
    /** @var AppSettingsRepository&MockObject */
    private AppSettingsRepository $repo;

    /** @var ServarrNamingConfigClient&MockObject */
    private ServarrNamingConfigClient $namingClient;

    protected function setUp(): void
    {
        $this->repo = $this->createMock(AppSettingsRepository::class);
        $this->namingClient = $this->createMock(ServarrNamingConfigClient::class);
    }

    public function testFetchDoesNotPersist(): void
    {
        $this->repo->expects(self::never())->method('upsertRaw');
        $this->namingClient->method('fetch')->willReturn(Result::successWithObject($this->naming()));

        $result = $this->puller()->fetch('sonarr');
        self::assertTrue($result->isSuccess());
        self::assertSame('{Series} {[Custom Formats]}', $result->getValue()['layout']);
        self::assertSame('Sonarr', $result->getValue()['connectionName']);
    }

    /**
     * An Automatic pull stores every Sonarr format whose source is Automatic, the folder formats
     * included, and leaves a format a person typed alone.
     */
    public function testAnAutomaticPullStoresEachAutomaticFormatAndLeavesATypedOne(): void
    {
        $this->namingClient->method('fetch')->willReturn(Result::successWithObject($this->naming()));
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'library.sonarr_anime_episode_format_source' ? 'manual' : 'automatic',
        );
        $saved = [];
        $this->repo->method('upsertRaw')->willReturnCallback(static function (string $key, string $value) use (&$saved): Result {
            $saved[$key] = $value;

            return Result::success('saved', LogLevel::Debug);
        });

        $result = $this->pullerWith([], $config)->pullIfAutomatic('sonarr');

        self::assertTrue($result->isSuccess());
        self::assertSame([
            'library.sonarr_episode_filename_layout' => '{Series} {[Custom Formats]}',
            'library.sonarr_daily_episode_format'    => '{Series} {Air-Date}',
            'library.sonarr_series_folder_format'    => '{Series TitleYear} {tvdb-{TvdbId}}',
            'library.sonarr_season_folder_format'    => 'Season {season:00}',
        ], $saved);
        self::assertSame('Season {season:00}', $result->getValue()['formats']['seasonFolderFormat'] ?? null);
    }

    private function naming(): ServarrNamingConfig
    {
        return new ServarrNamingConfig(
            'sonarr',
            'Sonarr',
            '{Series} {[Custom Formats]}',
            '{Series} {Air-Date}',
            '{Series} {absolute:000}',
            '',
            ['seriesFolderFormat' => '{Series TitleYear} {tvdb-{TvdbId}}', 'seasonFolderFormat' => 'Season {season:00}'],
        );
    }

    /**
     * A half-configured Sonarr AHEAD of the working one, which is the ordering that used
     * to break the pull: this took `getEnabledConnections('sonarr')[0]`, so the keyless
     * connection was the one it called, and it failed with a usable Sonarr sitting right
     * behind it. {@see ProviderAvailability} skips it.
     */
    public function testAKeylessConnectionAheadOfAWorkingOneIsSkipped(): void
    {
        $this->namingClient->method('fetch')->willReturn(Result::successWithObject($this->naming()));

        $result = $this->puller(
            self::connection('sonarr_broken', 'Sonarr Broken', apiKey: ''),
            self::connection('sonarr_main', 'Sonarr'),
        )->fetch('sonarr');

        self::assertTrue($result->isSuccess());
        self::assertSame('Sonarr', $result->getValue()['connectionName']);
    }

    /** An enabled connection with no credential is no connection at all, and says so. */
    public function testAnEnabledButUnusableConnectionCountsAsNone(): void
    {
        $this->namingClient->expects(self::never())->method('fetch');

        $result = $this->puller(self::connection('sonarr_broken', 'Sonarr Broken', apiKey: ''))
            ->fetch('sonarr');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('No usable sonarr connection', $result->getMessage());
    }

    /** Same rule on the maintenance path, where it is a no-op rather than a failure. */
    public function testAutomaticPullSkipsWhenNothingIsUsable(): void
    {
        $this->namingClient->expects(self::never())->method('fetch');
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn('automatic');

        $result = $this->pullerWith([self::connection('sonarr_broken', 'Sonarr Broken', apiKey: '')], $config)
            ->pullIfAutomatic('sonarr');

        self::assertTrue($result->isNoOp());
    }

    private static function connection(
        string $id,
        string $name,
        string $address = 'localhost',
        string $apiKey = 'key',
    ): Connection {
        return new Connection($id, $name, 'sonarr', true, $address, 8989, false, '', $apiKey, '');
    }

    private function puller(Connection ...$connections): FilenameLayoutPuller
    {
        return $this->pullerWith(array_values($connections), null);
    }

    /** @param list<Connection> $connections */
    private function pullerWith(array $connections, ?Config $config): FilenameLayoutPuller
    {
        if ($connections === []) {
            $connections = [self::connection('sonarr_main', 'Sonarr')];
        }
        $registry = self::createStub(ConnectionRegistry::class);
        // The real signature is `?string $type = null`, and ProviderAvailability calls it
        // with no argument at all. A callback typed `string $type` would blow up on
        // arity before the rule under test ever ran.
        $registry->method('getEnabledConnections')->willReturnCallback(
            static function (?string $type = null) use ($connections): array {
                return $type === null || $type === 'sonarr' ? $connections : [];
            },
        );
        $registry->method('buildConnectionBaseUrl')->willReturn('http://localhost:8989');

        $handler = self::createStub(ResultHandler::class);
        $handler->method('log')->willReturnCallback(static fn(Result $r): Result => $r);

        return new FilenameLayoutPuller(
            new ProviderAvailability($registry),
            new ServarrConnectionContextFactory($registry),
            $this->namingClient,
            $this->repo,
            $config ?? self::createStub(Config::class),
            $handler,
        );
    }
}
