<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

use PresetSite\Catalog\Facts;
use PresetSite\Catalog\Kind;

/**
 * A preset a person has had checked and drawn, and has not sent.
 */
final readonly class Draft
{
    /**
     * @param string $factsJson What a page says of it in words, as it is kept.
     * @param string $drawnWith The release that drew it.
     */
    public function __construct(
        public Kind $kind,
        public string $name,
        public string $json,
        public string $madeWith,
        public string $factsJson,
        public string $drawnWith,
    ) {}

    public function facts(): Facts
    {
        return Facts::fromJson($this->factsJson);
    }

    /** What the form that sends the draft carries, so that it sends what its page showed and no other. */
    public function mark(): string
    {
        return hash('sha256', $this->json);
    }
}
