<?php

declare(strict_types=1);

namespace FeedbackSite;

use Site\Http\Response;
use Site\View\LayoutView;
use Site\View\SiteUrls;
use Site\View\Templates;

/**
 * The page around every page, which is tabularr.com's own class and template.
 *
 * @phpstan-type ShellData array{sections: list<string>, presets: bool}
 */
final readonly class Shell
{
    /** What the build wrote down of tabularr.com, relative to the tree. */
    public const string DATA_FILE = 'data/shell.php';

    private const string DESCRIPTION = 'Send a problem, an idea, or anything else about Tabularr. It needs no account.';

    private Templates $layout;

    private Templates $templates;

    /**
     * @param string    $shell     The folder that holds tabularr.com's own `layout.php`.
     * @param string    $templates The folder of this website's own templates.
     * @param ShellData $data      The documentation sections that hold a page, and whether the preset website is up.
     */
    public function __construct(
        string $shell,
        string $templates,
        private array $data,
        public SiteUrls $urls,
    ) {
        $this->layout    = new Templates($shell);
        $this->templates = new Templates($templates);
    }

    /**
     * Reads what the build wrote into a tree.
     *
     * @return ShellData
     */
    public static function load(string $tree): array
    {
        /** @var ShellData $data */
        $data = require $tree . '/' . self::DATA_FILE;

        return $data;
    }

    /** A whole page. No cache keeps one, since a form holds the proof of when it was drawn. */
    public function page(int $status, string $title, string $template, object $view): Response
    {
        $html = $this->layout->render('layout', new LayoutView(
            $title,
            self::DESCRIPTION,
            '',
            'feedback',
            $this->templates->render($template, $view),
            $this->data['sections'],
            $this->urls,
            $this->data['presets'],
            ['/assets/feedback.css'],
            ['/assets/feedback.js'],
        ));

        return new Response($status, $html, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
