<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps\Fixture;

/** A migration step whose message counts rows by hand. */
final class V2NotShipped
{
    public function message(int $n): string
    {
        return 'Moved ' . $n . ' row(s).';
    }
}
