<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;

/**
 * The title, the title's icon badge, the help button and the close button of every dialog.
 *
 * Each dialog view draws these through here, so every dialog shows the same title, the same
 * help button and the same close button. The header, footer and status bar around them are plain
 * `modal-*` elements in the view. `app/modal-chrome` is the twin for the dialogs a script
 * builds, and both follow the modal catalog entry in docs/STYLE_GUIDELINES.md.
 */
final readonly class ModalChrome
{
    /**
     * The dialog's title, an `h2.modal-title` with an optional icon before its words.
     *
     * @param Icon|string|null $icon  An icon, a Font Awesome class list such as a task's
     *                                icon, or none.
     * @param string           $id    The id the dialog's `aria-labelledby` names, or none.
     * @param string           $extra Further classes, such as `modal-title--sm` or a hook.
     */
    public static function title(string $text, Icon|string|null $icon = null, string $id = '', string $extra = ''): string
    {
        return self::titleHtml(ViewEscape::escape($text), $icon, $id, $extra);
    }

    /**
     * The same title around markup the caller has escaped, such as a tag chip before the
     * words.
     *
     * @param Icon|string|null $icon  An icon, a Font Awesome class list, or none.
     * @param string           $id    The id the dialog's `aria-labelledby` names, or none.
     * @param string           $extra Further classes, such as `modal-title--sm` or a hook.
     */
    public static function titleHtml(string $html, Icon|string|null $icon = null, string $id = '', string $extra = ''): string
    {
        return '<h2 class="modal-title' . ($extra === '' ? '' : ' ' . ViewEscape::escape($extra)) . '"'
            . ($id === '' ? '' : ' id="' . ViewEscape::escape($id) . '"') . '>'
            . self::icon($icon)
            . $html
            . '</h2>';
    }

    /**
     * The 32px accent badge that leads a title in a header with an icon badge.
     *
     * @param Icon|string $icon An icon, or a Font Awesome class list.
     */
    public static function titleIcon(Icon|string $icon): string
    {
        return '<span class="modal-title-icon" aria-hidden="true">' . self::icon($icon) . '</span>';
    }

    /**
     * The close button, a ghost icon button with the app's close icon.
     *
     * An attribute whose value is `true` is written bare, as `data-title-tag-dialog-close`.
     *
     * @param string                    $label      The accessible name, such as "Close history".
     * @param array<string, string|true> $attributes What closes the dialog, such as
     *                                              `['data-action' => 'ctx.dismiss']`.
     * @param string                    $extra      Further classes a script finds the button by.
     */
    public static function close(string $label = 'Close', array $attributes = [], string $extra = ''): string
    {
        $attributeHtml = '';
        foreach ($attributes as $name => $value) {
            $attributeHtml .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return '<button type="button" class="modal-close' . ($extra === '' ? '' : ' ' . ViewEscape::escape($extra)) . '"'
            . ' aria-label="' . ViewEscape::escape($label) . '"' . $attributeHtml . '>'
            . Icon::Close->html()
            . '</button>';
    }

    /**
     * The help button, left of the close button, for a dialog some shipped page claims.
     *
     * Every dialog draws it, so a page that claims the dialog later needs no change here.
     *
     * @param mixed $topics The `helpTopics` template global, a `HelpTopics` or nothing.
     */
    public static function help(HelpDialog $dialog, mixed $topics): string
    {
        return HelpButton::html($dialog->topic(), $topics);
    }

    private static function icon(Icon|string|null $icon): string
    {
        return match (true) {
            $icon === null, $icon === '' => '',
            $icon instanceof Icon => $icon->html(),
            default => '<i class="' . ViewEscape::escape($icon) . '" aria-hidden="true"></i>',
        };
    }
}
