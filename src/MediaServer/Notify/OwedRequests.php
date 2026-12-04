<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

/** What a stopped run still owes. It is not complete while a server does not answer what its requests are made from. */
final readonly class OwedRequests
{
    /** @param list<OwedRequest> $requests */
    public function __construct(
        public array $requests,
        public bool  $isComplete = true,
    ) {}
}
