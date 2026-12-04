<?php

declare(strict_types=1);

namespace Site\View;

/**
 * Renders a plain PHP template from `site/templates/` with one view object as `$view`.
 */
final readonly class Templates
{
    public function __construct(
        private string $templateDir,
    ) {}

    public function render(string $name, object $view): string
    {
        $file = $this->templateDir . '/' . $name . '.php';

        ob_start();
        try {
            (static function (string $__file, object $view): void {
                require $__file;
            })($file, $view);
        } finally {
            $html = ob_get_clean();
        }

        return $html === false ? '' : $html;
    }
}
