<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Stand-in for MercureTransport. Any class that injects this outside
 * the allowlisted publisher is violating the "keep transport separate" rule.
 */
final class FakeMercureTransport
{
}

/**
 * Flagged: injects MercureTransport directly instead of going through
 * the MercurePublisher API.
 */
final class ServiceBypassingPublisher
{
    public function __construct(
        private readonly FakeMercureTransport $transport,
    ) {
    }

    public function doPublish(string $topic, array $event): void
    {
        // Direct call to transport. Bypasses publisher entirely.
        $this->transport->publish($topic, $event);
    }
}

/**
 * Flagged: injects both MercurePublisher AND MercureTransport directly.
 * Only the transport parameter triggers the error.
 */
final class ServiceWithBoth
{
    public function __construct(
        private readonly AllowedPublisher    $publisher,
        private readonly FakeMercureTransport $transport,
    ) {
    }
}

/**
 * NOT flagged: injects only MercurePublisher. The correct pattern.
 */
final class ServiceUsingPublisher
{
    public function __construct(
        private readonly AllowedPublisher $publisher,
    ) {
    }
}

/**
 * NOT flagged: this class is the publisher itself. It is allowed to
 * inject MercureTransport because it wraps it.
 */
final class AllowedPublisher
{
    public function __construct(
        private readonly FakeMercureTransport $transport,
    ) {
    }

    public function publish(string $topic, array $event): void
    {
        $this->transport->publish($topic, $event);
    }
}
