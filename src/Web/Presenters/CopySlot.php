<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * A value with its copy button's slot after it, the `copy-slot` component, whose button copies
 * the text given through the `clipboard.copy` action. The detail panel and Metadata Matches draw
 * every copy button through it, so the two cannot drift apart. A value with nothing to copy is
 * drawn without a slot.
 */
final class CopySlot
{
    /**
     * @param string $innerHtml The value's markup, already escaped.
     * @param string $copyText What the button copies.
     * @param string $label The button's name and hover, such as "Copy the title".
     * @param string $slotClass A class of the slot's own, or ''.
     */
    public static function html(string $innerHtml, string $copyText, string $label, string $slotClass = ''): string
    {
        if ($copyText === '') {
            return $innerHtml;
        }

        return '<span class="copy-slot' . ($slotClass === '' ? '' : ' ' . ViewEscape::escape($slotClass)) . '">' . $innerHtml
            . '<button type="button" class="copy-slot__button" data-action="clipboard.copy"'
            . ' data-copy-text="' . ViewEscape::escape($copyText) . '"'
            . ' data-tooltip="' . ViewEscape::escape($label) . '" aria-label="' . ViewEscape::escape($label) . '">'
            . Icon::CopyOutline->html() . '</button></span>';
    }
}
