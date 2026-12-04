<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Core\Utils\VisibleText;
use App\Nfo\Reading\NfoElement;

/** Writes tags as XML, and shows them as text. */
final class NfoXml
{
    public const string DECLARATION = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    private const string INDENT = '  ';

    /**
     * @param array<string, string> $attributes
     * @param list<NfoElement> $children
     */
    public static function element(string $name, string $text = '', array $attributes = [], array $children = []): NfoElement
    {
        $element = new NfoElement($name, $attributes);
        $element->text = $text;
        $element->children = $children;

        return $element;
    }

    /** The tag and everything in it, one tag a line. */
    public static function write(NfoElement $element, int $depth = 1): string
    {
        $indent = str_repeat(self::INDENT, $depth);
        $attributes = '';
        foreach ($element->attributes as $name => $value) {
            $attributes .= ' ' . $name . '="' . self::escape($value) . '"';
        }
        $open = $indent . '<' . $element->name . $attributes;
        if ($element->children !== []) {
            return $open . ">\n" . implode('', array_map(static fn(NfoElement $child): string => self::write($child, $depth + 1), $element->children))
                . $indent . '</' . $element->name . ">\n";
        }

        return $element->text === '' ? $open . "/>\n" : $open . '>' . self::escape($element->text) . '</' . $element->name . ">\n";
    }

    /** What a tag says, in one line for each part of it. */
    public static function shown(NfoElement $element): string
    {
        if ($element->children === []) {
            return trim($element->text);
        }
        $parts = array_filter(array_map(static fn(NfoElement $child): string => self::shown($child), $element->children), static fn(string $part): bool => $part !== '');

        return implode(' · ', $parts);
    }

    /** Text as XML holds it. What XML forbids is dropped, and bytes that are not UTF-8 are replaced. */
    public static function escape(string $text): string
    {
        $text = preg_replace('/[^\x{9}\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', str_replace(["\r\n", "\r"], "\n", VisibleText::validUtf8($text))) ?? '';

        return str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], $text);
    }
}
