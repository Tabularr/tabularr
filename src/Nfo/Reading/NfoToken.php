<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** One tag or one run of text, as {@see NfoTokenizer} found it. */
final readonly class NfoToken
{
    /**
     * @param string $value the tag's name, or the text
     * @param array<string, string> $attributes the opening tag's attributes
     * @param bool $selfClosing whether the opening tag closes itself
     * @param bool $literal whether the text stood in a CDATA section, so an ampersand is one
     */
    private function __construct(
        public NfoTokenKind $kind,
        public string $value,
        public array $attributes = [],
        public bool $selfClosing = false,
        public bool $literal = false,
    ) {}

    /** @param array<string, string> $attributes */
    public static function open(string $name, array $attributes, bool $selfClosing): self
    {
        return new self(NfoTokenKind::Open, $name, $attributes, $selfClosing);
    }

    public static function close(string $name): self
    {
        return new self(NfoTokenKind::Close, $name);
    }

    public static function text(string $text, bool $literal = false): self
    {
        return new self(NfoTokenKind::Text, $text, literal: $literal);
    }
}
