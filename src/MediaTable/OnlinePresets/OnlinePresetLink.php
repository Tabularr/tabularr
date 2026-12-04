<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

/**
 * A pasted link to one preset's page or one collection's page on presets.tabularr.com.
 *
 * The id is all that is taken of a link, so nothing else a person pastes reaches a request. The page of a
 * preset is `/p/<id>` and of a collection `/c/<id>`, each with or without its name after it.
 */
final class OnlinePresetLink
{
    private const string PATTERN = '~^https://' . OnlinePresetClient::HOST . '/(p|c)/([0-9a-f]{8})(?:/[a-z0-9-]*)?/?(?:[?#][^\s]*)?$~Di';

    private function __construct() {}

    /** The id of the preset a link names, or null for a text that is no preset's link. */
    public static function presetId(string $text): ?string
    {
        return self::id($text, 'p');
    }

    /** The id of the collection a link names, or null for a text that is no collection's link. */
    public static function collectionId(string $text): ?string
    {
        return self::id($text, 'c');
    }

    /** Whether a text is a link to a preset or to a collection. */
    public static function isLink(string $text): bool
    {
        return self::presetId($text) !== null || self::collectionId($text) !== null;
    }

    /** Whether a text was meant as a link to the website, which a file never starts with. */
    public static function looksLikeLink(string $text): bool
    {
        return str_starts_with(strtolower(trim($text)), 'https://' . OnlinePresetClient::HOST . '/');
    }

    private static function id(string $text, string $page): ?string
    {
        if (preg_match(self::PATTERN, trim($text), $match) !== 1 || strtolower($match[1]) !== $page) {
            return null;
        }

        // The id is lowercase on the website, and only the host is taken in any case.
        return OnlinePresetEntry::isId($match[2]) ? $match[2] : null;
    }
}
