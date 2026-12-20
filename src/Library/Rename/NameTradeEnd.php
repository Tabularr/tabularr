<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Models\Result;

/** Where each file of a trade of names ended, and why the trade did not end as planned, when it did not. */
final readonly class NameTradeEnd
{
    /**
     * @param array<int, string> $at The path of each member's file now.
     * @param array<int, list<SidecarMove>> $sidecars The files beside each member that Tabularr moved for it itself.
     * @param list<int> $movedByApp The members whose file Tabularr renamed itself, so a media manager has not seen the name.
     * @param Result<mixed>|null $failure The failure that ended the trade early, or null.
     * @param bool $finished Whether every file and folder the trade put aside has a name of its own again.
     * @param string|null $why Why a trade that is not finished could not be, or null.
     */
    public function __construct(
        public array $at,
        public array $sidecars = [],
        public array $movedByApp = [],
        public ?Result $failure = null,
        public bool $finished = true,
        public ?string $why = null,
    ) {}
}
