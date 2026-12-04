<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * Why an option is off: a small muted line under the option, which describes its control to a
 * screen reader while the option is off.
 *
 * An option a script turns on and off is written with its reason either way, and
 * app/option-reason shows the line and ties it to the control as the option changes.
 */
final readonly class OptionReason
{
    private function __construct(
        private string $id,
        private string $text,
        private bool $off,
    ) {}

    /**
     * @param string $text Why the option is off, or '' for an option that is never off.
     * @param bool $off Whether it is off now.
     */
    public static function of(string $text, bool $off): self
    {
        return new self('option-reason-' . bin2hex(random_bytes(4)), trim($text), $off);
    }

    /** The attributes of the option's control. */
    public function controlAttributesHtml(): string
    {
        if ($this->text === '') {
            return '';
        }
        $id = ViewEscape::escape($this->id);

        return ' data-option-reason="' . $id . '"' . ($this->off ? ' aria-describedby="' . $id . '"' : '');
    }

    /** The line, which goes under the option. */
    public function reasonHtml(): string
    {
        return $this->text === '' ? '' : '<small class="field-help field-help--reason" id="' . ViewEscape::escape($this->id) . '"'
            . ($this->off ? '' : ' hidden') . '>' . ViewEscape::escape($this->text) . '</small>';
    }
}
