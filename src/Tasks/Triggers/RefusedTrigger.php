<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

/** An enabled trigger whose calls are refused, with when that began and why the newest one was. */
final readonly class RefusedTrigger
{
    public function __construct(
        public int                 $id,
        public string              $name,
        public string              $source,
        public string              $since,
        public TriggerRefusalCause $cause,
    ) {}
}
