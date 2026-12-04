<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/** A stream wrapper whose `empty` folder lists one empty name and whose `filled` folder lists two names. */
final class EmptyVolumeListing
{
    /** @var resource|null */
    public $context;

    /** @var list<string> */
    private array $names = [];

    public function dir_opendir(string $path, int $options): bool
    {
        $this->names = str_ends_with($path, 'empty') ? [''] : ['Show (2001)', 'top.mkv'];

        return true;
    }

    public function dir_readdir(): string|false
    {
        return array_shift($this->names) ?? false;
    }

    public function dir_rewinddir(): bool
    {
        return true;
    }

    public function dir_closedir(): bool
    {
        return true;
    }
}
