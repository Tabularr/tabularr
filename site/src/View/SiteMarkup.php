<?php

declare(strict_types=1);

namespace Site\View;

use Site\Content\AppNames;
use Site\Content\UiNameKind;
use Site\Markdown\Ports\AppReferences;
use Site\Markdown\Ports\PageLinks;
use Site\Markdown\Ports\ShotFrames;
use Site\Menu\MenuPage;

/**
 * The website's links, references and shots: every page is a site URL, and a reference
 * names the app without linking into it.
 */
final readonly class SiteMarkup implements PageLinks, AppReferences, ShotFrames
{
    public function __construct(
        private Shots $shots,
        private AppNames $names,
    ) {}

    public function page(MenuPage $page, string $anchor): string
    {
        return $page->url() . ($anchor === '' ? '' : '#' . $anchor);
    }

    public function path(string $path): string
    {
        return $path;
    }

    public function label(string $kind, string $key): ?string
    {
        return $this->names->label($kind, $key);
    }

    public function href(string $kind, string $key): ?string
    {
        return null;
    }

    public function icon(string $kind, string $key): ?string
    {
        return $this->names->icon($kind, $key);
    }

    public function uiNameKind(string $name, bool $calledAButton = false): UiNameKind
    {
        return $this->names->uiNameKind($name, $calledAButton);
    }

    public function buttonGlyph(string $name): ?string
    {
        return $this->names->buttonGlyph($name);
    }

    public function html(string $name, string $alt, string $caption, bool $narrow): string
    {
        $caption = $caption === '' ? '' : '<figcaption>' . Html::e($caption) . '</figcaption>';

        return '<figure' . ($narrow ? ' class="narrow"' : '') . '>' . $this->shots->frameHtml($name, $alt) . $caption . '</figure>';
    }
}
