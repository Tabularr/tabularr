<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Http;

use App\Web\Api\V1\Http\BodyFields;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\FieldError;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Problem;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * {@see BodyFields} reads typed fields, tells an absent field from `null`, and names every
 * bad field in one problem. {@see JsonBody} takes a JSON Merge Patch on `PATCH` only.
 */
final class BodyFieldsTest extends TestCase
{
    public function testItReadsEachTypeAndTellsAbsentFromNull(): void
    {
        $fields = new BodyFields(['name' => 'Netflix', 'enabled' => false, 'ids' => [3, 1, 3], 'uids' => ['a'], 'options' => [], 'groupId' => null]);

        self::assertSame(['Netflix', false, [3, 1], ['a'], [], null], [
            $fields->string('name'), $fields->bool('enabled'), $fields->positiveIntList('ids'),
            $fields->stringList('uids'), $fields->object('options'), $fields->positiveInt('groupId'),
        ]);
        self::assertSame([true, true, false, false], [$fields->has('groupId'), $fields->isNull('groupId'), $fields->has('color'), $fields->isNull('color')]);
        self::assertNull($fields->problem());
    }

    public function testEveryBadFieldIsNamedInOneProblem(): void
    {
        $fields = new BodyFields(['name' => 7, 'ids' => [0], 'mode' => 'deep', 'options' => ['a', 'b']]);
        $fields->require('taskKey');
        $fields->string('name');
        $fields->positiveIntList('ids');
        $fields->oneOf('mode', ['scan', 'scan_and_update']);
        $fields->object('options');

        $problem = $fields->problem();
        self::assertInstanceOf(Problem::class, $problem);
        self::assertSame(ErrorCode::ValidationFailed, $problem->code);
        self::assertSame(
            [['/taskKey', 'required'], ['/name', 'invalid'], ['/ids', 'invalid'], ['/mode', 'invalid'], ['/options', 'invalid']],
            array_map(static fn(FieldError $error): array => [$error->field, $error->code], $problem->errors),
        );
    }

    public function testAMergePatchIsAcceptedOnPatchOnly(): void
    {
        $patch = ['Content-Type' => JsonBody::MERGE_PATCH];

        self::assertSame(['name' => 'X'], JsonBody::fromRequest(new Request('PATCH', '/api/v1/tags/1', [], $patch, ['name' => 'X']), ['name']));
        $post = JsonBody::fromRequest(new Request('POST', '/api/v1/tags', [], $patch, ['name' => 'X']), ['name']);
        self::assertInstanceOf(Problem::class, $post);
        self::assertSame(ErrorCode::BadRequest, $post->code);
        self::assertSame([], JsonBody::optionalFromRequest(new Request('POST', '/api/v1/titles/1/rescan'), ['mode']));
    }
}
