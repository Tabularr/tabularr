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

    /**
     * The rows of an answer go in its body, so its header is one size for one file and for five
     * thousand, which a proxy's header buffer and a browser's header limit both need.
     */
    public function testRowsGoInTheBodySoTheHeaderIsOneSizeForAnyNumberOfFiles(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $answer = static fn(int $files): Response => JsonResponseHeader::withRowsInBody(
            'ctx:filesRenamed',
            ['jobId' => 12, 'taskKey' => 'a1'],
            ['fileIds' => range(1, $files), 'renamed' => array_map(static fn(int $id): array => ['fileId' => $id, 'newFilename' => "Film {$id} \xE9.mkv"], range(1, $files))],
            $logger,
        );

        $one = $answer(1);
        $many = $answer(5000);

        self::assertSame('{"ctx:filesRenamed":{"jobId":12,"taskKey":"a1"}}', $one->getHeaders()['HX-Trigger-After-Swap']);
        self::assertSame($one->getHeaders(), $many->getHeaders(), 'Every header is the same for one file and for 5,000.');
        self::assertSame('ctx:filesRenamed', $many->getHeaders()[JsonResponseHeader::BODY_HEADER]);
        self::assertStringStartsWith('application/json', $many->getHeaders()['Content-Type']);
        /** @var array{'ctx:filesRenamed': array{fileIds: list<int>, renamed: list<array{fileId: int, newFilename: string}>}} $body */
        $body = json_decode($many->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(range(1, 5000), $body['ctx:filesRenamed']['fileIds']);
        self::assertSame(['fileId' => 5000, 'newFilename' => "Film 5000 \u{FFFD}.mkv"], $body['ctx:filesRenamed']['renamed'][4999], 'A name that is not UTF-8 is sent cleaned, as in the header.');
    }

    /** An answer that cannot be encoded keeps its header, so the run it names is still followed. */
    public function testRowsThatCannotBeEncodedLeaveTheRunInTheHeader(): void
    {
        $rows = [];
        $rows['self'] = &$rows;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $response = JsonResponseHeader::withRowsInBody('ctx:pathMoved', ['jobId' => 3], $rows, $logger);

        self::assertSame('{"ctx:pathMoved":{"jobId":3}}', $response->getHeaders()['HX-Trigger-After-Swap']);
        self::assertArrayNotHasKey(JsonResponseHeader::BODY_HEADER, $response->getHeaders());
        self::assertSame('', $response->getBody());
    }
}
