<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Config\SettingsRegistry;
use App\Core\Http\RequestBodyMemory;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The request factory preserves input parsing and lazy body reads. */
final class RequestFromGlobalsTest extends TestCase
{
    public function testUrlencodedBodyPreservesDottedKeysAndDecodesPairs(): void
    {
        $request = Request::fromInputs([], [], [], [], static fn(): string
            => 'ui.show_poster_in_detail=1&ui%2Etitle=Hello+world%21&token=a=b&repeat=first&repeat=last');

        self::assertSame([
            'ui.show_poster_in_detail' => '1',
            'ui.title' => 'Hello world!',
            'token' => 'a=b',
            'repeat' => 'last',
        ], $request->getBodyParams());
    }

    /** FrankenPHP's header map has no Host, so the server's own copy answers every reader. */
    public function testAHeaderMapWithNoHostTakesTheServersHost(): void
    {
        $request = Request::fromInputs(['HTTP_HOST' => 'vps.example.net:8091'], [], [], ['Accept' => '*/*'], static fn(): string => '');

        self::assertSame('vps.example.net:8091', $request->getHeader('Host'));
        self::assertSame('vps.example.net:8091', $request->getHeader('host'));
        self::assertSame('vps.example.net:8091', $request->withRouteParams(['id' => '1'])->getHeader('Host'));
        self::assertSame('*/*', $request->getHeader('Accept'));
    }

    /** A Host in the header map is the client's own and stays as it came. */
    public function testAHostInTheHeaderMapWins(): void
    {
        $request = Request::fromInputs(['HTTP_HOST' => 'other:1'], [], [], ['host' => 'debian13:7676'], static fn(): string => '');

        self::assertSame('debian13:7676', $request->getHeader('Host'));
    }

    /** PHP keeps the last of a parameter named twice, so the request says which those are. */
    public function testAParameterNamedTwiceIsReported(): void
    {
        $server = ['REQUEST_URI' => '/api/v1/titles?tagId=1&kind=movie&tag%49d=2&&x'];
        $request = Request::fromInputs($server, ['tagId' => '2', 'kind' => 'movie', 'x' => ''], [], [], static fn(): string => '');

        self::assertSame(['tagId'], $request->repeatedQueryNames());
        self::assertSame(['tagId'], $request->withRouteParams(['id' => '1'])->repeatedQueryNames());
        self::assertSame([], Request::fromInputs(['REQUEST_URI' => '/api/v1/titles'], [], [], [], static fn(): string => '')->repeatedQueryNames());
    }

    /** With neither, there is no Host. */
    public function testNoHostAnywhereLeavesTheHeaderAbsent(): void
    {
        $request = Request::fromInputs([], [], [], ['Accept' => '*/*'], static fn(): string => '');

        self::assertNull($request->getHeader('Host'));
        self::assertSame('', (string) $request->getHeader('Host', ''));
    }

    public function testJsonObjectTakesPrecedenceOverUrlencodedParsing(): void
    {
        $request = Request::fromInputs([], [], [], [], static fn(): string
            => '{"ui.show_poster_in_detail":true,"title":"a=b&c=d","nested":{"count":2}}');

        self::assertSame([
            'ui.show_poster_in_detail' => true,
            'title' => 'a=b&c=d',
            'nested' => ['count' => 2],
        ], $request->getBodyParams());
    }

    public function testNonemptyPostSkipsBodyReadAndKeepsUnderscoreFallback(): void
    {
        $post = ['ui_show_poster_in_detail' => '0'];
        $request = Request::fromInputs([], [], $post, [], static function (): string|false {
            self::fail('The body reader runs with a populated post array.');
        });

        self::assertSame($post, $request->getBodyParams());
        self::assertSame('0', $request->getInputParam('ui.show_poster_in_detail'));
    }

    #[DataProvider('binaryContentTypes')]
    public function testBinaryBodySkipsBodyRead(string $contentType): void
    {
        $request = Request::fromInputs(['CONTENT_TYPE' => $contentType], [], [], [], static function (): string|false {
            self::fail('The body reader runs for a binary upload.');
        });

        self::assertSame([], $request->getBodyParams());
    }

    /** @return array<string, array{string}> */
    public static function binaryContentTypes(): array
    {
        return [
            'plain' => ['application/octet-stream'],
            'charset' => ['application/octet-stream; charset=UTF-8'],
            'case and spaces' => [' APPLICATION/OCTET-STREAM ; charset=UTF-8'],
        ];
    }

    #[DataProvider('emptyBodies')]
    public function testEmptyBodyStaysEmpty(string|false $body): void
    {
        // Whitespace has no valid form pairs, so removing trim from the body guard is an equivalent mutation.
        $request = Request::fromInputs([], [], [], [], static fn(): string|false => $body);

        self::assertSame([], $request->getBodyParams());
    }

    /** @return array<string, array{string|false}> */
    public static function emptyBodies(): array
    {
        return [
            'blank' => [''],
            'whitespace' => [" \t\r\n"],
            'read failure' => [false],
        ];
    }

    public function testPairWithoutEqualsIsSkipped(): void
    {
        $request = Request::fromInputs([], [], [], [], static fn(): string => 'ignored&kept=value&=empty-key&empty=');

        self::assertSame(['kept' => 'value', '' => 'empty-key', 'empty' => ''], $request->getBodyParams());
    }

    public function testBodyContainingOnlyPairsWithoutEqualsStaysEmpty(): void
    {
        $request = Request::fromInputs([], [], [], [], static fn(): string => 'ignored&also-ignored');

        self::assertSame([], $request->getBodyParams());
    }

    public function testMissingServerKeysDefaultToGetAndRoot(): void
    {
        $request = Request::fromInputs([], [], [], [], static fn(): string => '');

        self::assertSame('GET', $request->getMethod());
        self::assertSame('/', $request->getPath());
    }

    public function testServerMethodAndUriAndQueryReachRequest(): void
    {
        $request = Request::fromInputs(
            ['REQUEST_METHOD' => 'patch', 'REQUEST_URI' => '/settings/save/?ignored=uri'],
            ['ui.sort' => 'title'],
            [],
            [],
            static fn(): string => '',
        );

        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('/settings/save', $request->getPath());
        self::assertSame(['ui.sort' => 'title'], $request->getQueryParams());
    }

    public function testUriWithoutPathDefaultsToRoot(): void
    {
        $request = Request::fromInputs(['REQUEST_URI' => '?page=2'], [], [], [], static fn(): string => '');

        self::assertSame('/', $request->getPath());
    }

    public function testUnavailableHeadersUseOnlyHttpServerKeys(): void
    {
        $request = Request::fromInputs([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FOO' => 'server value',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MULTI_WORD' => 42,
        ], [], [], null, static fn(): string => '');

        self::assertSame('server value', $request->getHeader('X-FOO'));
        self::assertSame('42', $request->getHeader('x-multi-word'));
        self::assertNull($request->getHeader('Content-Type'));
        self::assertNull($request->getHeader('Remote-Addr'));
    }

    public function testSuppliedHeadersTakePrecedenceOverServerFallback(): void
    {
        $request = Request::fromInputs(['HTTP_X_FOO' => 'server'], [], [], ['X-Foo' => 'supplied'], static fn(): string => '');

        self::assertSame('supplied', $request->getHeader('x-foo'));
    }

    /** A body declared JSON that does not decode is marked, so a JSON endpoint can refuse it. */
    public function testAJsonBodyThatDoesNotDecodeIsMarkedUnreadable(): void
    {
        $broken = Request::fromInputs(['CONTENT_TYPE' => 'application/json; charset=UTF-8'], [], [], [], static fn(): string => '{"taskKey": "abcdef12"');
        $form = Request::fromInputs(['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], [], [], [], static fn(): string => 'not json');
        $object = Request::fromInputs(['CONTENT_TYPE' => 'application/json'], [], [], [], static fn(): string => '{"taskKey": "abcdef12"}');

        self::assertTrue($broken->hasUnreadableJsonBody());
        self::assertTrue($broken->withRouteParams(['id' => '7'])->hasUnreadableJsonBody());
        self::assertFalse($form->hasUnreadableJsonBody());
        self::assertFalse($object->hasUnreadableJsonBody());
    }

    /** A declared length past the limit refuses the body without reading it. */
    #[DataProvider('oversizedLengths')]
    public function testABodyDeclaredPastTheLimitIsNeverRead(string $length): void
    {
        $request = Request::fromInputs(
            ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => $length],
            [],
            [],
            [],
            static function (int $maxBytes = 0): string|false {
                self::fail('The body reader runs for a body past the limit.');
            },
        );

        self::assertTrue($request->hasOversizedBody());
        self::assertTrue($request->withRouteParams(['id' => '7'])->hasOversizedBody());
        self::assertFalse($request->hasUnreadableJsonBody());
        self::assertSame([], $request->getBodyParams());
    }

    /** @return array<string, array{string}> */
    public static function oversizedLengths(): array
    {
        return [
            'one byte past'    => [(string) (SettingsRegistry::REQUEST_BODY_MAX_BYTES + 1)],
            'spaces around it' => [' ' . (SettingsRegistry::REQUEST_BODY_MAX_BYTES + 1) . ' '],
            'past PHP_INT_MAX' => ['99999999999999999999999'],
        ];
    }

    /** A chunked body declares no length, so the read stops one byte past the limit and nothing is decoded. */
    #[DataProvider('lengthsThatDeclareNothing')]
    public function testABodyOfNoDeclaredLengthIsReadNoFurtherThanTheLimit(?string $length): void
    {
        $asked = null;
        $sent = '{"files":[1]}' . str_repeat(' ', SettingsRegistry::REQUEST_BODY_MAX_BYTES);
        $request = Request::fromInputs(
            ['CONTENT_TYPE' => 'application/json'] + ($length === null ? [] : ['CONTENT_LENGTH' => $length]),
            [],
            [],
            [],
            static function (int $maxBytes = PHP_INT_MAX) use (&$asked, $sent): string {
                $asked = $maxBytes;

                return substr($sent, 0, $maxBytes);
            },
        );

        self::assertSame(SettingsRegistry::REQUEST_BODY_MAX_BYTES + 1, $asked);
        self::assertTrue($request->hasOversizedBody());
        self::assertSame([], $request->getBodyParams());
        self::assertFalse($request->hasUnreadableJsonBody());
    }

    /** @return array<string, array{?string}> */
    public static function lengthsThatDeclareNothing(): array
    {
        return [
            'absent'       => [null],
            'blank'        => [''],
            'not a number' => ['many'],
            'negative'     => ['-9000000'],
            'understated'  => ['13'],
        ];
    }

    /** A body of exactly the limit is decoded, with its length declared or not. */
    #[DataProvider('lengthsAtTheLimit')]
    public function testABodyOfTheLimitIsDecoded(?string $length): void
    {
        $body = str_pad('{"files":[1]}', SettingsRegistry::REQUEST_BODY_MAX_BYTES);
        $request = Request::fromInputs(
            ['CONTENT_TYPE' => 'application/json'] + ($length === null ? [] : ['CONTENT_LENGTH' => $length]),
            [],
            [],
            [],
            static fn(int $maxBytes = PHP_INT_MAX): string => substr($body, 0, $maxBytes),
        );
        $request->acceptBody();

        self::assertFalse($request->hasOversizedBody());
        self::assertSame(['files' => [1]], $request->getBodyParams());
    }

    /** @return array<string, array{?string}> */
    public static function lengthsAtTheLimit(): array
    {
        return [
            'declared' => [(string) SettingsRegistry::REQUEST_BODY_MAX_BYTES],
            'absent'   => [null],
        ];
    }

    /**
     * A form past PHP's own `post_max_size` arrives with no fields, so it is refused as too large
     * rather than handled as a form that left every field out.
     */
    #[DataProvider('formTypes')]
    public function testAFormPastPhpsLimitIsRefusedAsTooLarge(string $contentType): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => $contentType, 'CONTENT_LENGTH' => (string) (3 * 1024 * 1024)];
        $read = static fn(int $maxBytes = 0): string => '';

        self::assertTrue(Request::fromInputs($server, [], [], [], $read, 2 * 1024 * 1024)->hasOversizedBody());
        self::assertFalse(Request::fromInputs($server, [], [], [], $read, 4 * 1024 * 1024)->hasOversizedBody());
        self::assertFalse(Request::fromInputs($server, [], [], [], $read, 0)->hasOversizedBody());
        self::assertFalse(Request::fromInputs($server, [], ['q' => '1'], [], $read, 2 * 1024 * 1024)->hasOversizedBody());
    }

    /** @return array<string, array{string}> */
    public static function formTypes(): array
    {
        return [
            'urlencoded' => ['application/x-www-form-urlencoded; charset=UTF-8'],
            'multipart'  => ['multipart/form-data; boundary=x'],
        ];
    }

    /** PHP's `post_max_size` as bytes, 0 being no limit. */
    public function testPhpsLimitReadsAsBytes(): void
    {
        self::assertSame(8 * 1024 * 1024, Request::phpPostLimit('8M'));
        self::assertSame(512 * 1024, Request::phpPostLimit(' 512k '));
        self::assertSame(1024 ** 3, Request::phpPostLimit('1G'));
        self::assertSame(1000, Request::phpPostLimit('1000'));
        self::assertSame(0, Request::phpPostLimit('0'));
        self::assertSame(0, Request::phpPostLimit('lots'));
        self::assertSame(0, Request::phpPostLimit(false));
    }

    /** A streamed upload and a form PHP already parsed are never decoded here, so no limit applies. */
    public function testABodyThatIsNotDecodedHasNoLimit(): void
    {
        $length = ['CONTENT_LENGTH' => (string) (SettingsRegistry::REQUEST_BODY_MAX_BYTES * 4)];
        $fail = static function (int $maxBytes = 0): string|false {
            self::fail('The body reader runs for a body that is not decoded.');
        };

        $upload = Request::fromInputs($length + ['CONTENT_TYPE' => 'application/octet-stream'], [], [], [], $fail);
        $form = Request::fromInputs($length + ['CONTENT_TYPE' => 'multipart/form-data'], [], ['q' => '1'], [], $fail);

        self::assertFalse($upload->hasOversizedBody());
        self::assertFalse($form->hasOversizedBody());
        $form->acceptBody();
        self::assertSame(['q' => '1'], $form->getBodyParams());
    }

    /** The limit holds the largest body a page posts, a select all whose ids have seven digits. */
    public function testASelectAllOverAMillionFilesFitsTheLimit(): void
    {
        $body = json_encode([
            'task_key'       => 'c0ffee12',
            'media_file_ids' => range(1_000_000, 1_999_999),
            'folder_paths'   => [],
            'trigger_source' => 'manual',
            'options'        => array_fill_keys(range(1, 100), 'an option value of some length'),
            '_csrf'          => str_repeat('a', 64),
        ], JSON_THROW_ON_ERROR);

        self::assertLessThan(SettingsRegistry::REQUEST_BODY_MAX_BYTES, strlen($body));
        // The default memory limit is 256 MB, so a worker has room to decode it.
        self::assertLessThan(64 * 1024 * 1024, RequestBodyMemory::forJson($body));
    }

    public function testSuppliedEmptyHeadersDoNotUseServerFallback(): void
    {
        $request = Request::fromInputs(['HTTP_X_FOO' => 'server'], [], [], [], static fn(): string => '');

        self::assertNull($request->getHeader('X-Foo'));
    }
}
