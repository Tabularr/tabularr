<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** The public poster addresses of one title, each with the provider it came from. */
final readonly class NfoPosters
{
    /**
     * @param array{address: string, source: string}|null $title
     * @param array<int, array{address: string, source: string}> $seasons By season number.
     * @param array<int, array{address: string, source: string}> $entries By media entry id.
     */
    public function __construct(
        public ?array $title = null,
        public array $seasons = [],
        public array $entries = [],
    ) {}
}
