<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Web\Http\Request;
use App\Web\Http\RequestBody;
use App\Web\Http\RequestBodyRefusal;
use App\Web\Security\OversizedBodyGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** The 413 for a body past the limit, in the shape each client reads. */
final class OversizedBodyGuardTest extends TestCase
{
    public function testABodyWithinTheLimitGoesOn(): void
    {
        $logger = new SpyLogger();

        self::assertNull((new OversizedBodyGuard($logger))->refusalFor(new Request('POST', '/ui/media/selection/summary', body: ['a' => 1])));
        self::assertSame([], $logger->messagesAt(LogLevel::Notice));
    }

    /**
     * A fetch names no `Accept` of its own, so JSON is the default and only a navigation gets a page.
     *
     * @param non-empty-string $contentType
     * @param array<string, string> $headers
     */
    #[DataProvider('clients')]
    public function testEachClientGetsItsShape(string $contentType, array $headers): void
    {
        $response = (new OversizedBodyGuard(new SpyLogger()))->refusalFor(self::oversized($headers));

        self::assertNotNull($response);
        self::assertSame(413, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? '');
        self::assertStringStartsWith($contentType, $response->getHeaders()['Content-Type'] ?? '');
        self::assertStringContainsString('What you sent is larger than 8 MB, the most Tabularr reads at once, so none of it was read. Send a smaller text or file.', $response->getBody());
        self::assertStringNotContainsString('select fewer', $response->getBody());
        if ($contentType === 'application/json') {
            $body = json_decode($response->getBody(), true);
            self::assertIsArray($body);
            self::assertSame([false, 'content_too_large'], [$body['ok'] ?? null, $body['code'] ?? null]);
        }
    }

    /** @return array<string, array{non-empty-string, array<string, string>}> */
    public static function clients(): array
    {
        return [
            'a fetch that names no Accept' => ['application/json', ['Sec-Fetch-Mode' => 'cors', 'Accept' => '*/*']],
            'a JSON client'                => ['application/json', ['Accept' => 'application/json']],
            'HTMX'                         => ['application/json', ['HX-Request' => 'true', 'Accept' => 'text/html']],
            'a script'                     => ['application/json', []],
            'a page navigation'            => ['text/html', ['Sec-Fetch-Mode' => 'navigate', 'Accept' => 'text/html']],
        ];
    }

    /** A form PHP may have cut short is refused with a sentence that says why nothing was done. */
    public function testAFormPhpMayHaveCutShortIsRefusedWithAReason(): void
    {
        $logger = new SpyLogger();
        $request = Request::fromInputs(
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/ui/libraries/purge-albums-without-media', 'CONTENT_LENGTH' => '90'],
            [],
            ['title_ids' => ['1', '2', '3']],
            [],
            static fn(int $maxBytes): string => '',
            phpFieldLimit: 3,
        );
        $request->acceptBody();

        $response = (new OversizedBodyGuard($logger))->refusalFor($request);

        self::assertNotNull($response);
        self::assertSame(413, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame('What you sent holds as many values as the web server reads in one form, so the rest may have been left out and none of it was read. Choose fewer items and try again.', $body['error'] ?? null);
        self::assertSame(['Refused POST /ui/libraries/purge-albums-without-media: the form holds as many values as max_input_vars allows, so PHP may have left some out.'], $logger->messagesAt(LogLevel::Notice));
    }

    /** A notice, so a caller nobody signed in writes no Events row. */
    public function testTheRefusalIsLoggedAsANotice(): void
    {
        $logger = new SpyLogger();

        (new OversizedBodyGuard($logger))->refusalFor(self::oversized([]));

        self::assertSame(['Refused POST /ui/media/selection/summary: the request body is larger than 8 MB.'], $logger->messagesAt(LogLevel::Notice));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /** The check before sign-in answers for the limit of every caller alone, and decodes nothing. */
    public function testTheCheckBeforeSignInLeavesASmallerBodyAlone(): void
    {
        $guard = new OversizedBodyGuard(new SpyLogger());

        self::assertNotNull($guard->oversizedRefusal(self::oversized([])));
        self::assertNull($guard->oversizedRefusal(self::waiting()));
        self::assertNull($guard->oversizedRefusal(new Request('POST', '/login', body: ['a' => 1])));
    }

    /** A caller nobody signed in is told the smaller limit, and the log says nobody was signed in. */
    public function testABodyPastTheSignedOutLimitNamesThatLimit(): void
    {
        $logger = new SpyLogger();

        $response = (new OversizedBodyGuard($logger))->refusalFor(self::waiting());

        self::assertNotNull($response);
        self::assertSame(413, $response->getStatusCode());
        self::assertStringContainsString('What you sent is larger than 64 KB, the most Tabularr reads before you sign in, so sign in and send it again.', $response->getBody());
        self::assertStringContainsString('"code":"content_too_large"', $response->getBody());
        self::assertSame(['Refused POST /login: the request body is larger than 64 KB and nobody is signed in.'], $logger->messagesAt(LogLevel::Notice));
    }

    /** The public API and the hooks say the same in a problem. */
    public function testEachRefusalHasItsProblem(): void
    {
        self::assertSame('The request body is larger than 8 MB, the most Tabularr reads.', OversizedBodyGuard::problemFor(RequestBodyRefusal::TooLarge)->detail);
        self::assertSame('The request body is larger than 64 KB, the most Tabularr reads before you sign in.', OversizedBodyGuard::problemFor(RequestBodyRefusal::TooLargeSignedOut)->detail);
        self::assertSame('The request body needs more memory to read than Tabularr has left.', OversizedBodyGuard::problemFor(RequestBodyRefusal::TooHeavy)->detail);
        self::assertSame('An object in the request body has more than 20,000 members, the most Tabularr reads in one object.', OversizedBodyGuard::problemFor(RequestBodyRefusal::TooManyMembers)->detail);
    }

    private static function waiting(): Request
    {
        return new Request('POST', '/login', [], [], RequestBody::undecoded(str_repeat(' ', SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES + 1), 'application/json'));
    }

    /** @param array<string, string> $headers */
    private static function oversized(array $headers): Request
    {
        return new Request('POST', '/ui/media/selection/summary', [], $headers, RequestBody::oversized());
    }
}
