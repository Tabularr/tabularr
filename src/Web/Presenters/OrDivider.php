<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The line with OR in its middle that stands between two ways of doing one thing, where either
 * one is enough.
 *
 * The connection dialog and the found apps of Setup's Connections step draw it between a
 * media server's sign-in and its API key, so a person sees at once that either one connects.
 * It draws the divider the condition builder draws between its groups of rules, which
 * `shared-builder.css` owns, so the two places share one look.
 */
final readonly class OrDivider
{
    /**
     * The divider. An attribute whose value is `true` is written bare.
     *
     * @param array<string, string|true> $attributes The divider's own attributes, such as an id or `hidden`.
     */
    public static function html(array $attributes = []): string
    {
        $html = '<div class="shared-builder-divider shared-builder-divider--between"';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html . '><span>OR</span></div>';
    }
}
