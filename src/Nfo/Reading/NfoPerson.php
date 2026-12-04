<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** One credit of a block. The role is an actor's character or a crew member's job. */
final readonly class NfoPerson
{
    public function __construct(
        public string $name,
        public ?string $role = null,
        public bool $guest = false,
    ) {}
}
