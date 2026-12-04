<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** One tag of a block with what stands in it, filled while {@see NfoParser} reads. */
final class NfoElement
{
    public string $text = '';

    /** @var list<self> */
    public array $children = [];

    /** @param array<string, string> $attributes */
    public function __construct(
        public readonly string $name,
        public readonly array $attributes,
    ) {}

    /** The text of the first child of the name, or an empty string without one. */
    public function childText(string $name): string
    {
        foreach ($this->children as $child) {
            if ($child->name === $name) {
                return $child->text;
            }
        }

        return '';
    }
}
