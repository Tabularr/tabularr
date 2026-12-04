<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Utils\UnicodeLower;

/**
 * The name a tag here takes when a link creates it in Sonarr, Radarr or Lidarr, as
 * TITLE_TAG_SYNC.md "Connection settings" states: lowercase words joined by dashes, such as
 * `keep-forever`.
 *
 * Sonarr lowercases a label it stores but keeps its spaces and apostrophes, so the app applies
 * the dashes itself. An apostrophe joins its word rather than splitting it, so "Don't Encode"
 * becomes `dont-encode`.
 */
final class ServarrTagName
{
    /** The dashed form of a label, or an empty string when the label has no letter or digit. */
    public static function fromLabel(string $label): string
    {
        $lower = UnicodeLower::lower(trim($label));
        $joined = preg_replace("/['\u{2019}]/u", '', $lower) ?? $lower;
        $dashed = preg_replace('/[^\p{L}\p{N}]+/u', '-', $joined) ?? $joined;

        return trim($dashed, '-');
    }
}
