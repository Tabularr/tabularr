<?php

declare(strict_types=1);

namespace App\Fixtures\ConnectionNeed;

final class Flagged
{
    public function schedule(): string
    {
        return 'Needs a media manager or media server';
    }

    public function feature(bool $server): string
    {
        return $server ? '' : 'Needs a media server';
    }

    public function interpolated(string $what): string
    {
        return "{$what}: needs an encoder";
    }
}
