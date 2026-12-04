<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\V1\Controllers\TriggersController;
use App\Web\Api\V1\Http\Cursor;
use App\Web\Api\V1\Idempotency\IdempotencyStore;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Resources\TriggerResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonPointer;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `/api/v1/triggers` reads the stored triggers, naming each preset by its uid and each hook
 * by the path an app calls.
 */
final class TriggersControllerTest extends TestCase
{
    public function testTheTriggersListInIdOrderWithTheirHooks(): void
    {
        $response = $this->controller()->list(new Request('GET', '/api/v1/triggers', ['includeTotal' => 'true']));

        $body = $this->body($response);
        self::assertSame(['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa03', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbb12'], array_column(JsonPointer::rows($body, '/data'), 'uid'));
        self::assertSame(['limit' => 50, 'nextCursor' => null, 'total' => 2], $body['page']);
        self::assertSame(
            ['uid' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbb12', 'name' => 'Bazarr subtitles', 'source' => 'bazarr', 'taskKey' => TaskKeys::of(CleanSubtitleFiles::class),
                'presetUids' => ['uid-strict', 'uid-loose'], 'enabled' => false, 'hasToken' => true, 'hookMethod' => 'GET', 'hookPath' => '/hooks/triggers/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbb12',
                'createdAt' => '2026-10-30T09:00:00Z', 'updatedAt' => '2026-10-31T10:30:00Z'],
            JsonPointer::at($body, '/data/1'),
        );
        OpenApiResponseValidator::assertMatches($response, '/triggers', 'GET');
    }

    public function testATriggerIsReadByItsUid(): void
    {
        $response = $this->controller()->get(new Request('GET', '/api/v1/triggers/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa03', [], [], [], ['uid' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa03']));

        self::assertSame(['POST', '/hooks/triggers/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa03'], [JsonPointer::at($this->body($response), '/data/hookMethod'), JsonPointer::at($this->body($response), '/data/hookPath')]);
        OpenApiResponseValidator::assertMatches($response, '/triggers/{uid}', 'GET');
    }

    public function testAnUnknownTriggerIsNotFound(): void
    {
        $response = $this->controller()->get(new Request('GET', '/api/v1/triggers/' . str_repeat('9', 32), [], [], [], ['uid' => str_repeat('9', 32)]));
        $row = $this->controller()->get(new Request('GET', '/api/v1/triggers/3', [], [], [], ['uid' => '3']));

        self::assertSame([404, 404], [$response->getStatusCode(), $row->getStatusCode()], 'A row number names no trigger.');
        OpenApiResponseValidator::assertMatches($response, '/triggers/{uid}', 'GET');
    }

    /** A cursor from another collection and an unknown parameter are refused, naming the parameter. */
    public function testABadQueryNamesItsParameter(): void
    {
        $list = $this->controller()->list(new Request('GET', '/api/v1/triggers', ['cursor' => Cursor::encode(['key' => 'x'])]));
        $item = $this->controller()->get(new Request('GET', '/api/v1/triggers/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa03', ['include' => 'presets'], [], [], ['uid' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa03']));

        self::assertSame([400, 'cursor'], [$list->getStatusCode(), JsonPointer::at($this->body($list), '/errors/0/field')]);
        self::assertSame([400, 'include'], [$item->getStatusCode(), JsonPointer::at($this->body($item), '/errors/0/field')]);
        OpenApiResponseValidator::assertMatches($list, '/triggers', 'GET');
        OpenApiResponseValidator::assertMatches($item, '/triggers/{uid}', 'GET');
    }

    /** A read the database fails is an internal error, as every v1 read answers it. */
    public function testAFailedReadIsAnInternalError(): void
    {
        $failing = self::createStub(TriggerRepository::class);
        $failing->method('listAll')->willReturn(Result::databaseFailure('The database is locked.'));

        $response = $this->controller($failing)->list(new Request('GET', '/api/v1/triggers'));

        self::assertSame([500, 'internal_error'], [$response->getStatusCode(), $this->body($response)['code']]);
        OpenApiResponseValidator::assertMatches($response, '/triggers', 'GET');
    }

    private function controller(?TriggerRepository $failing = null): TriggersController
    {
        $key = TaskKeys::of(CleanSubtitleFiles::class);
        $all = [
            12 => new Trigger(12, 'Bazarr subtitles', 'bazarr', $key, 4, false, [7, 6], '2026-10-30 09:00:00', '2026-10-31 10:30:00', uid: 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbb12'),
            3  => new Trigger(3, 'Sonarr imports', 'sonarr', $key, 4, true, [], '2026-10-29 09:00:00', '2026-10-29 09:00:00', uid: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa03'),
        ];
        $triggers = self::createStub(TriggerRepository::class);
        $triggers->method('listAll')->willReturn(Result::successWithArray(array_values($all)));
        $triggers->method('getById')->willReturnCallback(static fn(int $id): Result => isset($all[$id])
            ? Result::successWithObject($all[$id])
            : Result::fileNotFoundFailure('Trigger not found: ' . $id));
        $triggers->method('getByUid')->willReturnCallback(static function (string $uid) use ($all): Result {
            foreach ($all as $trigger) {
                if ($trigger->uid === $uid) {
                    return Result::successWithObject($trigger);
                }
            }

            return Result::fileNotFoundFailure('Trigger not found: ' . $uid);
        });
        $presets = self::createStub(TaskPresetRepository::class);
        $presets->method('listAll')->willReturn(Result::successWithArray([
            new TaskPreset(6, 'Loose', $key, null, [], '', '', null, null, null, 'uid-loose'),
            new TaskPreset(7, 'Strict', $key, null, [], '', '', null, null, null, 'uid-strict'),
        ]));

        return new TriggersController(
            new V1Auth(self::createStub(ApiAuthGuard::class)),
            new IdempotentRequests(self::createStub(IdempotencyStore::class), new ResultHandler(new SpyLogger())),
            $failing ?? $triggers,
            $presets,
            new TriggerResource(new \App\Tasks\Execution\TaskRegistry()),
            new ResultHandler(new SpyLogger()),
            new \App\Tasks\Execution\TaskRegistry(),
        );
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        /** @var array<string, mixed> */
        return $body;
    }
}
