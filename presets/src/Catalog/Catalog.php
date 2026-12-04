<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

/**
 * Every preset of the site as the build prepared them, with what drew their previews.
 *
 * @phpstan-import-type PresetArray from Preset
 * @phpstan-type CatalogArray array{version: string, files: int, assets: string, sections: list<string>, presets: list<PresetArray>}
 */
final readonly class Catalog
{
    public const string DATA_FILE = 'data/presets.php';

    public const string PREVIEW_DIR = 'data/previews';

    /** The names of the pictures for links, which a tree can lack. */
    public const string SHARE_FILE = 'data/share.php';

    /** The folder of those pictures, as an address of this host. */
    public const string SHARE_URL = '/assets/share/';

    /** What a drawing of a submitted preset holds in place of the folder of the previews' files, which each release names anew. */
    public const string ASSETS_MARK = '/preview-assets/{assets}';

    /** What a drawing holds in place of its theme. */
    public const string THEME_MARK = 'data-theme="{theme}"';

    /**
     * @param string                $version  The version of Tabularr that drew the previews.
     * @param int                   $files    How many files the previews' library holds.
     * @param string                $assets   The folder of the files the drawings load, as an address of this host.
     * @param list<string>          $sections The documentation sections of tabularr.com that hold a page.
     * @param array<string, Preset> $presets  Each preset by its id, in order of name.
     * @param array<string, true>   $shares   The pictures for links, by name: a preset's id, or a kind.
     */
    private function __construct(
        private string $root,
        public string $version,
        public int $files,
        public string $assets,
        public array $sections,
        public array $presets,
        private array $shares,
    ) {}

    public static function load(string $root): self
    {
        /** @var CatalogArray $data */
        $data = require $root . '/' . self::DATA_FILE;
        /** @var list<string> $shares */
        $shares = is_file($root . '/' . self::SHARE_FILE) ? require $root . '/' . self::SHARE_FILE : [];

        return self::fromArray($root, $data, $shares);
    }

    /**
     * @param CatalogArray $data
     * @param list<string> $shares
     */
    public static function fromArray(string $root, array $data, array $shares = []): self
    {
        $presets = [];
        foreach ($data['presets'] as $preset) {
            $presets[$preset['id']] = Preset::fromArray($preset);
        }

        return new self($root, $data['version'], $data['files'], $data['assets'], $data['sections'], $presets, array_fill_keys($shares, true));
    }

    public function find(string $id): ?Preset
    {
        return $this->presets[$id] ?? null;
    }

    /**
     * The categories Tabularr's own templates of a kind have, which a submitted preset takes one of. A
     * tag set takes the categories of every kind, because its rules can read anything a preset can.
     *
     * @return list<string>
     */
    public function categories(Kind $kind): array
    {
        $names = [];
        foreach ($this->presets as $preset) {
            if ($preset->kind === $kind || $kind === Kind::TagSet) {
                $names[$preset->category] = true;
            }
        }
        $names = array_map(strval(...), array_keys($names));
        sort($names);

        return $names;
    }

    /** The address of the picture a link to a preset shows: its own, or its kind's, or empty. */
    public function sharePicture(Preset $preset): string
    {
        $name = array_find([$preset->id, $preset->kind->value], fn(string $name): bool => isset($this->shares[$name]));

        return $name === null ? '' : self::SHARE_URL . $name . '.jpg';
    }

    /** One drawing of a preset in a theme, or null when there is none. */
    public function drawing(Preset $preset, Drawing $drawing, string $theme): ?string
    {
        $file = $this->root . '/' . self::PREVIEW_DIR . '/' . $drawing->fileName($preset->id);
        $html = is_file($file) ? file_get_contents($file) : false;

        return $html === false ? null : $this->shown($html, $theme);
    }

    /** A drawing as it is shown: in a theme, and with the folder its files are in now. */
    public function shown(string $html, string $theme): string
    {
        return strtr($html, [self::THEME_MARK => 'data-theme="' . ($theme === 'light' ? 'light' : 'dark') . '"', self::ASSETS_MARK => $this->assets]);
    }
}
