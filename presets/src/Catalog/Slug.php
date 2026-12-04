<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

use Normalizer;

/**
 * A preset's name as its address and its file carry it.
 */
final class Slug
{
    private const int LENGTH = 60;

    /** A name as the app's own Export writes it into a file's name, and `preset` for one without a Latin letter or a digit. */
    public static function of(string $name): string
    {
        $ascii = (string) preg_replace('~\p{M}~u', '', (string) normalizer_normalize($name, Normalizer::FORM_KD));
        $slug  = trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower($ascii)), '-');
        $slug  = rtrim(substr($slug, 0, self::LENGTH), '-');

        return $slug === '' ? 'preset' : $slug;
    }
}
