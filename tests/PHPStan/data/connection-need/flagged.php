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

    public function joined(): string
    {
        return 'Needs a ' . 'media manager';
    }

    public function joinedWithAKnownValue(string $prefix): string
    {
        $role = 'media server';
        return $prefix . 'Needs a ' . $role . '.';
    }

    public function formatted(): string
    {
        return sprintf('Needs a %s', 'subtitle manager');
    }

    public function joinedFromSomethingUnknown(string $role): string
    {
        return 'Needs a ' . $role;
    }
}
