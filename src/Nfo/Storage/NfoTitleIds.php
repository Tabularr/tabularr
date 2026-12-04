<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

/**
 * The ids a title's NFO file names for it, keyed by `tmdb`, `tvdb`, and `imdb`.
 *
 * An id only an address named is not among them. `$repeated` holds the ones another title's NFO
 * file names too, which are no title's.
 */
final readonly class NfoTitleIds
{
    /**
     * @param array<string, string> $ids
     * @param array<string, string> $repeated
     */
    public function __construct(
        public array $ids,
        public array $repeated,
    ) {}
}
