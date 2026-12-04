<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * Discovers available themes from the CSS themes directory.
 *
 * A theme is any .css file inside web/assets/css/themes/. The filename
 * (without extension) becomes the theme key stored in the database; the
 * display label is derived from the key via title-casing with hyphen and
 * underscore word separators.
 *
 * The themes directory ships with three built-in files. light.css is the `:root` fallback
 * and is always applied. dark.css holds the `[data-theme="dark"]` overrides. auto.css holds the
 * `@media (prefers-color-scheme: dark) [data-theme="auto"]` overrides.
 *
 * A theme applies through the data-theme attribute on `<html>` rather than `<body>`, so
 * `:root` and the active `[data-theme]` selector resolve on the same element and a derived
 * token such as `--accent-text` recolors per theme.
 */
final readonly class ThemeDiscovery
{
    private string $themesDir;

    public function __construct()
    {
        // Resolve relative to the project root, three levels above src/Web/Services.
        $this->themesDir = dirname(__DIR__, 3) . '/web/assets/css/themes';
    }

    /**
     * Scan the themes directory and return a map of theme key to display label.
     *
     * @return array<string, string>
     */
    public function discover(): array
    {
        $themes = [];
        $pattern = $this->themesDir . '/*.css';

        $files = glob($pattern);
        if ($files === false) {
            return $themes;
        }

        foreach ($files as $file) {
            $key = pathinfo($file, PATHINFO_FILENAME);
            $themes[$key] = $this->keyToLabel($key);
        }

        // Sort alphabetically by label for consistent UI ordering.
        uasort($themes, static fn(string $a, string $b): int => strcasecmp($a, $b));

        return $themes;
    }

    /**
     * Check whether a given theme key corresponds to an existing theme file.
     */
    public function isValidTheme(string $theme): bool
    {
        return array_key_exists($theme, $this->discover());
    }

    /**
     * Convert a lowercase, hyphenated filename key into a title-case display label.
     *
     * "dark" becomes "Dark", "high-contrast" becomes "High Contrast" and "my_cool_theme"
     * becomes "My Cool Theme"
     */
    private function keyToLabel(string $key): string
    {
        $withSpaces = (string) str_replace(['-', '_'], ' ', $key);
        return ucwords($withSpaces);
    }
}
