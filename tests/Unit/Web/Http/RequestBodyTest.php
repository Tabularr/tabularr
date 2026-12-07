<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Config\SettingsRegistry;
use App\Web\Http\Request;
use App\Web\Http\RequestBody;
use App\Web\Http\RequestBodyRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A body is decoded up to the signed-out limit until the caller is accepted. */
final class RequestBodyTest extends TestCase
{
    /** What sign-in, the claim, and the recovery form post fits, and nothing has to accept it. */
    public function testABodyOfTheSignedOutLimitIsDecodedForAnyone(): void
    {
        $body = RequestBody::undecoded(str_pad('{"code":"abcd"}', SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES), 'application/json');

        self::assertNull($body->refusal());
        self::assertSame(['code' => 'abcd'], $body->fields());
    }

    /** One byte more reads as empty however it is asked for, and decodes once the caller is accepted. */
    public function testABodyPastTheSignedOutLimitWaitsForTheCallerToBeAccepted(): void
    {
        $body = RequestBody::undecoded(str_pad('{"code":"abcd"}', SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES + 1), 'application/json');

        self::assertSame(RequestBodyRefusal::TooLargeSignedOut, $body->refusal());
        self::assertSame([], $body->fields());
        self::assertFalse($body->hasUnreadableJson());

        $body->accept();

        self::assertNull($body->refusal());
        self::assertSame(['code' => 'abcd'], $body->fields());
    }

    /** Asking a waiting body what it holds costs no memory, however heavy it would be decoded. */
    public function testAWaitingBodyIsNeverDecoded(): void
    {
        $request = self::request('[' . str_repeat('[1],', 250_000) . '[1]]');
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        self::assertSame([], $request->getBodyParams());
        self::assertSame('', $request->getStringInput('_csrf'));
        self::assertFalse($request->hasUnreadableJsonBody());
        self::assertFalse($request->hasOversizedBody());
        self::assertLessThan(1_000_000, memory_get_peak_usage() - $before);

        $request->acceptBody();

        self::assertCount(250_001, $request->getBodyParams());
    }

    /** A copy with route params reads the same body, so accepting the request accepts the copy. */
    public function testACopyWithRouteParamsSharesTheBody(): void
    {
        $request = self::request(str_pad('{"a":1}', SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES + 1));
        $copy = $request->withRouteParams(['id' => '7']);

        self::assertSame([], $copy->getBodyParams());
        $request->acceptBody();

        self::assertSame(['a' => 1], $copy->getBodyParams());
    }

    /** Accepting a body past the limit for every caller does not bring it back. */
    public function testAnOversizedBodyStaysRefused(): void
    {
        $body = RequestBody::oversized();
        $body->accept();

        self::assertSame(RequestBodyRefusal::TooLarge, $body->refusal());
        self::assertSame([], $body->fields());
    }

    /**
     * A form PHP parsed itself answers to the same limits, by its declared length or its values.
     *
     * @param array<string, string> $server
     * @param array<string, mixed> $post
     */
    #[DataProvider('parsedForms')]
    public function testAFormPhpParsedAnswersToTheSignedOutLimit(array $server, array $post, ?RequestBodyRefusal $refusal): void
    {
        $request = Request::fromInputs($server, [], $post, [], static fn(int $maxBytes): string => '');

        self::assertSame($refusal, $request->bodyRefusal());
        self::assertSame($refusal === null ? $post : [], $request->getBodyParams());

        $request->acceptBody();

        self::assertNull($request->bodyRefusal());
        self::assertSame($post, $request->getBodyParams());
    }

    /** @return iterable<string, array{array<string, string>, array<string, mixed>, ?RequestBodyRefusal}> */
    public static function parsedForms(): iterable
    {
        $limit = SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES;

        yield 'declared at the limit' => [['CONTENT_LENGTH' => (string) $limit], ['username' => 'a'], null];
        yield 'declared past it' => [['CONTENT_LENGTH' => (string) ($limit + 1)], ['username' => 'a'], RequestBodyRefusal::TooLargeSignedOut];
        yield 'chunked, at the limit' => [[], ['a' => [str_repeat('x', $limit - 1)], 'b' => 'y'], null];
        yield 'chunked, past it' => [[], ['a' => [str_repeat('x', $limit)], 'b' => 'y'], RequestBodyRefusal::TooLargeSignedOut];
        yield 'a multipart form past the limit for every caller' => [
            ['CONTENT_LENGTH' => (string) (SettingsRegistry::REQUEST_BODY_MAX_BYTES * 4)],
            ['q' => '1'],
            RequestBodyRefusal::TooLargeSignedOut,
        ];
    }

    /**
     * PHP keeps the first `max_input_vars` values of a form and drops the rest with only a
     * warning, so a form that holds that many values may have lost some. It is refused for every
     * caller rather than acted on in part, and a form of one value fewer is read.
     */
    public function testAFormPhpMayHaveCutShortIsRefused(): void
    {
        $full = ['_csrf' => 't', 'title_ids' => array_map(strval(...), range(1, 9))];
        $cut = Request::fromInputs(['CONTENT_LENGTH' => '200'], [], $full, [], static fn(int $maxBytes): string => '', phpFieldLimit: 10);
        $cut->acceptBody();

        self::assertSame(RequestBodyRefusal::TooManyFields, $cut->bodyRefusal());
        self::assertSame([], $cut->getBodyParams());

        $whole = Request::fromInputs(['CONTENT_LENGTH' => '200'], [], $full, [], static fn(int $maxBytes): string => '', phpFieldLimit: 11);
        $whole->acceptBody();

        self::assertNull($whole->bodyRefusal());
        self::assertSame($full, $whole->getBodyParams());
    }

    /**
     * PHP finds a member of an object by its key, and keys that share a slot are looked through one
     * by one, so an object of very many members can take minutes to decode. One past the limit is
     * refused before it is decoded, wherever in the body it is.
     */
    #[DataProvider('bodiesByTheirLargestObject')]
    public function testAnObjectOfMoreMembersThanTheLimitIsNotDecoded(string $raw, ?RequestBodyRefusal $refusal): void
    {
        $body = RequestBody::undecoded($raw, 'application/json');
        $body->accept();

        self::assertSame($refusal, $body->refusal());
        self::assertSame($refusal === null, $body->fields() !== []);
    }

    /** @return iterable<string, array{string, ?RequestBodyRefusal}> */
    public static function bodiesByTheirLargestObject(): iterable
    {
        $limit = SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS;
        $members = static fn(int $count, string $prefix = 'k'): string => implode(',', array_map(static fn(int $i): string => '"' . $prefix . $i . '":0', range(1, $count)));

        yield 'an object at the limit' => ['{' . $members($limit) . '}', null];
        yield 'an object past it' => ['{' . $members($limit + 1) . '}', RequestBodyRefusal::TooManyMembers];
        yield 'an object past it inside a list' => ['{"files":[1,{' . $members($limit + 1) . '}]}', RequestBodyRefusal::TooManyMembers];
        yield 'an object past it after others' => ['[{"a":{"b":1}},{' . $members($limit + 1) . '}]', RequestBodyRefusal::TooManyMembers];
        yield 'many small objects' => ['[' . implode(',', array_fill(0, $limit + 1, '{"a":1,"b":2}')) . ']', null];
        yield 'two objects at the limit' => ['[{' . $members($limit) . '},{' . $members($limit, 'j') . '}]', null];
        yield 'colons and braces inside strings' => ['{"a":"' . str_repeat('{\\":\"', $limit + 1) . '"}', null];
        yield 'a list of many values' => ['{"ids":[' . implode(',', range(1, $limit * 3)) . ']}', null];
        yield 'a form at the limit' => [implode('&', array_map(static fn(int $i): string => "k{$i}=1", range(1, $limit))), null];
        yield 'a form past it' => [implode('&', array_map(static fn(int $i): string => "k{$i}=1", range(1, $limit + 1))), RequestBodyRefusal::TooManyMembers];
    }

    private static function request(string $raw): Request
    {
        return Request::fromInputs(['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'], [], [], [], static fn(int $maxBytes): string => $raw);
    }
}
