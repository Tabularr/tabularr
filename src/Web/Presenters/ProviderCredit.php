<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The credit a metadata provider's terms ask for where its data shows: what came from it, then
 * its name or mark, linked to the provider's site when its terms ask for a direct link. See
 * docs/METADATA_PROVIDERS.md "Provider artwork and credits". A provider's images carry no credit
 * of their own, as no other app that shows them credits each one.
 */
final readonly class ProviderCredit
{
    /**
     * The credit, or '' when no provider is credited.
     *
     * @param string $what A noun phrase naming what came from the provider, such as `Metadata`.
     * @param string $label The provider's name, which the mark's alternative text repeats.
     * @param string $logo The file under `web/assets/img` of the provider's mark, or '' for its name in text.
     * @param string $extra Further classes on the credit, such as a placement hook.
     * @param string $url The provider's page the mark links to, opened in a new tab, or '' for no link.
     */
    public static function html(string $what, string $label, string $logo, string $extra = '', string $url = ''): string
    {
        if ($label === '') {
            return '';
        }
        $mark = $logo === ''
            ? '<span class="provider-credit-name">' . ViewEscape::escape($label) . '</span>'
            : '<img class="provider-credit-logo" src="/assets/img/' . ViewEscape::escape($logo) . '" alt="' . ViewEscape::escape($label) . '">';
        if ($url !== '') {
            $mark = self::anchor($mark, $url, '');
        }

        return '<span class="' . ViewEscape::escape('provider-credit' . ($extra === '' ? '' : ' ' . $extra)) . '">'
            . ViewEscape::escape($what) . ' from ' . $mark . '</span>';
    }

    /** A source's name linked to its page, opened in a new tab, with the app's tooltip where one is given. */
    public static function link(string $name, string $url, string $tooltip = ''): string
    {
        return self::anchor(ViewEscape::escape($name), $url, $tooltip);
    }

    /** The link around markup the caller has already escaped. */
    private static function anchor(string $innerHtml, string $url, string $tooltip): string
    {
        return '<a class="provider-credit-link" href="' . ViewEscape::escape($url) . '" target="_blank" rel="noopener noreferrer"'
            . ($tooltip === '' ? '' : ' data-tooltip="' . ViewEscape::escape($tooltip) . '"') . '>'
            . $innerHtml . '</a>';
    }
}
