<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

/**
 * The fonts the cover's Font option suggests, and the face the Edit Subtitles preview draws
 * each name with.
 *
 * A player looks the script's font up among its own fonts, so each suggestion says where the
 * font exists. The preview draws a suggestion with the face bundled under
 * `web/assets/fonts/subtitles/`, and Arial with Liberation Sans, whose letters have Arial's
 * widths. `app/subtitle-fonts.js` maps the same names to the face files, and
 * `CoverFontsTest` holds the two equal.
 */
final class CoverFonts
{
    /** The face the preview falls back to, for a font the app does not bundle. */
    public const string FALLBACK = 'Liberation Sans';

    /** @var list<array{value: string, label: string, description: string}> */
    public const array SUGGESTIONS = [
        ['value' => 'Arial', 'label' => 'Arial', 'description' => 'Windows and Mac have it, and Linux uses Liberation Sans for it.'],
        ['value' => 'Liberation Sans', 'label' => 'Liberation Sans', 'description' => 'Most Linux systems have it, with the widths of Arial.'],
        ['value' => 'Noto Sans', 'label' => 'Noto Sans', 'description' => 'Plex Media Server ships it for the subtitles it burns into a video.'],
        ['value' => 'DejaVu Sans', 'label' => 'DejaVu Sans', 'description' => 'Most Linux systems have it, and draw a missing font with it.'],
        ['value' => 'Roboto', 'label' => 'Roboto', 'description' => 'Android, Android TV, and Google TV draw their text with it.'],
    ];

    /** Each bundled family, by lowercase name, with the names the preview draws with it. */
    private const array PREVIEW_FACES = [
        'arial' => 'Liberation Sans',
        'liberation sans' => 'Liberation Sans',
        'noto sans' => 'Noto Sans',
        'dejavu sans' => 'DejaVu Sans',
        'roboto' => 'Roboto',
    ];

    /** The family the preview draws a font name with, or an empty string for a font it lacks. */
    public static function previewFamily(string $font): string
    {
        return self::PREVIEW_FACES[strtolower(trim($font))] ?? '';
    }

    /** @return list<string> Every lowercase name the preview draws with a bundled face. */
    public static function previewNames(): array
    {
        return array_keys(self::PREVIEW_FACES);
    }
}
