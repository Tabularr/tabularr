<?php

declare(strict_types=1);

namespace App\Domain;

final class NewType
{
    // Flagged only when the test installs a module that declares the type.
    public function isFake(string $type): bool
    {
        return $type === 'fakeserver';
    }
}
