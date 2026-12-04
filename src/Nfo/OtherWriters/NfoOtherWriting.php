<?php

declare(strict_types=1);

namespace App\Nfo\OtherWriters;

use App\Core\Utils\Cast;

/** Where one connection writes NFO files: in a library of a media server, or for every title a media manager holds. */
final readonly class NfoOtherWriting
{
    /**
     * @param string $library The media server's own name of the library, or '' for a media manager.
     * @param list<string> $folders The library's folders as this machine names them. Empty for a media manager.
     */
    public function __construct(
        public string $library = '',
        public array $folders = [],
    ) {}

    /** @return array{library: string, folders: list<string>} */
    public function toArray(): array
    {
        return ['library' => $this->library, 'folders' => $this->folders];
    }

    /** @return list<self> */
    public static function listFrom(mixed $stored): array
    {
        return array_values(array_map(
            static fn(array $writing): self => new self(Cast::toString($writing['library'] ?? ''), Cast::toNonEmptyStringList($writing['folders'] ?? [])),
            array_filter(is_array($stored) ? $stored : [], is_array(...)),
        ));
    }
}
