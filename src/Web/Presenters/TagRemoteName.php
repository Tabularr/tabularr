<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * A connection's own name for a tag, such as a Sonarr tag or a Plex label, as the lists of the
 * Title Tags page show it: a code token on one line.
 *
 * A connection names its tags as it likes, so a name can be hundreds of characters long, and the
 * lists keep it in a column as wide as its content. The token's wrapper, `.ttag-remote-name` in
 * settings-title-tags-page.css, holds it to a width, and the token ends in an ellipsis, so a long name
 * leaves room for the rest of its row, and its whole text is its value title, which the browser
 * shows on hover. The name keeps its own direction inside the token, so a right-to-left name or one
 * that ends in digits reads whole.
 */
final class TagRemoteName
{
    public static function html(string $name): string
    {
        return '<span class="ttag-remote-name"' . ValueTitle::attribute($name) . '><code class="code-token code-token--clip">'
            . ViewEscape::name($name) . '</code></span>';
    }
}
