<?php

declare(strict_types=1);

namespace App\Web\Templating;

use App\Web\Presenters\ViewEscape;

class ViewRenderer
{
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

        // Merge globals first, then per-call data wins via EXTR_SKIP in second extract.
        $merged = array_merge($this->globalData, $data);
        extract($merged, EXTR_SKIP);

        ob_start();
        include $templateFile;
        $content = ob_get_contents();
        ob_end_clean();

        return is_string($content) ? $content : '';
    }
}
