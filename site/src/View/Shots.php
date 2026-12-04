<?php

declare(strict_types=1);

namespace Site\View;

/**
 * Renders a screenshot in the dark theme's file, or a neutral frame holding its alt text while
 * the file is not taken yet. `site.js` swaps the file for the reader's theme.
 */
final readonly class Shots
{
    /**
     * @param string $shotDir The folder holding `dark/` and `light/` screenshots.
     */
    public function __construct(
        private string $shotDir,
    ) {}

    /**
     * A shot in a frame. `$class` adds classes to the frame, such as `zoom`.
     */
    public function frameHtml(string $name, string $alt, string $class = ''): string
    {
        $classes = 'frame' . ($class === '' ? '' : ' ' . Html::e($class));

        return $this->exists($name)
            ? '<div class="' . $classes . '">' . $this->image($name, $alt) . '</div>'
            : '<div class="' . $classes . ' shot-missing"><span>' . Html::e($alt) . '</span></div>';
    }

    /**
     * A shot with no frame, for a place that draws its own, such as the desktop window.
     */
    public function imageHtml(string $name, string $alt): string
    {
        return $this->exists($name)
            ? $this->image($name, $alt)
            : '<div class="shot-missing"><span>' . Html::e($alt) . '</span></div>';
    }

    /** The image with its size, so the text under it keeps its place while the file loads. */
    private function image(string $name, string $alt): string
    {
        return '<img data-shot src="/shots/dark/' . Html::e($name) . '.jpg" alt="' . Html::e($alt) . '"'
            . self::sizeAttributes($this->shotDir . '/dark/' . $name . '.jpg') . '>';
    }

    /** The `width` and `height` attributes of a shot's JPEG file, or nothing for any other file. */
    public static function sizeAttributes(string $file): string
    {
        $size = is_file($file) && file_get_contents($file, length: 2) === "\xFF\xD8" ? getimagesize($file) : false;

        return $size === false ? '' : ' width="' . $size[0] . '" height="' . $size[1] . '"';
    }

    private function exists(string $name): bool
    {
        return is_file($this->shotDir . '/dark/' . $name . '.jpg');
    }
}
