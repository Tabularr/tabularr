<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use App\Core\Process\DesktopTypeLookup;

/** A desktop that types every file as one fixed type, or as none, and records each path asked. */
final class FixedDesktopTypeLookup implements DesktopTypeLookup
{
    /** @var list<string> */
    private array $asked = [];

    public function __construct(private readonly ?string $type) {}

    public function typeOf(string $path): ?string
    {
        $this->asked[] = $path;

        return $this->type;
    }

    /** @return list<string> */
    public function asked(): array
    {
        return $this->asked;
    }
}
