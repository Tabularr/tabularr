<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Http;

use App\Core\Http\HttpClient;
use App\Core\Process\ProcessSwitch;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\SpyLogger;

/** The stand-in answers its own requests, and a client that is no stand-in still sends nothing in the same test. */
final class FakeCurlHttpClientTest extends TestCase
{
    use BuildsDestinationPolicy;

    public function testOnlyTheStandInsOwnRequestsPassTheSwitch(): void
    {
        $logger = new SpyLogger();
        $fake = new FakeCurlHttpClient($logger, new ScriptedTlsPolicy(true), self::destinationPolicy(7676));
        $fake->body = 'scripted';

        self::assertSame('scripted', $fake->get('http://203.0.113.10/a')['body']);
        self::assertTrue(ProcessSwitch::OutboundRequests->isOff(), 'The switch is back once the request is answered.');

        $real = new HttpClient($logger, new ScriptedTlsPolicy(true), self::destinationPolicy(7676));
        self::assertSame(ProcessSwitch::OutboundRequests->refusal(), $real->get('http://203.0.113.10/a')['error']);
        self::assertSame(ProcessSwitch::OutboundRequests->refusal(), $fake->getConcurrent(['http://203.0.113.10/a'])[0]['error']);
    }
}
