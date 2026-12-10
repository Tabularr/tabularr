<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whether a failed transfer reached the server, which decides between "did not answer in time" and
 * "accepted the connection and sent nothing back". The figures are what libcurl 8.23 gave on a
 * Debian guest: a connection a firewall dropped, one that was refused, and one a listener accepted
 * and never answered.
 */
final class HttpClientConnectedTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function transfers(): iterable
    {
        // libcurl counts the 3 s it spent trying to connect as time before the transfer, so the
        // pretransfer time is not zero although nothing was ever connected to.
        yield 'a connection the network dropped, until the connect time limit' => [['connect_time_us' => 0, 'pretransfer_time_us' => 3_001_204, 'primary_ip' => ''], false];
        yield 'a refused connection' => [['connect_time_us' => 0, 'pretransfer_time_us' => 105, 'primary_ip' => ''], false];
        yield 'a listener that accepted and never answered' => [['connect_time_us' => 72, 'pretransfer_time_us' => 97, 'primary_ip' => '127.0.0.1'], true];
        yield 'a connection made within the clock\'s step' => [['connect_time_us' => 0, 'pretransfer_time_us' => 0, 'primary_ip' => '192.168.1.20'], true];
    }

    /** @param array<string, mixed> $info */
    #[DataProvider('transfers')]
    public function testATransferWasConnectedOnlyWhenItsConnectionWasMade(array $info, bool $connected): void
    {
        self::assertSame($connected, HttpClient::connectedFrom($info));
    }
}
