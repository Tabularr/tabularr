<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/** Passes what the connection monitor hears on to each observer. The kernel lists them. */
final readonly class ServiceVersionObservers implements ServiceVersionObserver
{
    /** @param list<ServiceVersionObserver> $observers */
    public function __construct(private array $observers) {}

    #[\Override]
    public function observe(Connection $connection, string $version): void
    {
        foreach ($this->observers as $observer) {
            $observer->observe($connection, $version);
        }
    }
}
