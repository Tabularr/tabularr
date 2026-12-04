<?php

declare(strict_types=1);

namespace Site\Markdown\Node;

use League\CommonMark\Node\Inline\AbstractStringContainer;

/**
 * A reference such as `{setting:library_read_only}`, holding the name the app gives it.
 *
 * The name is its literal, so a heading's id and the page's search text read the name. The
 * address opens a page or a setting in the app, or a task's manual page.
 */
final class AppName extends AbstractStringContainer
{
    /** The data key of the glyph a reference shows, set on its first mention in a section. */
    public const string GLYPH = 'site_glyph';

    public function __construct(
        public readonly string $id,
        string $name,
        public readonly ?string $href = null,
    ) {
        parent::__construct($name);
    }
}
