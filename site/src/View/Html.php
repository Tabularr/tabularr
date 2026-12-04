<?php

declare(strict_types=1);

namespace Site\View;

/**
 * The site's one escaping helper. Every template prints text through `Html::e()`.
 */
final class Html
{
    /**
     * Escapes text for an element or a double-quoted attribute. Invalid UTF-8 becomes U+FFFD.
     */
    public static function e(string|int $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
