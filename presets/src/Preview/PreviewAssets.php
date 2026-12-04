<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Core\Utils\StoredColor;
use RuntimeException;

/**
 * Collects what the drawings load: the app's own stylesheets as one file, the fonts and icons
 * they name, and the flags.
 *
 * The stylesheets keep the app's own layer order, so a rule wins in a drawing where it wins in the
 * table. A face whose file does not travel is left out, because it would only be asked for and
 * missed. The build keeps of them only the rules and custom properties a drawing can use, through
 * `UsedRules`, so a preview frame loads about a third of the app's stylesheets.
 */
final readonly class PreviewAssets
{
    /**
     * The app's stylesheets a cell takes a rule from, by layer, relative to `web/assets/`.
     * `PresetPreviewStylesTest` holds the list to the classes the drawings use and to the layers
     * of the app's `layout.php`.
     *
     * @var array<string, list<string>>
     */
    public const array LAYERS = [
        'vendor'     => ['fontawesome/css/all.min.css'],
        'tokens'     => ['css/app/fonts.css', 'css/app/tokens.css', 'css/themes/light.css', 'css/themes/dark.css'],
        'base'       => ['css/app/base.css'],
        'components' => ['css/app/badge.css', 'css/app/chip.css', 'css/app/track-flag.css', 'css/app/data-table.css', 'css/app/table.css', 'css/app/media-grid.css', 'css/app/tag-chip.css', 'css/app/icon-picker.css'],
        'states'     => ['css/app/style-decorations.css', 'css/app/style-shapes.css', 'css/app/row-status.css', 'css/app/interaction-states.css'],
    ];

    /** The app's layers in order, as its `layout.php` declares them. */
    public const string ORDER = '@layer vendor, tokens, base, components, features, states, overrides;';

    /** The faces that travel: the Latin text faces and the solid icons. */
    private const string FACES = '~^(IBMPlexSansVar-(Roman|Italic)-Latin1|IBMPlexMono-Regular-Latin1|fa-solid-900)\.woff2$~';

    /**
     * @param string $app     The folder of the app that draws, which holds `web/assets/`.
     * @param string $presets The repository's `presets/` folder.
     */
    public function __construct(
        private string $app,
        private string $presets,
    ) {}

    /**
     * What a drawing can use: what the given drawings use, and every icon and color of Tabularr's, which
     * a submitted preset can name although no drawing of the build shows it.
     *
     * @param iterable<string> $drawings Drawings as the build drew them.
     * @param list<string>     $icons    The icons a preset can name, such as `fa-star`.
     */
    public static function rulesFor(iterable $drawings, array $icons): UsedRules
    {
        $used = new UsedRules();
        foreach ($drawings as $html) {
            $used->addDrawing($html);
        }
        $used->addClasses($icons);
        $used->addPropertyFamilies([...StoredColor::PALETTE, ...StoredColor::THEME_TOKENS]);

        return $used;
    }

    /**
     * The previews' stylesheet, with every file it names beside it. Given what the drawings use, the
     * stylesheet holds only that.
     *
     * @return array<string, string> Each file's bytes, by its path beside the stylesheet.
     */
    public function files(?UsedRules $used = null): array
    {
        $files = ['frame.css' => $this->read($this->presets . '/preview/frame.css')];
        $css   = self::ORDER . "\n";
        foreach (self::LAYERS as $layer => $sources) {
            foreach ($sources as $source) {
                $text = $this->read($this->app . '/web/assets/' . $source);
                $text = (string) preg_replace_callback('~@font-face\s*\{[^}]*\}~', function (array $face) use ($source, &$files): string {
                    if (preg_match('~url\(["\']?([^"\')?#]+\.woff2)~', $face[0], $url) !== 1 || preg_match(self::FACES, basename($url[1])) !== 1) {
                        return '';
                    }
                    $name = basename($url[1]);
                    $files['fonts/' . $name] = $this->read($this->app . '/web/assets/' . dirname($source) . '/' . $url[1]);

                    return (string) preg_replace('~src:[^;}]*~', 'src: url("fonts/' . $name . '") format("woff2")', $face[0]);
                }, $text);
                // A theme names the app's picture files as tokens, which no cell draws. A picture
                // written into the stylesheet itself, such as a star's shape, stays.
                $text = (string) preg_replace('~(--[\w-]+:\s*)url\((?!["\']?data:)[^)]*\)~', '$1none', $text);
                if (preg_match('~url\(["\']?(?!data:|fonts/)([^)"\']+)~', $text, $other) === 1) {
                    throw new RuntimeException("{$source} loads {$other[1]}, which the previews do not hold.");
                }
                $css .= "@layer {$layer} {\n{$text}\n}\n";
            }
        }
        if ($used !== null) {
            $used->addReader($files['frame.css']);
            $css = $used->keep($css);
        }
        $files['preview.css'] = '/* ' . "Built from Tabularr's stylesheets by presets/bin/build.php." . " */\n" . $css;

        return $files;
    }

    /**
     * Every flag of the app, by its path beside the stylesheet, since a submitted preset can name any.
     *
     * @return array<string, string>
     */
    public function flags(): array
    {
        $flags = [];
        foreach (glob($this->app . '/web/assets/flags/*.svg') ?: [] as $file) {
            $flags['flags/' . basename($file)] = $this->read($file);
        }

        return $flags;
    }

    private function read(string $file): string
    {
        $bytes = is_file($file) ? file_get_contents($file) : false;

        return $bytes === false ? throw new RuntimeException("{$file} is missing.") : $bytes;
    }
}
