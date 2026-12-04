<?php

declare(strict_types=1);

namespace App\Fixture\ScanFence\Scanner;

final class Fence
{
    /** @param list<string> $paths */
    public static function selected(array $paths): self
    {
        return new self();
    }

    public static function fromSaved(mixed $saved): self
    {
        return new self();
    }

    public static function everyLibrary(): self
    {
        return new self();
    }

    /** @param list<string> $paths */
    public function select(array $paths): Paths
    {
        return new Paths();
    }
}

final class Paths {}
