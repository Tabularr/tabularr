<?php

declare(strict_types=1);

namespace Site\Markdown\Ports;

use Site\Content\UiNameKind;

/**
 * Answers the name, the address and the icon of a reference such as
 * `{setting:library_read_only}`, and what a `*UI Name*` names.
 *
 * `$kind` is `setting`, `task` or `page`, as `AppNames::KINDS` lists them.
 */
interface AppReferences
{
    /**
     * The name the app gives the reference, or null when the app has no such id.
     */
    public function label(string $kind, string $key): ?string;

    /**
     * The address that opens the reference in the app, or null to show the name alone.
     */
    public function href(string $kind, string $key): ?string;

    /**
     * The glyph the app draws for a page or a task, such as `fa-plug`, or null for none.
     */
    public function icon(string $kind, string $key): ?string;

    /**
     * Whether the app draws a `*UI Name*` as a button, as a menu item, or as neither.
     *
     * `$calledAButton` is true when the page writes "button" right after the name, as in
     * "the *Skip* button", which settles a name the app gives a button and something else.
     */
    public function uiNameKind(string $name, bool $calledAButton = false): UiNameKind;

    /**
     * The glyph of a button the app draws as an icon alone, which the name draws inside its
     * outline, or null for any other name.
     */
    public function buttonGlyph(string $name): ?string;
}
