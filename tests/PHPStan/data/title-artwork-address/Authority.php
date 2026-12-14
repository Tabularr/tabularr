<?php

declare(strict_types=1);

namespace App\Fixture\TitleArtwork;

final class Authority
{
    public function __construct(private readonly Builder $urls) {}

    public function poster(int $id): string
    {
        return $id < 1 ? '' : '/media/' . $id . '/artwork?type=poster' . $this->urls->suffix();
    }
}
