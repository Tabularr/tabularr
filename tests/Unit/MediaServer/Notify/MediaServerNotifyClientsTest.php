<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerNotifyClients;
use PHPUnit\Framework\TestCase;

/** The registry answers with the client keyed under a connection type, or null. */
final class MediaServerNotifyClientsTest extends TestCase
{
    public function testItAnswersByTypeAndNullForATypeNoClientServes(): void
    {
        $client = self::createStub(MediaServerNotifyClient::class);
        $clients = new MediaServerNotifyClients(['jellyfin' => $client]);

        self::assertSame($client, $clients->forType('jellyfin'));
        self::assertNull($clients->forType('plex'));
    }
}
