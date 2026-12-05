<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MetadataProvider\MetadataProviderGoneMatches;
use App\Web\Config\Icon;

/**
 * An ID that Metadata Matches shows with the name of its site, such as TMDB 120165. Only the site's
 * name is the link, so a person who selects the ID to copy it does not open the site, and the link
 * tells a screen reader and the tooltip which ID's page it opens. An ID whose site has no page for
 * it stays text, the site's name and the ID. Where a column's heading names the site, as in
 * Unlinked Records, the ID stands alone and a small button after it opens the page.
 */
final class SiteIdLink
{
    /** The site's name as a link to the ID's page, then the ID as plain text, or both as text where there is no page. */
    public static function html(string $site, string $id, string $url): string
    {
        $named = ViewEscape::escape($site . ' ' . $id);
        if ($url === '') {
            return $named;
        }

        return '<a class="pm-link" href="' . ViewEscape::escape($url) . '" target="_blank" rel="noreferrer noopener" aria-label="Open ' . $named
            . '" data-tooltip="Opens ' . $named . ' in a new tab">' . ViewEscape::escape($site) . '</a> ' . ViewEscape::escape($id);
    }

    /**
     * {@see self::html()} with the copy slot after it, whose button copies the ID alone, for every
     * ID Metadata Matches lists. The slot keeps the button's room after the ID, so the pointer
     * anywhere from the site's name to the end of that room shows the button, and a slot that
     * stands on a line of its own takes the whole line. An ID whose own provider answered it no
     * longer holds it says so right after the ID, with a hover that says why, and the button
     * follows that. The value stands in a span of its own, because the slot is a flex box, which
     * would drop the spaces between the site's name, the ID, and the mark.
     */
    public static function withCopy(string $site, string $id, string $url, bool $gone = false, bool $wholeLine = false): string
    {
        $value = self::html($site, $id, $url);
        if ($gone) {
            $value .= ' <span class="pm-id-gone" data-tooltip="' . ViewEscape::escape(MetadataProviderGoneMatches::idGoneHover($site)) . '">'
                . ViewEscape::escape(MetadataProviderGoneMatches::ID_GONE) . '</span>';
        }

        return CopySlot::html('<span>' . $value . '</span>', $id, 'Copy the ' . $site . ' ID', 'copy-slot--room' . ($wholeLine ? ' copy-slot--line' : ''));
    }

    /**
     * The site's name alone as a link to the ID's page, for a row that does not show the ID, so a
     * screen reader and the tooltip still name the ID the link opens. A site with no page for the
     * ID gives no link.
     */
    public static function siteOnly(string $site, string $id, string $url): string
    {
        if ($url === '') {
            return '';
        }
        $named = ViewEscape::escape($site . ' ' . $id);

        return '<a class="pm-link" href="' . ViewEscape::escape($url) . '" target="_blank" rel="noreferrer noopener" aria-label="Open ' . $named
            . '" data-tooltip="Opens ' . $named . ' in a new tab">' . ViewEscape::escape($site) . '</a>';
    }

    /**
     * The ID as plain text and, where the site has a page for it, a small button after it that
     * opens the page in a new tab, for a column whose heading names the site, so the ID can be
     * selected and copied and the button still names the site and the ID to a screen reader.
     */
    public static function idThenButton(string $site, string $id, string $url): string
    {
        if ($url === '') {
            return ViewEscape::escape($id);
        }
        $named = ViewEscape::escape($site . ' ' . $id);

        return ViewEscape::escape($id) . ' <a class="btn btn--xs btn--quiet btn--icon pm-links-open" href="' . ViewEscape::escape($url)
            . '" target="_blank" rel="noreferrer noopener" aria-label="Open ' . $named . '" data-tooltip="Opens ' . $named . ' in a new tab">'
            . Icon::OpenOnSite->html('button-icon') . '</a>';
    }
}
