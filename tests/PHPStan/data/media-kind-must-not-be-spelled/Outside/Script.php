<?php

declare(strict_types=1);

// Not flagged: the rule checks only src/.

namespace Outside;

final class Script
{
    public function isMovie(string $kind): bool
    {
        return $kind === 'movie';
    }
}
