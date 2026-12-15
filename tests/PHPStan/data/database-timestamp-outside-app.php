<?php

declare(strict_types=1);

namespace Tests\Fixture\DatabaseTimestamp;

/** A test stamps its fixture rows as it likes, so the rule leaves code outside App\ alone. */
final class StampsAFixtureRow
{
    public function stamp(int $at): string
    {
        return gmdate('Y-m-d H:i:s', $at);
    }
}
