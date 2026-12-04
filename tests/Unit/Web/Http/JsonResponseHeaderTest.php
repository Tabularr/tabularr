<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Response;
use PHPUnit\Framework\TestCase;

/** Pins JSON header encoding and the failure policy without sending HTTP output. */
final class JsonResponseHeaderTest extends TestCase
{
    public function testEncodesTriggerAndPreservesResponse(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $response = JsonResponseHeader::apply(Response::html('body', 202)->withHeader('X-Test', 'kept'), ['refresh' => ['path' => '/média']], $logger);

        $header = $response->getHeaders()['HX-Trigger'];
        self::assertSame('{"refresh":{"path":"/m\u00e9dia"}}', $header);
        self::assertSame(1, preg_match('/^[\x20-\x7E]*$/', $header), 'A header a browser reads as Latin-1 carries ASCII only.');
        self::assertSame(['refresh' => ['path' => '/média']], json_decode($header, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('kept', $response->getHeaders()['X-Test']);
        self::assertSame('body', $response->getBody());
        self::assertSame(202, $response->getStatusCode());
    }

    /** One name that is not UTF-8 costs no toast and no refresh. */
    public function testTextThatIsNotUtf8IsSentCleaned(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $response = JsonResponseHeader::apply(Response::html('done'), ['toast' => "Moved Film \xE9.mkv"], $logger);

        self::assertSame('{"toast":"Moved Film \\ufffd.mkv"}', $response->getHeaders()['HX-Trigger']);
    }

    public function testRecursionLogsAndOmitsOtherJsonHeader(): void
    {
        $payload = [];
        $payload['self'] = &$payload;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Could not encode response header X-Payload: Recursion detected.', LogCategory::forClass(JsonResponseHeader::class));
        $response = JsonResponseHeader::apply(Response::html(''), $payload, $logger, 'X-Payload');

        self::assertArrayNotHasKey('X-Payload', $response->getHeaders());
    }
}
