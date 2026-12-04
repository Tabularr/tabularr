<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\CurlErrno;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins which cURL error numbers mean the remote host was never reached. */
final class CurlErrnoTest extends TestCase
{
    /** @return iterable<string, array{int, bool}> */
    public static function numbers(): iterable
    {
        yield 'name did not resolve' => [CURLE_COULDNT_RESOLVE_HOST, true];
        yield 'proxy did not resolve' => [CURLE_COULDNT_RESOLVE_PROXY, true];
        yield 'connection refused' => [CURLE_COULDNT_CONNECT, true];
        yield 'TLS handshake failed' => [CURLE_SSL_CONNECT_ERROR, true];
        yield 'timed out' => [CURLE_OPERATION_TIMEDOUT, true];
        yield 'no error' => [CURLE_OK, false];
        yield 'byte cap stopped the body' => [CURLE_ABORTED_BY_CALLBACK, false];
        yield 'certificate failed verification' => [CURLE_SSL_PEER_CERTIFICATE, false];
        yield 'server returned an error' => [CURLE_HTTP_RETURNED_ERROR, false];
    }

    /** A host that answered anything at all was reached, whatever went wrong after. */
    #[DataProvider('numbers')]
    public function testOnlyANumberWhereNoServerAnsweredMeansUnreached(int $errno, bool $unreached): void
    {
        self::assertSame($unreached, CurlErrno::meansUnreached($errno));
    }
}
