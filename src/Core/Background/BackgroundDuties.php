<?php

declare(strict_types=1);

namespace App\Core\Background;

/** The duties of the background runner, in the order a pass ticks them. */
final readonly class BackgroundDuties
{
    /** @param list<DeferredDuty> $all */
    public function __construct(public array $all) {}
}
