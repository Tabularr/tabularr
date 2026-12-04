<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/** A bounded cast list and the total stored actor count. */
final readonly class TitleCast
{
    /** @param list<TitleCastMember> $members */
    public function __construct(public array $members, public int $total) {}
}
