<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * A file Tabularr is about to write, as {@see OutputRoom} names it in a refusal and sizes it by its
 * kind, such as "the copy of Movie.srt that Tabularr keeps in the trash", a subtitle. The static
 * methods of {@see OutputRoom} make one for each file a task writes.
 */
final readonly class WrittenFile
{
    public function __construct(
        public string $what,
        public OutputKind $kind,
    ) {}
}
