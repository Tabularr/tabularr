<?php

declare(strict_types=1);

namespace Tests\Integration\Connections\Servarr;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrHistoryFeed;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Http\TransferFailure;
use App\Core\Logging\LoggerInterface;
use App\Library\RecentChanges\ConnectionChangeQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A media manager's history that begins and does not arrive within the read's time fails with
 * the reason {@see TransferFailure::TimeLimit}, which Get Recent Changes counts, and a manager
 * that answers with an error or does not answer at all fails without it.
 *
 * The time limit is set to one second and a built-in server sends the last byte of its answer
 * three seconds after the first, which stands in for a history of 650,000 records that takes
 * longer than 10 minutes to arrive.
 */
final class ServarrHistoryFeedTimeLimitTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    protected function setUp(): void
    {
        $directory = $this->createTemporaryDirectory('history-time-limit');
        [$this->server, $this->port] = $this->startBuiltInServer($directory, dirname(__DIR__, 3) . '/Support/Http/slow_history_router.php');
        fclose($this->connect($this->port));
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            $this->stopBuiltInServer($this->server);
        }
        parent::tearDown();
    }

    public function testAHistoryThatArrivesTooSlowlyFailsOnItsTimeLimit(): void
    {
        $page = $this->feed('http://127.0.0.1:' . $this->port . '/slow', 1)->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));

        self::assertTrue($page->isFailure());
        self::assertSame(TransferFailure::TimeLimit, $page->getFailureReason());
    }

    /** A manager that begins its answer only once it is whole, as Sonarr 4 does, runs out of time with no status. */
    public function testAHistoryThatIsNotBegunInTimeFailsOnItsTimeLimit(): void
    {
        $page = $this->feed('http://127.0.0.1:' . $this->port . '/late', 1)->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));

        self::assertTrue($page->isFailure());
        self::assertSame(TransferFailure::TimeLimit, $page->getFailureReason());
    }

    /** The same answer within a time it fits in is read, so the reason is the time and nothing else. */
    public function testTheSameHistoryWithTimeEnoughIsRead(): void
    {
        $page = $this->feed('http://127.0.0.1:' . $this->port . '/slow', 30)->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));

        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertCount(1, $page->getValue()->changes);
    }

    /**
     * An error answer, and a manager nothing listens for, are not reads that ran out of time. Each
     * carries the kind of connection failure it was, which the task's message words.
     */
    public function testAManagerThatFailsAnotherWayHasNoTimeLimitReason(): void
    {
        $error = $this->feed('http://127.0.0.1:' . $this->port . '/error', 1)->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));
        $nobody = $this->feed('http://127.0.0.1:' . $this->freePort(), 1)->changesSince(self::connection(), new ConnectionChangeQuery(1795245000));

        self::assertTrue($error->isFailure());
        self::assertSame(ConnectionFailure::ServiceError, $error->getFailureReason());
        self::assertTrue($nobody->isFailure());
        self::assertInstanceOf(ConnectionFailure::class, $nobody->getFailureReason());
        self::assertNotSame(TransferFailure::TimeLimit, $nobody->getFailureReason());
    }

    private function feed(string $baseUrl, int $limitSeconds): ServarrHistoryFeed
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn($baseUrl);
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);
        $http = new HttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy());

        return new ServarrHistoryFeed(
            new ServarrConnectionContextFactory($registry),
            new ServarrHistoryClient(new SpyLogger(), $http, new ServarrFetchFailureTracker()),
            $limitSeconds,
        );
    }

    private static function connection(): Connection
    {
        return new Connection('sonarr_main', 'Sonarr', 'sonarr', true, '127.0.0.1', 8989, false, '', 'key-for-a-test', '');
    }
}
