<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** What Tabularr recorded of an NFO file it wrote. */
final readonly class NfoWritten
{
    /**
     * @param array<string, array<string, string>>|null $sources The source of each field by block key, null where none were recorded.
     * @param array<string, string> $pins The id each block is known by, by block key.
     * @param string|null $writtenAt When it was written, in the database's form.
     */
    public function __construct(
        public ?array $sources = null,
        public array $pins = [],
        public ?string $writtenAt = null,
    ) {}
}
