<?php

declare(strict_types=1);

namespace Site\Markdown\Ports;

/**
 * The `##` heading that opens a section or a step, rendered three ways for the markup to choose.
 */
final readonly class SectionHeading
{
    /**
     * @param string $id The heading's anchor, which the contents and a help topic link to.
     * @param string $titleHtml The heading's text as HTML, without its element.
     * @param string $html The whole heading element, as CommonMark renders it.
     */
    public function __construct(
        public string $id,
        public string $titleHtml,
        public string $html,
    ) {}
}
