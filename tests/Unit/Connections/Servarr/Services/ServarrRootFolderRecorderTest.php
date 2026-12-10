<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Probes\ServarrRootFolders;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\TitleFolderEvidenceRepository;
use App\Library\Libraries\TitleFolderRootRead;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * Root folders are read once per connection per interval, translated through the path
 * mappings, and a failed read keeps the last list.
 */
final class ServarrRootFolderRecorderTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    /** @var list<array{string, string, string, int, list<string>|null}> */
    private array $recorded = [];

    /** @var list<TitleFolderRootRead> */
    private array $reads = [];

    private int $requests = 0;

    private ?LoggerInterface $logger = null;

    /** Each connection is read once, whatever number of its titles the pass resolved, through its mappings. */
    public function testEachConnectionIsReadOnceThroughItsMappings(): void
    {
        $sonarr = self::context('sonarr', 'sonarr_main', 'My Sonarr', [['remote' => '/tv', 'local' => '/media/TV']]);
        $lidarr = self::context('lidarr', 'lidarr_main', '');

        $this->recorder([Fixture::response('[{"path":"/tv/Kids"},{"path":"/tv"}]'), Fixture::response('[{"path":"/media/Music"}]')])
            ->recordFor([$sonarr, $sonarr, $lidarr], self::NOW);

        self::assertSame(1, $this->requests);
        self::assertSame([
            ['sonarr_main', 'My Sonarr', 'series', 1, ['/media/TV/Kids', '/media/TV']],
            ['lidarr_main', 'Lidarr', 'artists', 2, ['/media/Music']],
        ], $this->recorded);
    }

    /** A connection read within the interval is skipped, and one read before it is read again. */
    public function testAConnectionReadWithinTheIntervalIsSkipped(): void
    {
        $this->reads = [
            new TitleFolderRootRead('sonarr_main', 'Sonarr', 'series', 1, [], DbClock::fromTimestamp(self::NOW - 60)),
            new TitleFolderRootRead('radarr_main', 'Radarr', 'movies', 1, [], DbClock::fromTimestamp(self::NOW - SettingsRegistry::TITLE_FOLDER_ROOT_FOLDER_READ_SECONDS)),
        ];

        $this->recorder([Fixture::response('[{"path":"/media/Movies"}]')])
            ->recordFor([self::context('sonarr', 'sonarr_main'), self::context('radarr', 'radarr_main')], self::NOW);

        self::assertSame([['radarr_main', 'Radarr', 'movies', 1, ['/media/Movies']]], $this->recorded);
    }

    /** A failed read is recorded with no list, which keeps the last one and stamps the attempt. */
    public function testAFailedReadKeepsTheLastList(): void
    {
        $this->recorder([Fixture::response('', 0, 'Connection refused')])
            ->recordFor([self::context('radarr', 'radarr_main', 'Radarr')], self::NOW);

        self::assertSame([['radarr_main', 'Radarr', 'movies', 1, null]], $this->recorded);
    }

    /**
     * A read no page waits on writes the one line every connection's failed request writes, which
     * names the connection, because nothing else would say that it failed.
     */
    public function testAFailedReadWritesOneLineThatNamesTheConnection(): void
    {
        $this->logger = new \Tests\Support\Logging\SpyLogger();
        $this->recorder([Fixture::response('', 0, 'Failed to connect to radarr.test port 80: Connection refused')])
            ->recordFor([self::context('radarr', 'radarr_main', 'Lab Radarr')], self::NOW);

        $lines = $this->logger->messagesAt(\App\Core\Models\LogLevel::Notice);
        self::assertCount(1, $lines);
        self::assertStringStartsWith('Lab Radarr did not answer', $lines[0]);
    }

    /** A context built without a connection key is never read. */
    public function testAContextWithoutAKeyIsNotRead(): void
    {
        $this->recorder([])->recordFor([self::context('sonarr', '')], self::NOW);

        self::assertSame(0, $this->requests);
        self::assertSame([], $this->recorded);
    }

    /** @param list<array<string, mixed>> $responses */
    private function recorder(array $responses): ServarrRootFolderRecorder
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getEach')->willReturnCallback(function (array $requests) use ($responses): array {
            $this->requests++;

            return array_slice($responses, 0, count($requests));
        });

        $repository = self::createStub(TitleFolderEvidenceRepository::class);
        $repository->method('rootReads')->willReturnCallback(fn(): Result => Result::successWithArray($this->reads));
        $repository->method('recordRootRead')->willReturnCallback(
            function (string $key, string $name, string $label, int $depth, ?array $roots): Result {
                $this->recorded[] = [$key, $name, $label, $depth, $roots === null ? null : array_values(array_filter($roots, is_string(...)))];

                return Result::successWithInt(1);
            },
        );

        $logger = $this->logger ?? self::createStub(LoggerInterface::class);

        return new ServarrRootFolderRecorder(new ServarrRootFolders(), new ConnectionHttp($http, $logger), $repository, new ResultHandler($logger));
    }

    /** @param list<array{remote: string, local: string}> $mappings */
    private static function context(string $type, string $key, string $name = '', array $mappings = []): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/x', 'http://' . $type . '.test', 'key', 1, $name, $mappings, ScanRequests::Off, $key);
    }
}
