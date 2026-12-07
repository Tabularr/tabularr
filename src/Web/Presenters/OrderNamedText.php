<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * A sentence that names an episode order, such as "Plex does not offer TMDB Absolute from Aired",
 * kept as its parts so the view draws each order's name in its own element, at a medium weight,
 * because a name such as "Absolute from Aired" otherwise blends into the words around it.
 *
 * The text and the names stay plain until {@see namedHtml()} escapes each part, so no markup is ever
 * written into a sentence. Casting it to a string gives the words as a person reads them, for a
 * tooltip or a reader that shows plain text.
 */
final readonly class OrderNamedText implements \Stringable
{
    /** @param list<array{string, bool}> $parts Each part's text, and whether it is an order's name. */
    private function __construct(public array $parts) {}

    /** An order's name by itself, to join into a sentence with {@see of()}. */
    public static function name(string $name): self
    {
        return new self([[$name, true]]);
    }

    /**
     * Orders' names as a list, such as "TMDB DVD, TMDB Netflix, and TMDB Production", joined as
     * {@see \App\Core\Utils\ListWords::joined()} joins words.
     *
     * @param list<string> $names
     */
    public static function names(array $names): self
    {
        $pieces = [];
        $count = count($names);
        foreach ($names as $index => $name) {
            if ($index > 0) {
                $pieces[] = $index === $count - 1 ? ($count === 2 ? ' and ' : ', and ') : ', ';
            }
            $pieces[] = self::name($name);
        }

        return self::of(...$pieces);
    }

    /** The pieces joined in their order: a string is plain text, and a piece of this class keeps its names. */
    public static function of(string|self ...$pieces): self
    {
        $parts = [];
        foreach ($pieces as $piece) {
            foreach ($piece instanceof self ? $piece->parts : [[$piece, false]] as $part) {
                if ($part[0] !== '') {
                    $parts[] = $part;
                }
            }
        }

        return new self($parts);
    }

    /** Sentences joined with a space between each two, as one paragraph. */
    public static function joined(string|self ...$sentences): self
    {
        $pieces = [];
        foreach ($sentences as $sentence) {
            if ((string) $sentence === '') {
                continue;
            }
            if ($pieces !== []) {
                $pieces[] = ' ';
            }
            $pieces[] = $sentence;
        }

        return self::of(...$pieces);
    }

    /** The words as a person reads them. */
    public function __toString(): string
    {
        return implode('', array_column($this->parts, 0));
    }

    /** The text escaped, with each order's name inside the `order-name` span. */
    public function namedHtml(): string
    {
        return implode('', array_map(
            static fn(array $part): string => $part[1] ? '<span class="order-name">' . ViewEscape::escape($part[0]) . '</span>' : ViewEscape::escape($part[0]),
            $this->parts,
        ));
    }
}
