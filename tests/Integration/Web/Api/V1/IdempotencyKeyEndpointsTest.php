<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Auth\ApiToken;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\TaskHandler;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\V1\Controllers\ConnectionController;
use App\Web\Api\V1\Controllers\EventController;
use App\Web\Api\V1\Controllers\FileController;
use App\Web\Api\V1\Controllers\FilterPresetController;
use App\Web\Api\V1\Controllers\JobOutputController;
use App\Web\Api\V1\Controllers\JobsController;
use App\Web\Api\V1\Controllers\LibraryController;
use App\Web\Api\V1\Controllers\SpecController;
use App\Web\Api\V1\Controllers\SystemController;
use App\Web\Api\V1\Controllers\TagController;
use App\Web\Api\V1\Controllers\TaskPresetsController;
use App\Web\Api\V1\Controllers\TasksController;
use App\Web\Api\V1\Controllers\TitleController;
use App\Web\Api\V1\Controllers\TriggersController;
use App\Web\Api\V1\Controllers\VolumeController;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\V1LibraryRoutes;
use App\Web\Api\V1\V1Routes;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `Idempotency-Key` on the v1 writes, through the real routes against a migrated database:
 * a retry is answered from the first request, and every answer matches its operation's schema.
 */
final class IdempotencyKeyEndpointsTest extends ControllerDatabaseTest
{
    private ?Router $router = null;

    private int $launches = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->insert('jobs', ['id' => 40, 'task_key' => TaskKeys::scan('scan'), 'status' => 'queued']);
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (): Result {
            $this->launches++;

            return Result::successWithArray(['job_id' => 40]);
        });
        $this->replaceService(TaskHandler::class, $handler);
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(Result::success());
        $this->replaceService(MercurePublisher::class, $mercure);
    }

    public function testARetryIsAnsweredWithTheFirstAnswerAndCreatesNothing(): void
    {
        $first = $this->call('POST', '/api/v1/tags', ['name' => 'Watch Soon'], 'tag-1');
        $again = $this->call('POST', '/api/v1/tags', ['name' => 'Watch Soon'], 'tag-1');

        self::assertSame(201, $first->getStatusCode());
        self::assertSame([201, $first->getBody(), $first->getHeaders()['Location']], [$again->getStatusCode(), $again->getBody(), $again->getHeaders()['Location'] ?? null]);
        self::assertSame('true', $again->getHeaders()['Idempotent-Replayed'] ?? null);
        self::assertArrayNotHasKey('Idempotent-Replayed', $first->getHeaders());
        self::assertNotSame($first->getHeaders()['X-Request-Id'], $again->getHeaders()['X-Request-Id']);
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM tags WHERE label = 'Watch Soon'"));

        $withoutKey = $this->call('POST', '/api/v1/tags', ['name' => 'Watch Soon']);
        self::assertSame('validation_failed', $this->responseValue($withoutKey, 'code'));
    }

    public function testAJobIsQueuedOnceForOneKey(): void
    {
        $first = $this->call('POST', '/api/v1/libraries/small/scan', null, '"scan-1"');
        $again = $this->call('POST', '/api/v1/libraries/small/scan', null, 'scan-1');

        self::assertSame([202, 202, 1], [$first->getStatusCode(), $again->getStatusCode(), $this->launches]);
        self::assertSame('/api/v1/jobs/40', $again->getHeaders()['Location'] ?? null);

        $this->call('POST', '/api/v1/libraries/small/scan', null, 'scan-2');
        self::assertSame(2, $this->launches);
    }

    public function testARestoreIsQueuedOnceForOneKey(): void
    {
        $first = $this->call('POST', '/api/v1/files/2/restore', null, 'restore-1');
        $again = $this->call('POST', '/api/v1/files/2/restore', null, 'restore-1');

        self::assertSame([202, 202, 1], [$first->getStatusCode(), $again->getStatusCode(), $this->launches]);
        self::assertSame('true', $again->getHeaders()['Idempotent-Replayed'] ?? null);
    }

    public function testTheKeyWithAnotherRequestIsRefused(): void
    {
        $this->call('POST', '/api/v1/tags', ['name' => 'First'], 'shared');

        $otherBody = $this->call('POST', '/api/v1/tags', ['name' => 'Second'], 'shared');
        $otherPath = $this->call('POST', '/api/v1/libraries/small/scan', null, 'shared');

        self::assertSame([422, 'idempotency_key_reused'], [$otherBody->getStatusCode(), $this->responseValue($otherBody, 'code')]);
        self::assertSame('idempotency_key_reused', $this->responseValue($otherPath, 'code'));
        self::assertSame([0, 0], [$this->scalar("SELECT COUNT(*) FROM tags WHERE label = 'Second'"), $this->launches]);
    }

    public function testARetryWhoseMembersComeInAnotherOrderIsTheSameRequest(): void
    {
        $first = $this->call('POST', '/api/v1/tags', ['name' => 'Ordered', 'description' => 'Members'], 'ordered');
        $again = $this->call('POST', '/api/v1/tags', ['description' => 'Members', 'name' => 'Ordered'], 'ordered');

        self::assertSame([201, 'true'], [$again->getStatusCode(), $again->getHeaders()['Idempotent-Replayed'] ?? null]);
        self::assertSame($first->getBody(), $again->getBody());
    }

    public function testARefusalFreesTheKeyForTheFixedRequest(): void
    {
        $refused = $this->call('POST', '/api/v1/tags', ['name' => ''], 'fix-me');
        $fixed = $this->call('POST', '/api/v1/tags', ['name' => 'Fixed'], 'fix-me');

        self::assertSame([400, 201], [$refused->getStatusCode(), $fixed->getStatusCode()]);
        self::assertArrayNotHasKey('Idempotent-Replayed', $fixed->getHeaders());
    }

    public function testAKeyWhoseFirstRequestStillRunsIsAConflictUntilItIsAbandoned(): void
    {
        $body = ['name' => 'Running'];
        $fingerprint = IdempotentRequests::fingerprint(new Request('POST', '/api/v1/tags', [], ['Content-Type' => 'application/json'], $body));
        $this->seedKey('running', $fingerprint, time());

        $busy = $this->call('POST', '/api/v1/tags', $body, 'running');
        self::assertSame([409, 'idempotency_key_in_use', '1'], [$busy->getStatusCode(), $this->responseValue($busy, 'code'), $busy->getHeaders()['Retry-After'] ?? null]);

        $this->db->exec('UPDATE runtime.api_idempotency_keys SET created_at = ' . (time() - SettingsRegistry::API_IDEMPOTENCY_PENDING_SECONDS - 1));
        self::assertSame(201, $this->call('POST', '/api/v1/tags', $body, 'running')->getStatusCode());
    }

    public function testAnAnswerIsKeptForADay(): void
    {
        $body = ['name' => 'Expired'];
        $fingerprint = IdempotentRequests::fingerprint(new Request('POST', '/api/v1/tags', [], ['Content-Type' => 'application/json'], $body));
        $this->seedKey('old', $fingerprint, time() - SettingsRegistry::API_IDEMPOTENCY_KEPT_SECONDS - 1, 201);

        $response = $this->call('POST', '/api/v1/tags', $body, 'old');

        self::assertSame(201, $response->getStatusCode());
        self::assertArrayNotHasKey('Idempotent-Replayed', $response->getHeaders());
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM runtime.api_idempotency_keys WHERE status = 201 AND created_at > " . (time() - 60)));
    }

    public function testAKeyBelongsToItsCaller(): void
    {
        $token = new ApiToken(5, 'Script', 'tbr_script', ['tags:write'], null, null, '', '', []);
        $guard = self::createStub(ApiAuthGuard::class);
        $guard->method('authenticate')->willReturn(ApiAuthResult::success($token));
        $this->replaceService(ApiAuthGuard::class, $guard);
        $this->call('POST', '/api/v1/tags', ['name' => 'Mine'], 'caller');

        $fromToken = $this->call('POST', '/api/v1/tags', ['name' => 'Theirs'], 'caller', ['Authorization' => 'Bearer tbr_script']);

        self::assertSame(201, $fromToken->getStatusCode());
        self::assertSame(['session', 'token:5'], $this->column('SELECT caller FROM runtime.api_idempotency_keys ORDER BY caller'));
    }

    public function testAKeyOutsideVisibleAsciiIsRefused(): void
    {
        foreach (['  ', "caf\u{e9}", str_repeat('k', IdempotentRequests::MAX_KEY_LENGTH + 1)] as $key) {
            $response = $this->call('POST', '/api/v1/tags', ['name' => 'Never'], $key);
            self::assertSame('bad_request', $this->responseValue($response, 'code'), var_export($key, true));
        }
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM tags WHERE label = 'Never'"));
        self::assertSame(str_repeat('k', 255), IdempotentRequests::keyFrom(str_repeat('k', 255)));
        self::assertSame('a b', IdempotentRequests::keyFrom(' "a b" '));
    }

    private function seedKey(string $key, string $fingerprint, int $createdAt, ?int $status = null): void
    {
        $statement = $this->db->prepare('INSERT INTO runtime.api_idempotency_keys (caller, idempotency_key, fingerprint, created_at, status, headers_json, body)
            VALUES (:caller, :key, :fingerprint, :created_at, :status, :headers, :body)');
        self::assertNotFalse($statement);
        $statement->bindValue(':caller', 'session', SQLITE3_TEXT);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':fingerprint', $fingerprint, SQLITE3_TEXT);
        $statement->bindValue(':created_at', $createdAt, SQLITE3_INTEGER);
        $statement->bindValue(':status', $status, $status === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':headers', $status === null ? null : '{"Content-Type":"application/json; charset=UTF-8"}', $status === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':body', $status === null ? null : '{"data":{}}', $status === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    private function scalar(string $sql): int
    {
        return (int) $this->db->querySingle($sql);
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = Cast::toString($row[0]);
        }

        return $rows;
    }

    /**
     * Dispatches a request through the real v1 routes and validates the answer against the
     * operation its path names.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     */
    private function call(string $method, string $path, ?array $body = null, ?string $key = null, array $headers = []): Response
    {
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }
        $response = $this->router()->dispatch(new Request($method, $path, [], $headers, $body ?? []));
        self::assertNotNull($response, 'No route answers ' . $method . ' ' . $path);
        $operation = OpenApiResponseValidator::operationPath($path, $method);
        OpenApiResponseValidator::assertMatches($response, $operation, $method);

        return $response;
    }

    private function router(): Router
    {
        if ($this->router === null) {
            $this->router = new Router();
            V1Routes::register(
                $this->router,
                $this->service(SpecController::class),
                $this->service(SystemController::class),
                $this->service(TasksController::class),
                $this->service(JobsController::class),
                $this->service(TriggersController::class),
                $this->service(JobOutputController::class),
                $this->service(TaskPresetsController::class),
            );
            V1LibraryRoutes::register(
                $this->router,
                $this->service(LibraryController::class),
                $this->service(TitleController::class),
                $this->service(VolumeController::class),
                $this->service(FileController::class),
                $this->service(TagController::class),
                $this->service(EventController::class),
                $this->service(ConnectionController::class),
                $this->service(FilterPresetController::class),
            );
        }

        return $this->router;
    }
}
