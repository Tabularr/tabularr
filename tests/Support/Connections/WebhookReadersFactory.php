<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Kernel\Definitions\MediaManagerDefinitions;
use App\MediaManager\MediaManagerWebhookReaders;
use DI\Container;
use PHPUnit\Framework\Assert;

/** Builds webhook readers through the production module wiring. */
final class WebhookReadersFactory
{
    public static function create(): MediaManagerWebhookReaders
    {
        $readers = (new Container(MediaManagerDefinitions::definitions()))->get(MediaManagerWebhookReaders::class);
        Assert::assertInstanceOf(MediaManagerWebhookReaders::class, $readers);
        return $readers;
    }
}
