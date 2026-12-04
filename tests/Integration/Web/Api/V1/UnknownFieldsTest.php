<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Core\Models\Result;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\MoveToTrash;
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
use App\Web\Api\V1\V1LibraryRoutes;
use App\Web\Api\V1\V1Routes;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiDocument;
use Tests\Support\Web\OpenApiResponseValidator;
use Tests\Unit\Web\Api\V1\OpenApiDocumentTest;

/**
 * Every operation of `api/openapi.yaml` refuses a query parameter it does not take, and an
 * unknown field in its body and in every object nested there. An operation that takes no body
 * refuses one. The operations and the shapes are read from the description, so a new endpoint
 * is held to the rule the day it is described.
 */
final class UnknownFieldsTest extends ControllerDatabaseTest
{
    private const string UNKNOWN = 'notAField';

    /** The objects whose members the description cannot list, each proved by its own test below. */
    private const array OPEN_OBJECTS = [
        'POST /jobs /options',
        'POST /task-presets /options',
        'PATCH /task-presets/{uid} /options',
    ];

    private ?Router $router = null;

    /** @var array<mixed>|null */
    private static ?array $document = null;

    /** @var list<array<mixed>> */
    private array $launches = [];

    protected function setUp(): void
    {
        parent::setUp();
        // A run of a task the API starts, because it stops no other.
        $this->insert('jobs', ['id' => 1, 'task_key' => TaskKeys::of(AddReleaseGroupTags::class), 'status' => 'completed']);
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launches[] = $input;

            return Result::successWithArray(['job_id' => 1]);
        });
        $this->replaceService(TaskHandler::class, $handler);
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(Result::success());
        $this->replaceService(MercurePublisher::class, $mercure);
    }

    public static function tearDownAfterClass(): void
    {
        self::$document = null;
        parent::tearDownAfterClass();
    }

    public function testEveryOperationRefusesAnUnknownQueryParameter(): void
    {
        foreach ($this->operations() as $operation) {
            $response = $this->send($operation, [self::UNKNOWN => '1'], $this->emptyBody($operation));
            self::assertSame([400, 'validation_failed', [[self::UNKNOWN, 'unknown_parameter']]], [
                $response->getStatusCode(), $this->responseValue($response, 'code'), $this->errorsOf($response),
            ], $operation);
        }
        self::assertSame([], $this->launches);
    }

    /** A parameter sent as a list, twice, or as a filter with no value would otherwise read as not sent. */
    public function testEveryParameterIsOneValueNamedOnce(): void
    {
        $checked = 0;
        foreach ($this->operations() as $operation) {
            foreach ($this->queryParameters($operation) as $name) {
                $label = $operation . ' ' . $name;
                $body = $this->emptyBody($operation);
                self::assertSame([[$name, 'invalid']], $this->errorsOf($this->send($operation, [$name => ['1']], $body)), $label . '[]');
                self::assertSame([[$name, 'invalid']], $this->errorsOf($this->send($operation, [$name => '1'], $body, [$name])), $label . ' twice');
                if (!in_array($name, ['limit', 'cursor', 'includeTotal', 'sort', 'include'], true)) {
                    self::assertSame([[$name, 'empty']], $this->errorsOf($this->send($operation, [$name => ''], $body)), $label . ' with no value');
                }
                $checked++;
            }
        }
        self::assertGreaterThan(60, $checked);
        self::assertSame([], $this->launches);
    }

    public function testEveryOperationThatTakesNoBodyRefusesOne(): void
    {
        $checked = 0;
        foreach ($this->operations() as $operation) {
            if ($this->bodySchema($operation) === null) {
                $response = $this->send($operation, [], [self::UNKNOWN => 1]);
                self::assertSame([400, [['/' . self::UNKNOWN, 'unknown_field']]], [$response->getStatusCode(), $this->errorsOf($response)], $operation);
                $checked++;
            }
        }
        self::assertGreaterThan(40, $checked);
        self::assertSame([], $this->launches);
    }

    /** Each object in a body refuses a member it does not take, at the pointer of that member. */
    public function testEveryObjectOfABodyRefusesAnUnknownField(): void
    {
        $checked = 0;
        foreach ($this->operations() as $operation) {
            $schema = $this->bodySchema($operation);
            foreach ($schema === null ? [] : $this->objectsIn($schema, []) as [$names, $open]) {
                $pointer = implode('', array_map(static fn(string|int $name): string => '/' . $name, $names));
                if ($open) {
                    self::assertContains($operation . ' ' . $pointer, self::OPEN_OBJECTS, 'An object of any members needs its own test.');
                    continue;
                }
                $response = $this->send($operation, [], $this->bodyWithUnknownAt($names));
                self::assertSame(400, $response->getStatusCode(), $operation . ' ' . $pointer);
                self::assertContains([$pointer . '/' . self::UNKNOWN, 'unknown_field'], $this->errorsOf($response), $operation);
                $checked++;
            }
        }
        self::assertGreaterThanOrEqual(16, $checked);
        self::assertSame([], $this->launches);
    }

    /** A dropped `dryRun` would run Move to Trash for real, so nothing is launched. */
    public function testALaunchRefusesAnOptionTheTaskDoesNotDeclare(): void
    {
        $key = TaskKeys::of(Remux::class);
        $response = $this->send('POST /jobs', [], ['taskKey' => $key, 'runAll' => true, 'options' => ['dryRun' => true, 'a/b' => 1, 'dry_run' => true]]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([['/options/dryRun', 'unknown_field'], ['/options/a~1b', 'unknown_field']], $this->errorsOf($response));
        self::assertSame([], $this->launches);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');

        $declared = $this->send('POST /jobs', [], ['taskKey' => $key, 'runAll' => true, 'options' => ['dry_run' => true]]);
        self::assertSame(202, $declared->getStatusCode());
        self::assertSame([['dry_run' => true]], array_column($this->launches, 'options'));
    }

    /** The presets name the task when the body names presets, so their task's options count. */
    public function testALaunchByPresetRefusesAnOptionItsTaskDoesNotDeclare(): void
    {
        $response = $this->send('POST /jobs', [], ['presetUids' => [$this->presetUid()], 'runAll' => true, 'options' => ['streamingPlatforms' => ['nf']]]);

        self::assertSame([['/options/streamingPlatforms', 'unknown_field']], $this->errorsOf($response));
        self::assertSame([], $this->launches);
    }

    public function testAPresetRefusesAnOptionItsTaskDoesNotDeclare(): void
    {
        $uid = $this->presetUid();
        $created = $this->send('POST /task-presets', [], ['taskKey' => TaskKeys::of(MoveToTrash::class), 'options' => ['dryRun' => true]]);
        $patched = $this->send('PATCH /task-presets/{uid}', [], ['options' => ['dryRun' => true]], [], $uid);

        self::assertSame([[['/options/dryRun', 'unknown_field']], [['/options/dryRun', 'unknown_field']]], [$this->errorsOf($created), $this->errorsOf($patched)]);
    }

    /** An empty body, with any `Content-Type`, and an empty object are no body. */
    public function testAnEmptyBodyIsNoBody(): void
    {
        foreach ([null, 'application/json', 'application/x-www-form-urlencoded'] as $type) {
            $headers = $type === null ? [] : ['Content-Type' => $type];
            $response = $this->router()->dispatch(new Request('POST', '/api/v1/jobs/1/cancel', [], $headers));
            self::assertSame(200, $response?->getStatusCode(), (string) $type);
        }
        self::assertSame(200, $this->send('GET /jobs', [], [])->getStatusCode());
    }

    /**
     * The body's object nodes: the names that lead to each, and whether it takes any member.
     *
     * @param array<mixed> $schema
     * @param list<string|int> $names
     * @return list<array{list<string|int>, bool}>
     */
    private function objectsIn(array $schema, array $names): array
    {
        $schema = $this->resolved($schema);
        $found = [];
        foreach (['oneOf', 'anyOf', 'allOf'] as $combined) {
            foreach (is_array($schema[$combined] ?? null) ? $schema[$combined] : [] as $branch) {
                self::assertIsArray($branch);
                $found = [...$found, ...$this->objectsIn($branch, $names)];
            }
        }
        $types = (array) ($schema['type'] ?? []);
        if (in_array('array', $types, true)) {
            self::assertIsArray($schema['items'] ?? null);
            $found = [...$found, ...$this->objectsIn($schema['items'], [...$names, 0])];
        }
        if (in_array('object', $types, true)) {
            $found[] = [$names, ($schema['additionalProperties'] ?? true) !== false];
            foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
                self::assertIsArray($property);
                $found = [...$found, ...$this->objectsIn($property, [...$names, (string) $name])];
            }
        }

        return $found;
    }

    /**
     * A body that holds the unknown field alone, in the object `$names` lead to.
     *
     * @param list<string|int> $names
     * @return array<string, mixed>
     */
    private function bodyWithUnknownAt(array $names): array
    {
        if ($names === []) {
            return [self::UNKNOWN => 1];
        }
        $first = (string) array_shift($names);
        $inner = $this->bodyWithUnknownAt($names);

        // A list's one item is keyed 0, and PHP reads the digit as the integer.
        return [$first => $inner];
    }

    /** @return list<string> */
    private function operations(): array
    {
        return array_keys(OpenApiDocumentTest::operations());
    }

    /** @return array<mixed>|null The schema of the operation's JSON body, or null when it takes none. */
    private function bodySchema(string $operation): ?array
    {
        $body = OpenApiDocumentTest::operations()[$operation]['requestBody'] ?? null;
        if ($body === null) {
            return null;
        }
        self::assertIsArray($body);
        $content = $this->resolved($body)['content'] ?? null;
        self::assertIsArray($content);
        $media = $content['application/json'] ?? null;
        self::assertIsArray($media, $operation . ' takes no application/json.');
        self::assertIsArray($media['schema'] ?? null);

        return $media['schema'];
    }

    /** @return list<string> */
    private function queryParameters(string $operation): array
    {
        $names = [];
        $parameters = OpenApiDocumentTest::operations()[$operation]['parameters'] ?? [];
        self::assertIsArray($parameters);
        foreach ($parameters as $parameter) {
            self::assertIsArray($parameter);
            $parameter = $this->resolved($parameter);
            if (($parameter['in'] ?? null) === 'query') {
                self::assertIsString($parameter['name'] ?? null);
                $names[] = $parameter['name'];
            }
        }

        return $names;
    }

    /**
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private function resolved(array $node): array
    {
        while (is_string($node['$ref'] ?? null)) {
            $target = self::$document ??= OpenApiDocument::read();
            foreach (array_slice(explode('/', $node['$ref']), 1) as $segment) {
                self::assertIsArray($target);
                $target = $target[$segment] ?? null;
            }
            self::assertIsArray($target);
            $node = $target;
        }

        return $node;
    }

    /** @return array<string, mixed>|null An empty object, or null for an operation that takes no body. */
    private function emptyBody(string $operation): ?array
    {
        return $this->bodySchema($operation) === null ? null : [];
    }

    /** The uid of a new preset of Add Release Group Tags. */
    private function presetUid(): string
    {
        $created = $this->send('POST /task-presets', [], ['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'options' => ['release_groups' => ['nf']]]);
        $uid = $this->responseValue($created, 'data.uid');
        self::assertIsString($uid);

        return $uid;
    }

    /** @return list<array{mixed, mixed}> Each error's field and code. */
    private function errorsOf(Response $response): array
    {
        $errors = [];
        foreach ((array) $this->responseValue($response, 'errors') as $error) {
            self::assertIsArray($error);
            $errors[] = [$error['field'] ?? null, $error['code'] ?? null];
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @param list<string> $repeated
     */
    private function send(string $operation, array $query, ?array $body, array $repeated = [], string $uid = '00000000000000000000000000000000'): Response
    {
        [$method, $path] = explode(' ', $operation, 2);
        $path = preg_replace(['/\{(uid|key)\}/', '/\{[^}]+\}/'], [$uid, '1'], $path);
        $headers = $body === null ? [] : ['Content-Type' => 'application/json'];
        $response = $this->router()->dispatch(new Request($method, '/api/v1' . $path, $query, $headers, $body ?? [], repeatedQueryNames: $repeated));
        self::assertNotNull($response, 'No route answers ' . $operation);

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
