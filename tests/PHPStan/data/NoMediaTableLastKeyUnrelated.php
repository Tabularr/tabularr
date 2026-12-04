<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

final class NoMediaTableLastKeyUnrelated
{
    public function getKey(): void
    {
        $key = 'ui.default_view_mode';
    }
}
