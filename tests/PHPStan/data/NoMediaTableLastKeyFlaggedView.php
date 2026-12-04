<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

final class NoMediaTableLastKeyFlaggedView
{
    public function getKey(): void
    {
        $key = 'media_table.last_view';
    }
}
