<?php

declare(strict_types=1);

namespace Site\View;

use Site\Brand\BrandFile;
use Site\Brand\BrandKit;

/**
 * What `brand.php` shows: every kit file by part and version, the avatars, the zip, the guide and the colors.
 *
 * A kit file is placed by its name, `tabularr-<part>-<version>[-<w>x<h>].<format>`, and a file
 * that names no known part or version is listed in `$unplaced`, which `SiteBrandTest` holds
 * empty. An avatar is `tabularr-avatar-<version>`, in the versions of `AVATARS` only, and an
 * icon is `tabularr-icon-<version>`, in the versions of `ICONS` only, with a Windows `.ico`.
 */
final readonly class BrandView
{
    /** The kit's parts, in the guide's order, with each one's name and use. */
    public const array PARTS = [
        'horizontal' => ['Horizontal lockup', 'The primary logo. Use it wherever there is room for it.'],
        'stacked'    => ['Stacked lockup', 'For square and tall spaces, such as a splash screen or a sticker.'],
        'mark'       => ['Mark', 'On its own where the name is already present or there is no room for it, such as an app icon or a favicon.'],
        'wordmark'   => ['Wordmark', 'For text-only places, such as a footer or a credit line, where the mark appears nearby.'],
        'horizontal-descriptor' => ['Horizontal lockup with descriptor', 'Says what Tabularr is, where people meet it for the first time, such as a link preview or a README.'],
        'stacked-descriptor'    => ['Stacked lockup with descriptor', 'For square places where people meet Tabularr for the first time, such as an installer or a splash screen.'],
        'wide-descriptor'       => ['Wide lockup with descriptor', 'For wide places, such as a banner or a page header.'],
    ];

    /** The kit's versions, in the guide's order, with each one's name and the ground it is made for. */
    public const array VERSIONS = [
        'light' => ['Light', 'White and light grounds. The default.'],
        'dark'  => ['Dark', 'Black, slate, and other dark grounds, such as Tabularr\'s top bar.'],
        'black' => ['Black', 'One color, for print, engraving, and stamps. The gold cell is hollow.'],
        'white' => ['White', 'One color, reversed out of any dark ground. The gold cell is hollow.'],
    ];

    /** The avatar's versions, each the mark on a square of its ground, with each one's name and use. */
    public const array AVATARS = [
        'light' => ['Light', 'On white, for light profiles and pages.'],
        'dark'  => ['Dark', 'On black, for dark profiles and pages.'],
        'slate' => ['Slate', 'On the slate of Tabularr\'s app icon. Its middle row turns paper, since teal is too faint on slate.'],
    ];

    /** The app icon's versions: the icon itself and the tray's states, with each one's name and use. */
    public const array ICONS = [
        'app'      => ['App', 'Tabularr\'s app icon, on light and dark grounds alike. Each PNG under 48 px is fitted to whole pixels, so take the size you need.'],
        'starting' => ['Starting', 'The first frame of the tray while the server starts. A teal cell circles paper tiles.'],
        'stopping' => ['Stopping', 'The first frame of the tray while the server stops. A red cell circles paper tiles.'],
        'stopped'  => ['Stopped', 'The tray while the server is not running. The middle row turns gray.'],
    ];

    /** The brand colors from the guide: name, hex, RGB, OKLCH and use. An empty OKLCH is not given. */
    public const array COLORS = [
        'slate' => ['Slate', '#39424C', '57 66 76', 'oklch(0.375 0.021 251)', 'The ink of the tiles and the wordmark on light grounds.'],
        'teal'  => ['Teal', '#1C998D', '28 153 141', 'oklch(0.616 0.103 185)', 'The selected row, and Tabularr\'s accent color.'],
        'gold'  => ['Gold', '#F8C143', '248 193 67', 'oklch(0.84 0.15 84)', 'The selected cell, and Tabularr\'s second accent.'],
        'paper' => ['Paper', '#F2F2F2', '242 242 242', '', 'The light ink, a touch under white so it never glares.'],
    ];

    /** @var array<string, array<string, list<BrandFile>>> Each part's versions, in the guide's order. */
    public array $parts;

    /** @var array<string, list<BrandFile>> Each avatar version's SVG and PNGs, in `AVATARS` order. */
    public array $avatars;

    /** @var array<string, list<BrandFile>> Each icon version's SVG, PNGs and `.ico`, in `ICONS` order. */
    public array $icons;

    /** @var list<string> The kit files whose names place them in no part or version. */
    public array $unplaced;

    public BrandFile $zip;

    public BrandFile $guide;

    /** The wordmark font's license, which the kit carries. */
    public string $licenseUrl;

    public function __construct(BrandKit $kit)
    {
        $parts = [];
        foreach (array_keys(self::PARTS) as $part) {
            foreach (array_keys(self::VERSIONS) as $version) {
                $parts[$part][$version] = [];
            }
        }

        $avatars  = array_fill_keys(array_keys(self::AVATARS), []);
        $icons    = array_fill_keys(array_keys(self::ICONS), []);
        $unplaced = [];
        foreach ($kit->kitFiles() as $path => $source) {
            if ($path === BrandKit::FONT_LICENSE) {
                continue;
            }
            $name  = '~^(?<format>svg|png|ico)/(?<part>[a-z]+(?:-[a-z]+)*)/tabularr-(?P=part)-(?<version>[a-z]+)(?:-(?<width>\d+)x(?<height>\d+))?\.(?P=format)$~';
            $match = preg_match($name, $path, $m, PREG_UNMATCHED_AS_NULL) === 1;
            $part    = $m['part'] ?? '';
            $version = $m['version'] ?? '';
            $avatar  = $part === 'avatar' && isset($avatars[$version]);
            $icon    = $part === 'icon' && isset($icons[$version]);
            $placed  = $avatar || $icon || (($m['format'] ?? null) !== 'ico' && isset($parts[$part][$version]));
            if (!$match || !$placed || ($m['format'] === 'ico' && !$icon) || ($m['format'] === 'png') !== ($m['width'] !== null)) {
                $unplaced[] = $path;

                continue;
            }

            $label = match ($m['format']) {
                'svg'   => 'SVG',
                'ico'   => 'ICO',
                default => sprintf('PNG %s × %s', $m['width'], $m['height']),
            };
            $file  = new BrandFile($label, BrandKit::URL . $path, (int) filesize($source), (int) $m['width']);
            if ($avatar) {
                $avatars[$version][] = $file;
            } elseif ($icon) {
                $icons[$version][] = $file;
            } else {
                $parts[$part][$version][] = $file;
            }
        }

        foreach ($parts as $part => $versions) {
            $parts[$part] = self::byWidth($versions);
        }

        $this->parts    = $parts;
        $this->avatars  = self::byWidth($avatars);
        $this->icons    = self::iconOrder($icons);
        $this->unplaced = $unplaced;
        $this->zip      = new BrandFile('Logo kit', BrandKit::URL . BrandKit::ZIP, $kit->zipSize());
        $guide          = $kit->files()[BrandKit::GUIDE] ?? null;
        $this->guide    = new BrandFile('Brand guidelines', BrandKit::URL . BrandKit::GUIDE, $guide === null ? 0 : (int) filesize($guide));
        $this->licenseUrl = BrandKit::URL . BrandKit::FONT_LICENSE;
    }

    /**
     * The SVG a version's card previews, or an empty string when the kit has none.
     *
     * @param list<BrandFile> $files
     */
    public static function preview(array $files): string
    {
        return ($files[0] ?? null)?->width === 0 ? $files[0]->url : '';
    }

    /**
     * The picture an icon version's card shows: its SVG, or else its largest PNG.
     *
     * @param list<BrandFile> $files
     */
    public static function iconPreview(array $files): string
    {
        $preview = '';
        foreach ($files as $file) {
            if ($file->label === 'SVG') {
                return $file->url;
            }
            if ($file->width > 0) {
                $preview = $file->url;
            }
        }

        return $preview;
    }

    /**
     * Each icon version's files with the SVG first, the PNGs by width and the `.ico` last.
     *
     * @param array<string, list<BrandFile>> $versions
     * @return array<string, list<BrandFile>>
     */
    private static function iconOrder(array $versions): array
    {
        foreach ($versions as $version => $files) {
            usort($files, static fn(BrandFile $a, BrandFile $b): int => [$a->label === 'ICO', $a->width] <=> [$b->label === 'ICO', $b->width]);
            $versions[$version] = $files;
        }

        return $versions;
    }

    /**
     * Each version's files sorted by width, so the SVG comes first.
     *
     * @param array<string, list<BrandFile>> $versions
     * @return array<string, list<BrandFile>>
     */
    private static function byWidth(array $versions): array
    {
        foreach ($versions as $version => $files) {
            usort($files, static fn(BrandFile $a, BrandFile $b): int => $a->width <=> $b->width);
            $versions[$version] = $files;
        }

        return $versions;
    }
}
