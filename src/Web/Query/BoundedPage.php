<?php

declare(strict_types=1);

namespace App\Web\Query;

/**
 * Tells {@see FilterConditionBuilder} that the query reads one page of known files. A rule on a
 * title or its people then tests each row, because a semi-join reads its table whole.
 */
final readonly class BoundedPage
{
    /**
     * @param string|null $cellSource The track source whose alias the query joins, one row per
     *                                track. The Same rules on it test that row, rather than any
     *                                track of the file.
     */
    public function __construct(public ?string $cellSource = null) {}
}
