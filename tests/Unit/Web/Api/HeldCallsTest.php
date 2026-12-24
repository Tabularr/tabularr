<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api;

use App\Config\SettingsRegistry;
use App\Core\Background\WorkPause;
use App\Core\Models\LogLevel;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Web\Api\HeldCalls\HeldCallGate;
use App\Web\Api\HeldCalls\HeldCallsDuty;
use App\Web\Api\HeldCalls\HeldCallStore;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use PHPUnit\Framework\TestCase;
use Tests\Support\Background\HeldWorkPause;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A call of another app that arrives while Tabularr can take none is kept as it arrived, answered
 * at once, and taken up afterwards with the address, the headers, and the body it came with.
 */
final class HeldCallsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string URL = '/hooks/triggers/7a1b2c3d4e5f60718293a4b5c6d7e8f9/import?from=sonarr';

    private string $folder;
    private HeldCallStore $store;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('held-calls');
        $this->store = new HeldCallStore($this->folder . '/held-calls');
        $this->logger = new SpyLogger();
    }

    public function testACallOfATriggerIsKeptAndTakenUpAsItArrived(): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->folder);

        $answer = $this->gate($pause)->answer($this->hookRequest());

        self::assertSame(200, $answer?->getStatusCode());
        self::assertSame(['held' => true, 'message' => 'Tabularr takes this call up in a moment.'], Json::decodeObjectOrEmpty($answer->getBody())['data'] ?? null);
        self::assertCount(1, $this->store->names());

        $seen = [];
        self::assertSame(ResultStatus::NoOp, $this->duty($pause, $this->answering($seen))->tick()->getStatus(), 'nothing is taken up while the database is compacted');
        self::assertSame([], $seen);

        $holder->end();
        $before = $_SERVER;
        self::assertSame('Took up 1 call of other apps that waited while Tabularr could take none.', $this->duty($pause, $this->answering($seen))->tick()->getMessage());

        self::assertSame([['POST', '7a1b2c3d4e5f60718293a4b5c6d7e8f9', 'sonarr', ['eventType' => 'Download'], 'the-token', '192.0.2.7']], $seen);
        self::assertSame([], $this->store->names());
        self::assertSame($before, $_SERVER);
    }

    /** A call that waits for an update waits in the same way, for the new version to take it up. */
    public function testACallIsKeptWhileAPackageReplacesTheProgram(): void
    {
        self::assertSame(200, $this->gate(HeldWorkPause::replacing($this->folder))->answer($this->hookRequest())?->getStatusCode());
        self::assertCount(1, $this->store->names());
    }

    public function testEveryOtherRequestGoesOn(): void
    {
        [$pause] = $held = HeldWorkPause::compacting($this->folder);
        self::assertNull($this->gate(HeldWorkPause::none($this->folder))->answer($this->hookRequest()));
        self::assertNull($this->gate($pause)->answer(new Request('GET', '/media')));
        self::assertNull($this->gate($pause)->answer(new Request('POST', '/settings/save')));
        self::assertNull($this->gate($pause)->answer(new Request('GET', '/api/v1/jobs')));
        self::assertNull($this->gate($pause)->answer(new Request('GET', '/hooks/stats')));
        self::assertSame([], $this->store->names());
        $held[1]->end();
    }

    /** A change through the public API is told at once to come back, so it holds no web worker. */
    public function testAChangeThroughTheApiIsToldToComeBackDuringALongCompaction(): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->folder, sinceSeconds: 60);
        $started = hrtime(true);

        $answer = $this->gate($pause)->answer(new Request('POST', '/api/v1/jobs'));

        self::assertSame(503, $answer?->getStatusCode());
        self::assertSame((string) SettingsRegistry::API_COMPACTION_RETRY_AFTER_SECONDS, $answer->getHeaders()['Retry-After'] ?? null);
        self::assertLessThan(5.0, (hrtime(true) - $started) / 1e9);
        self::assertSame(
            'Tabularr is compacting its database, so it cannot save a change or start a task until that has finished. Nothing was saved or started. Send the request again after the time in Retry-After.',
            Json::decodeObjectOrEmpty($answer->getBody())['detail'] ?? null,
        );
        self::assertNull($this->gate($pause)->answer(new Request('POST', '/api/v1/files/search')));
        self::assertNull($this->gate($pause)->answer(new Request('POST', '/api/v1/jobs/7/cancel')), 'A stop says for itself why it cannot be made.');
        $holder->end();
    }

    /** Starting a task writes the main database alone, and a trigger both. */
    public function testAChangeThroughTheApiGoesOnWhileItsDatabaseTakesWrites(): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->folder, sinceSeconds: 60, database: 'runtime');

        self::assertNull($this->gate($pause)->answer(new Request('POST', '/api/v1/jobs')));
        self::assertSame(503, $this->gate($pause)->answer(new Request('PATCH', '/api/v1/triggers/abc'))?->getStatusCode());
        $holder->end();
    }

    /** A call that fails is tried again at later passes and given up after its tries with one error. */
    public function testACallThatFailsIsGivenUpAfterItsTries(): void
    {
        [$pause, $holder] = HeldWorkPause::compacting($this->folder);
        self::assertNotNull($this->gate($pause)->answer($this->hookRequest()));
        $holder->end();
        $tries = 0;
        for ($pass = 0; $pass < HeldCallStore::TRIES + 1; $pass++) {
            $this->duty($pause, static function () use (&$tries): Response {
                $tries++;

                return new Response('', 500);
            })->tick()->log(new ResultHandler($this->logger), __METHOD__);
        }

        self::assertSame(HeldCallStore::TRIES, $tries);
        self::assertSame([], $this->store->names());
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Error));
    }

    /**
     * A compaction can fill the disk for some seconds, and Sonarr sends a webhook once, so the calls of
     * those seconds take the room that was kept for them.
     */
    public function testACallIsKeptWhileTheDiskIsFull(): void
    {
        $folder = $this->folder . '/held-calls';
        $full = new HeldCallStore($folder, put: static fn(string $path, string $bytes): int|false => is_file($folder . '/' . HeldCallStore::ROOM) ? false : file_put_contents($path, $bytes));
        $call = ['server' => ['REQUEST_METHOD' => 'POST'], 'query' => [], 'post' => [], 'headers' => null, 'body' => 'a call'];
        $this->duty(HeldWorkPause::none($this->folder), static fn(): Response => new Response('', 200))->tick()->log(new ResultHandler($this->logger), __METHOD__);
        self::assertSame(2 * 1024 * 1024, filesize($folder . '/' . HeldCallStore::ROOM));

        self::assertTrue($full->keep($call));

        self::assertSame('a call', $this->store->take($this->store->names()[0])['call']['body'] ?? null);
        self::assertFileDoesNotExist($folder . '/' . HeldCallStore::ROOM);
        $full->keepRoom();
        self::assertFileExists($folder . '/' . HeldCallStore::ROOM);
    }

    /** Calls are taken up in the order they arrived, and a file that is no call is dropped. */
    public function testTheOldestCallComesFirst(): void
    {
        foreach (['first', 'second', 'third'] as $body) {
            self::assertTrue($this->store->keep(['server' => ['REQUEST_METHOD' => 'POST'], 'query' => [], 'post' => [], 'headers' => null, 'body' => $body . "\xFF"]));
            usleep(1000);
        }
        file_put_contents($this->folder . '/held-calls/00000000000000000000-000000000000.0.json', 'no call');
        $names = $this->store->names();
        self::assertNull($this->store->take($names[0]));

        self::assertSame(["first\xFF", "second\xFF", "third\xFF"], array_map(fn(string $name): ?string => $this->store->take($name)['call']['body'] ?? null, array_slice($names, 1)));
    }

    private function hookRequest(): Request
    {
        return new Request('POST', '/hooks/triggers/7a1b2c3d4e5f60718293a4b5c6d7e8f9/import', ['from' => 'sonarr'], ['Authorization' => 'Bearer the-token']);
    }

    private function gate(WorkPause $pause): HeldCallGate
    {
        return new HeldCallGate($pause, $this->store, $this->logger, static fn(): array => [
            'server' => ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => self::URL, 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '192.0.2.7'],
            'post' => [],
            'headers' => ['Authorization' => 'Bearer the-token', 'Content-Type' => 'application/json'],
            'body' => '{"eventType":"Download"}',
        ]);
    }

    /**
     * @param list<mixed> $seen
     * @return \Closure(Request): Response
     */
    private function answering(array &$seen): \Closure
    {
        return static function (Request $request) use (&$seen): Response {
            $request->acceptBody();
            $seen[] = [$request->getMethod(), $request->getStringRoute('uid'), $request->getStringQuery('from'), $request->getBodyParams(), $request->bearerToken(), $_SERVER['REMOTE_ADDR'] ?? null];

            return new Response('', 200);
        };
    }

    /** @param \Closure(Request): Response $fire */
    private function duty(WorkPause $pause, \Closure $fire): HeldCallsDuty
    {
        return new HeldCallsDuty($this->store, $pause, static function () use ($fire): Router {
            $router = new Router();
            $router->post('/hooks/triggers/{uid}/{name}', $fire);

            return $router;
        }, new SettableMonotonicClock(), $this->logger);
    }
}
