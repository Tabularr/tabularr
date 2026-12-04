<?php

declare(strict_types=1);

namespace App\Web\Confirm;

/** The lines of a confirm, as the page that opens it hands them to the browser. */
final class ConfirmLines
{
    /**
     * @param list<Consequence> $consequences
     * @return list<string>
     */
    public static function of(array $consequences): array
    {
        return array_map(static fn(Consequence $consequence): string => $consequence->text(), $consequences);
    }
}
