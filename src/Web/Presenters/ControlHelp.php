<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The help of a control whose text the app assembles, so its length is known only when it is
 * drawn: a hover on the control, or a help icon beside it when a hover cannot hold the text.
 *
 * Exactly one of the two is drawn. Help written in a view is a `data-tooltip` there, because
 * UiOptionLabelsAreNamesTest can read its length.
 */
final readonly class ControlHelp
{
    private function __construct(
        private string $heading,
        private string $text,
        private bool $fits,
    ) {}

    /**
     * @param string $heading The icon's popover title, the name of the control.
     * @param string $text What the control does, or '' for none.
     * @param string ...$alternates The texts a script may swap in, which have to fit as well.
     */
    public static function of(string $heading, string $text, string ...$alternates): self
    {
        $lengths = array_map(mb_strlen(...), [$text, ...array_values($alternates)]);

        return new self($heading, trim($text), max($lengths) <= HelpIcon::MAX_HOVER_LENGTH);
    }

    /** The attribute of the element the pointer rests on, the label that holds the control. */
    public function hoverAttributeHtml(): string
    {
        return $this->fits && $this->text !== '' ? ' data-tooltip="' . ViewEscape::escape($this->text) . '"' : '';
    }

    /** The help icon, where the text is longer than a hover holds. */
    public function helpIconHtml(): string
    {
        return $this->fits ? '' : HelpIcon::popover($this->heading, $this->text);
    }
}
