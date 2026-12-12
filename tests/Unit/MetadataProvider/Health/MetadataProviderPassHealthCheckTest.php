<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Health;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Health\MetadataProviderPassHealthCheck;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\MetadataProviderPassOutcome;
use App\MetadataProvider\Repositories\MetadataProviderPassRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;

/**
 * The Settings → Status rows for a metadata provider whose last pass was throttled or refused,
 * read through the real repository from an in-memory main and runtime schema, in UTC.
 */
final class MetadataProviderPassHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    private SqliteConnection $db;

    private MetadataProviderPassRepository $passes;

    private string $endedAt;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT NOT NULL, deleted_at TEXT)');
        $this->db->exec("INSERT INTO connections (id, config_key) VALUES (3, 'tmdb-3'), (4, 'tmdb-4'), (5, 'sonarr-5')");
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::metadataProviderPassStatements() as $sql) {
            $this->db->exec($sql);
        }
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->passes = new MetadataProviderPassRepository($mainDatabase, new SpyLogger(), new SqliteRunnerFactory());
        $this->endedAt = DbClock::fromTimestamp(DbClock::parse(DbClock::now()) - 3600);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testSilentWithoutARecordedPass(): void
    {
        self::assertSame([], $this->check([self::tmdb()])->issues());
    }

    public function testAFinishedPassBelowTheThresholdIsSilent(): void
    {
        $this->record(3, self::tmdb(), MetadataProviderPassOutcome::Finished, 500, SettingsRegistry::METADATA_PROVIDER_THROTTLED_ANSWER_WARNING - 1);

        self::assertSame([], $this->check([self::tmdb()])->issues());
    }

    public function testAFinishedPassAtTheThresholdWarnsWithItsCounts(): void
    {
        $count = SettingsRegistry::METADATA_PROVIDER_THROTTLED_ANSWER_WARNING;
        $this->record(3, self::tmdb(), MetadataProviderPassOutcome::Finished, 1500, $count);

        self::assertEquals([
            new HealthIssue(
                key: MetadataProviderPassHealthCheck::THROTTLED_KEY,
                severity: HealthSeverity::Warning,
                title: 'TMDB is throttling requests',
                message: '"TMDB" answered 429 Too Many Requests to ' . $count . ' of 1,500 requests in the pass of ' . $this->endedAt
                    . '. Each 429 waits before its retry, so a pass takes longer and fetches less. The next pass resumes,'
                    . ' and this clears after one that finishes with fewer than ' . $count . '.',
                actionUrl: '/settings/connections',
                actionLabel: 'Open Connections',
            ),
        ], $this->check([self::tmdb()])->issues());
    }

    public function testAPassThatRateLimitsEndedWarnsWhateverItsCount(): void
    {
        $this->record(3, self::tmdb(), MetadataProviderPassOutcome::RateLimited, 40, 12);

        $issues = $this->check([self::tmdb()])->issues();

        self::assertCount(1, $issues);
        self::assertSame(MetadataProviderPassHealthCheck::THROTTLED_KEY, $issues[0]->key);
        self::assertStringStartsWith(
            '"TMDB" kept answering 429 Too Many Requests after every retry, so the pass of ' . $this->endedAt . ' stopped early. It answered 429 to 12 of its 40 requests.',
            $issues[0]->message,
        );
    }

    public function testARefusedKeyIsItsOwnRowAndSeveralProvidersShareOne(): void
    {
        $other = new Connection('tmdb-4', 'TMDB Backup', FakeMetadataProviderTitles::TYPE, true, '', 443, true, '', 'own-key', '');
        $this->record(3, self::tmdb(), MetadataProviderPassOutcome::KeyRefused, 1, 0);
        $this->record(4, $other, MetadataProviderPassOutcome::RateLimited, 9, 9);

        $issues = $this->check([self::tmdb(), $other])->issues();

        self::assertSame([MetadataProviderPassHealthCheck::KEY_REFUSED_KEY, MetadataProviderPassHealthCheck::THROTTLED_KEY], array_map(static fn(HealthIssue $issue): string => $issue->key, $issues));
        self::assertSame('TMDB refused its API key', $issues[0]->title);
        self::assertSame(
            '"TMDB" refused its API key in the pass of ' . $this->endedAt . ', so the pass stopped. Titles get no new data from it until the key works.'
            . ' Enter a key of your own on the connection, and this clears after a pass that finishes.',
            $issues[0]->message,
        );
        self::assertSame('TMDB Backup is throttling requests', $issues[1]->title);
    }

    public function testAChangedKeyAnOldPassADisabledOrDeletedConnectionAndAnotherRoleAreSilent(): void
    {
        $this->record(3, self::tmdb(), MetadataProviderPassOutcome::KeyRefused, 1, 0);
        $changed = new Connection('tmdb-3', 'TMDB', FakeMetadataProviderTitles::TYPE, true, '', 443, true, '', 'new-key', '');
        self::assertSame([], $this->check([$changed])->issues());

        $this->endedAt = DbClock::fromTimestamp(DbClock::parse(DbClock::now()) - SettingsRegistry::METADATA_PROVIDER_PASS_WARNING_HOURS * 3600 - 60);
        $this->record(3, self::tmdb(), MetadataProviderPassOutcome::KeyRefused, 1, 0);
        self::assertSame([], $this->check([self::tmdb()])->issues());

        $this->endedAt = DbClock::now();
        $this->record(3, self::tmdb(), MetadataProviderPassOutcome::KeyRefused, 1, 0);
        $disabled = new Connection('tmdb-3', 'TMDB', FakeMetadataProviderTitles::TYPE, false, '', 443, true, '', '', '');
        self::assertSame([], $this->check([$disabled])->issues());

        $this->db->exec("UPDATE connections SET deleted_at = '" . DbClock::now() . "' WHERE id = 3");
        self::assertSame([], $this->check([self::tmdb()])->issues());

        $sonarr = new Connection('sonarr-5', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'key', '');
        $this->record(5, $sonarr, MetadataProviderPassOutcome::KeyRefused, 1, 0);
        self::assertSame([], $this->check([$sonarr])->issues());
    }

    /** A record of the passes that cannot be read gives the muted row, because a provider may refuse its key. */
    public function testAnUnreadableRecordSaysTheProvidersWereNotChecked(): void
    {
        $this->db->exec('DROP TABLE "runtime"."metadataprovider_passes"');

        self::assertNotChecked($this->check([self::tmdb()])->issues(), MetadataProviderPassHealthCheck::KEY_REFUSED_KEY);
    }

    private function record(int $connectionId, Connection $connection, MetadataProviderPassOutcome $outcome, int $answers, int $throttled): void
    {
        self::assertTrue($this->passes->record($connectionId, ConnectionHealthLedger::fingerprint($connection), $this->endedAt, $outcome, $answers, $throttled)->isSuccess());
    }

    /** @param list<Connection> $connections */
    private function check(array $connections): MetadataProviderPassHealthCheck
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn(array_values(array_filter(
            $connections,
            static fn(Connection $connection): bool => $connection->enabled,
        )));
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.timezone' ? 'UTC' : SettingsRegistry::defaultFor($key),
        );

        return new MetadataProviderPassHealthCheck(
            $registry,
            new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => new FakeMetadataProviderTitles()]),
            $this->passes,
            new DateFormatterFactory($config, new AutomaticSettings()),
            new ResultHandler(new SpyLogger()),
        );
    }

    private static function tmdb(): Connection
    {
        return new Connection('tmdb-3', 'TMDB', FakeMetadataProviderTitles::TYPE, true, '', 443, true, '', '', '');
    }
}
