<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The "what happens if you leave this blank" hint for a settings field, rendered as
 * placeholder-styled text laid over the field instead of as a real placeholder.
 *
 * Carried in a real placeholder, a blank-state default reads as text the user typed,
 * because a placeholder occupies the same position, in the same font, as the value.
 *
 * The hint is therefore the resolved value on its own, in placeholder type, where a
 * placeholder would sit, because that is what it stands in for.
 *
 * It hides on `:focus`, so it never collides with the caret, and it is guidance for a field
 * the user is not editing.
 *
 * It also disappears the moment the field holds a value, because a default is news only
 * while the field is empty. `placeholder=" "` is what does that, and it matters:
 * `:placeholder-shown`, the only widely supported selector for an empty input, matches only
 * while a non-empty placeholder attribute is displayed. The space renders as nothing behind
 * the hint, and dropping it leaves the hint permanently visible.
 *
 * The hint is a description rather than a value:
 *
 * - It is a `<span>`, so it is not a form control and submits nothing.
 * - The input points at it with `aria-describedby`, so a screen reader announces it after
 *   the field's own name rather than as its content, and stops announcing it once the hint
 *   is hidden, which is when it has stopped being true.
 * - It is `pointer-events: none`, so the whole field stays clickable, which is why the full
 *   untruncated value rides on the wrapper's `title` rather than the hint's.
 *
 * @see \App\Web\Views\pages\settings for the call sites
 */
final readonly class SettingsDefaultHint
{
    /**
     * The space is required rather than a formatting accident. See the class docblock.
     */
    private const string EMPTY_FIELD_PLACEHOLDER = ' ';

    private function __construct(
        /**
         * Extra attributes for the `<input>`: the placeholder and the description link.
         *
         * It is named `Html` because it is markup rather than a value. It arrives at a view
         * ready to drop inside the tag and is not escaped again, because everything
         * variable in it went through `ViewEscape::escape()` on the way in.
         */
        public string $inputAttributesHtml,
        /**
         * Extra attributes for the `.control-affix` wrapper, carrying the untruncated
         * value.
         *
         * Markup, on the same terms as the field attributes above.
         */
        public string $wrapperAttributesHtml,
        /** The hint itself, or `''` when there is no default worth showing. */
        public string $hintHtml,
    ) {}

    /**
     * Build the hint for one field.
     *
     * @param string $fieldName   The input's `name`, used only to derive the hint's id.
     * @param string $defaultValue What the field resolves to when left blank. Blank here
     *                             means there is nothing to hint at, and the field falls
     *                             back to `$fallbackPlaceholder`.
     * @param string $fallbackPlaceholder Ordinary placeholder text for the no-default case.
     * @param bool $environmentDerived Whether the hinted value resolves against this
     *        install's own filesystem, meaning a directory default under the data root.
     *        That is a different string on every install, and on two worktrees of this
     *        repository, so it cannot be photographed. The visual suite marks it
     *        `[data-visual-nondeterministic]`, so a baseline is not a picture of one
     *        machine's filesystem layout. The hint is `position: absolute` inside the
     *        field, so hiding it moves nothing. A hint for a fixed default such as "500" or
     *        "ffmpeg" is left alone.
     */
    public static function of(
        string $fieldName,
        string $defaultValue,
        string $fallbackPlaceholder = '',
        bool $environmentDerived = false,
    ): self {
        $value = trim($defaultValue);

        if ($value === '') {
            return new self(self::placeholderAttribute($fallbackPlaceholder), '', '');
        }

        $id = self::hintId($fieldName);

        return new self(
            self::placeholderAttribute(self::EMPTY_FIELD_PLACEHOLDER)
            . ' aria-describedby="' . ViewEscape::escape($id) . '"',
            ' title="' . ViewEscape::escape($value) . '"',
            '<span class="control-affix-hint" id="' . ViewEscape::escape($id) . '"'
            . ($environmentDerived ? ' data-visual-nondeterministic' : '') . '>'
            . '<span class="control-affix-hint-value">' . ViewEscape::escape($value) . '</span>'
            . '</span>',
        );
    }

    /**
     * A DOM id derived from the field name, so two hints on one page never collide.
     *
     * Settings keys are dotted (`ui.library_stats_ttl_minutes`), which is legal in an id
     * but awkward to select on; folding every non-alphanumeric run to a dash keeps the id
     * readable and unambiguous.
     */
    private static function hintId(string $fieldName): string
    {
        $slug = preg_replace('/[^A-Za-z0-9]+/', '-', $fieldName);

        return 'default-hint-' . strtolower(trim(is_string($slug) ? $slug : $fieldName, '-'));
    }

    private static function placeholderAttribute(string $placeholder): string
    {
        if ($placeholder === '') {
            return '';
        }

        return ' placeholder="' . ViewEscape::escape($placeholder) . '"';
    }
}
