<?php

declare(strict_types=1);

namespace PresetSite\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Site\Brand\BrandKit;
use Site\Http\StaticFiles;
use Site\View\Logo;
use SplFileInfo;

/**
 * Lists the files the preset website's tree is copied from, by their path in the tree.
 *
 * The page around every page is tabularr.com's own: its template, the classes that fill it, and its
 * stylesheets, scripts, fonts, logo, and favicon are the files of `site/` and the kit, and
 * `presets/` holds no copy of any.
 */
final readonly class PresetTree
{
    /** The folders of `presets/src/` a tree carries. The others draw the previews and build. */
    private const array CODE = ['Accounts', 'Api', 'Catalog', 'Collections', 'Community', 'Database', 'Drawings', 'Backup', 'GitHub', 'Host', 'Http', 'Mail', 'Ratings', 'Releases', 'Reports', 'Reviews', 'Submissions', 'Text', 'View'];

    /** The scripts of `presets/bin/` that run on the host. */
    private const array SCRIPTS = ['check-host.php', 'hourly.php', 'nightly.php', 'weekly.php'];

    /** The shell's classes and the mailbox both websites send through, relative to `site/src/`. */
    private const array SHELL_CODE = [
        'Brand/BrandKit.php', 'Http/Request.php', 'Http/Response.php', 'Mail/Mailbox.php', 'View/Html.php', 'View/LayoutView.php', 'View/Logo.php', 'View/ProductView.php', 'View/ShareCard.php', 'View/SiteUrls.php', 'View/SmallCaps.php', 'View/Templates.php',
    ];

    /** The shell's static files, which must be the same bytes on both hosts. */
    public const array SHELL_ASSETS = ['site.css', 'icons.css', 'icons.woff2', 'theme.js', 'site.js'];

    public function __construct(
        private string $repository,
    ) {}

    /**
     * @return array<string, string> Each source file, by its path in the tree.
     */
    public function files(): array
    {
        $presets = $this->repository . '/presets';
        $site    = $this->repository . '/site';
        $files   = [];
        foreach (['src/PresetApp.php', 'src/AccountPages.php', 'src/CollectionPages.php', 'src/CommunityPages.php', 'src/PageHandler.php', 'src/ReviewPages.php', 'src/SubmitPages.php', ...array_map(static fn(string $script): string => 'bin/' . $script, self::SCRIPTS)] as $file) {
            $files[$file] = $presets . '/' . $file;
        }
        foreach (self::CODE as $folder) {
            $files += $this->folder($presets, 'src/' . $folder);
        }
        $files += $this->folder($presets, 'templates') + $this->folder($presets, 'public') + $this->folder($presets, 'database');
        $files['autoload.php'] = $presets . '/autoload.php';
        foreach (self::SHELL_CODE as $file) {
            $files['site/src/' . $file] = $site . '/src/' . $file;
        }
        $files['site/templates/layout.php'] = $site . '/templates/layout.php';
        foreach (self::SHELL_ASSETS as $file) {
            $files['public/assets/' . $file] = $site . '/public/assets/' . $file;
        }
        foreach (StaticFiles::FONTS as $font) {
            $files['public/assets/fonts/' . $font] = $this->repository . '/' . StaticFiles::FONT_DIR . '/' . $font;
        }
        $files['public' . Logo::FAVICON]     = $this->repository . '/' . StaticFiles::FAVICON_FILE;
        $files['public' . Logo::FAVICON_PNG] = $this->repository . '/' . StaticFiles::FAVICON_PNG_FILE;
        foreach (Logo::LOCKUPS as [$file]) {
            $files['public' . BrandKit::URL . $file] = $this->repository . '/' . BrandKit::KIT_DIR . '/' . $file;
        }
        ksort($files);

        return $files;
    }

    /**
     * @return array<string, string>
     */
    private function folder(string $root, string $folder): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $path         = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $files[$path] = $file->getPathname();
            }
        }

        return $files;
    }
}
