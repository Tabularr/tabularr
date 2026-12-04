<?php

declare(strict_types=1);

namespace Site\Markdown\Ports;

use Site\Content\AppNames;
use Site\View\Shots;
use Site\View\SiteBlocks;
use Site\View\SiteMarkup;

/**
 * The four answers a page's rendering takes from the copy it renders for.
 *
 * The website takes `site()`, and the app's help build takes its own from `tools/`.
 */
final readonly class MarkdownPorts
{
    public function __construct(
        public PageLinks $links,
        public AppReferences $references,
        public ShotFrames $shots,
        public BlockMarkup $markup,
    ) {}

    /**
     * The website's answers.
     *
     * @param string $shotDir The folder holding `dark/` and `light/` screenshots.
     */
    public static function site(string $shotDir, AppNames $names): self
    {
        $site = new SiteMarkup(new Shots($shotDir), $names);

        return new self($site, $site, $site, new SiteBlocks($names));
    }
}
