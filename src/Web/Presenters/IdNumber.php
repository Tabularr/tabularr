<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * An ID as the Links pane shows it beside its copy button, and as the detail band's TVDB and IMDb
 * chips show it. An ID of up to 10 characters shows whole, and a longer one, such as a Jellyfin
 * item's 32 characters, shows its first 10 and an ellipsis, with the whole ID in its tooltip, so
 * the column keeps room for the library names beside it and a chip leaves room for the title. The
 * copy button beside it copies the whole ID.
 *
 * A cut ID is not selected by a click, because the selection would hold the shortened text
 * rather than the ID, so the copy button is the way to take it.
 */
final class IdNumber
{
    /** The most characters an ID shows before it is cut. */
    public const int SHOWN = 10;

    /**
     * The ID's markup, escaped. `$bandPart` names the part of the detail band the number is, such
     * as `id-numbers`, which the band's options hide, or is '' outside the band.
     */
    public static function html(string $id, string $bandPart = ''): string
    {
        $part = $bandPart === '' ? '' : ' data-band-part="' . ViewEscape::escape($bandPart) . '"';
        if (mb_strlen($id) <= self::SHOWN) {
            return '<span class="media-detail__id-number"' . $part . '>' . ViewEscape::escape($id) . '</span>';
        }

        return '<span class="media-detail__id-number media-detail__id-number--cut"' . $part . ' data-tooltip="' . ViewEscape::escape($id) . '">'
            . ViewEscape::escape(mb_substr($id, 0, self::SHOWN)) . '…</span>';
    }
}
