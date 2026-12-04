<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Nfo\Reading\NfoElement;

/**
 * One value of an NFO block: every tag of one name, or the one of a kind where a tag names its kind, as
 * `uniqueid:tvdb` does. `source` says where Tabularr took it from, and is '' for a value read from a
 * file nothing is recorded of.
 */
final readonly class NfoField
{
    /** @param list<NfoElement> $elements */
    public function __construct(
        public string $name,
        public array $elements,
        public string $source = '',
    ) {}

    public static function text(string $name, string $text, string $source = ''): self
    {
        return new self($name, [NfoXml::element($name, $text)], $source);
    }

    public function withSource(string $source): self
    {
        return new self($this->name, $this->elements, $source);
    }

    /** The field's tags as they stand in a file, which tells whether two fields say the same. */
    public function xml(): string
    {
        return implode('', array_map(static fn(NfoElement $element): string => NfoXml::write($element), $this->elements));
    }

    /** What the field says, for a person to read: a cast member by name and role, and any other as {@see shown()}. */
    public function readable(): string
    {
        return implode("\n", array_map(static function (NfoElement $element): string {
            $name = trim($element->childText('name'));
            $role = trim($element->childText('role'));

            return $name === '' ? NfoXml::shown($element) : $name . ($role === '' ? '' : ' as ' . $role);
        }, $this->elements));
    }

    /** What the field says, with every part of it. */
    public function shown(): string
    {
        return implode("\n", array_map(NfoXml::shown(...), $this->elements));
    }
}
