<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * An ID as the Links pane shows it beside its copy button. An ID of up to 10 characters shows
 * whole, and a longer one, such as a Jellyfin item's 32 characters, shows its first 10 and an
 * ellipsis, with the whole ID in its tooltip, so the column keeps room for the library names
 * beside it. The copy button beside it copies the whole ID.
 *
 * A cut ID is not selected by a click, because the selection would hold the shortened text
 * rather than the ID, so the copy button is the way to take it.
 */
final class IdNumber
{
    /** The most characters an ID shows before it is cut. */
    public const int SHOWN = 10;

    /** The ID's markup, escaped. */
    public static function html(string $id): string
    {
        if (mb_strlen($id) <= self::SHOWN) {
            return '<span class="media-detail__id-number">' . ViewEscape::escape($id) . '</span>';
        }

        return '<span class="media-detail__id-number media-detail__id-number--cut" data-tooltip="' . ViewEscape::escape($id) . '">'
            . ViewEscape::escape(mb_substr($id, 0, self::SHOWN)) . '…</span>';
    }
}
