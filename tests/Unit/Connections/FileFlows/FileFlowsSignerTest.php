<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\FileFlows;

use App\Connections\FileFlows\FileFlowsSigner;
use PHPUnit\Framework\TestCase;

/** A FileFlows request is signed over the method, the decoded path, the time and the nonce. */
final class FileFlowsSignerTest extends TestCase
{
    public function testTheSignatureIsTheHmacOfTheDocumentedString(): void
    {
        self::assertSame(
            [
                'X-Timestamp: 1760000000',
                'X-Nonce: 9f86d081884c7d65',
                'X-Signature: ' . hash_hmac('sha256', 'GET:/api/status:1760000000:9f86d081884c7d65:', 'token'),
            ],
            FileFlowsSigner::headers('get', '/api/status', 'token', 1760000000, '9f86d081884c7d65'),
        );
    }

    public function testTheQueryStringIsLeftOutAndThePathIsDecoded(): void
    {
        $signature = FileFlowsSigner::headers('GET', '/api/library%2Dfile?status=0&skip=0&top=250', 'token', 1, 'n')[2];

        self::assertSame('X-Signature: ' . hash_hmac('sha256', 'GET:/api/library-file:1:n:', 'token'), $signature);
    }

    public function testEachRequestNowGetsAFreshNonceAndTheCurrentTime(): void
    {
        $first = FileFlowsSigner::headersNow('GET', '/api/status', 'token');
        $second = FileFlowsSigner::headersNow('GET', '/api/status', 'token');

        self::assertNotSame($first[1], $second[1]);
        self::assertEqualsWithDelta(time(), (int) substr($first[0], strlen('X-Timestamp: ')), 2);
        self::assertMatchesRegularExpression('/^X-Nonce: [0-9a-f]{32}$/', $first[1]);
    }
}
