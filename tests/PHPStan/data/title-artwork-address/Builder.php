<?php

declare(strict_types=1);

namespace App\Fixture\TitleArtwork;

final class Builder
{
    public function build(int $id, string $type): string
    {
        return $id . $type;
    }

    public function suffix(): string
    {
        return '';
    }
}
