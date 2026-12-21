<?php

declare(strict_types=1);

namespace App\Web\Templating;

use App\Web\Presenters\ViewEscape;

class ViewRenderer
{
    /** How much of a page is gathered at a time. */
    private const int PIECE_BYTES = 65536;

    private readonly string $viewsPath;
    /** @var array<string, mixed> Variables injected into every template. Per-call $data wins on conflict. */
    private array $globalData = [];

    public function __construct(string $viewsPath)
    {
        $this->viewsPath = rtrim($viewsPath, '/\\');
    }

    /**
     * Sets a variable available in every rendered template. A per-call $data value takes
     * precedence, through EXTR_SKIP.
     */
    public function setGlobal(string $key, mixed $value): void
    {
        $this->globalData[$key] = $value;
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $templateFile = $this->viewsPath . '/' . ltrim($template, '/');
        if (!is_file($templateFile)) {
            return '<p>Template not found: ' . ViewEscape::escape($template) . '</p>';
        }

        // The page is gathered piece by piece, because a buffer read at its end is in memory twice,
        // and the comparison of a long subtitle is tens of megabytes.
        $page = '';
        ob_start(static function (string $written) use (&$page): string {
            $page .= $written;

            return '';
        }, self::PIECE_BYTES);
        $this->write($template, $data, $templateFile);
        ob_end_flush();

        return $page;
    }

    /**
     * Runs the template in a scope of its own, so no variable of it touches the page being gathered.
     *
     * @param array<string, mixed> $data
     */
    private function write(string $template, array $data, string $templateFile): void
    {
        // Merge globals first, then per-call data wins via EXTR_SKIP in second extract.
        $merged = array_merge($this->globalData, $data);
        extract($merged, EXTR_SKIP);

        include $templateFile;
    }
}
