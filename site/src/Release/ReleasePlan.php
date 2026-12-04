<?php

declare(strict_types=1);

namespace Site\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Site\Brand\BrandKit;
use Site\Data\SiteData;
use Site\Http\StaticFiles;
use Site\View\Logo;
use Site\View\ProductView;
use SplFileInfo;

/**
 * Lists the files a release tree carries, each with the repository file it is copied from.
 *
 * A tree holds the site's public folder, code, templates and content, the two composer files
 * that install its `vendor/`, and the fonts, logos, favicon, API description and logo kit the
 * development server reads from the repository's other folders. The kit's zip has no source
 * file, so `build-release.php` writes it.
 */
final readonly class ReleasePlan
{
    /** The folders of `site/` a tree carries whole. */
    public const array FOLDERS = ['public', 'src', 'templates', 'content'];

    /** The files of `site/` a tree carries, from which it installs its `vendor/`. */
    public const array FILES = ['composer.json', 'composer.lock'];

    /**
     * @param string $siteRoot The repository's `site/` folder.
     */
    public function __construct(
        private string $siteRoot,
    ) {}

    /**
     * @return array<string, string> Each source file, by its path in the tree.
     */
    public function files(): array
    {
        $repository = dirname($this->siteRoot);
        $files      = [];
        foreach (self::FOLDERS as $folder) {
            foreach ($this->filesIn($folder) as $path) {
                $files[$path] = $this->siteRoot . '/' . $path;
            }
        }
        foreach (self::FILES as $file) {
            $files[$file] = $this->siteRoot . '/' . $file;
        }
        foreach (StaticFiles::FONTS as $font) {
            $files['public/assets/fonts/' . $font] = $repository . '/' . StaticFiles::FONT_DIR . '/' . $font;
        }
        foreach (array_keys(ProductView::LOGOS) as $logo) {
            foreach (ProductView::logoFiles($logo) as $file) {
                $files['public/assets/logos/' . $file] = $repository . '/' . StaticFiles::LOGO_DIR . '/' . $file;
            }
        }
        $files['public' . Logo::FAVICON] = $repository . '/' . StaticFiles::FAVICON_FILE;
        $files['public' . Logo::FAVICON_PNG] = $repository . '/' . StaticFiles::FAVICON_PNG_FILE;
        $files[SiteData::SPEC_FILE] = $repository . '/' . StaticFiles::SPEC_FILE;
        foreach (BrandKit::forSite($this->siteRoot)->files() as $path => $source) {
            $files[BrandKit::TREE_DIR . '/' . $path] = $source;
        }
        ksort($files);

        return $files;
    }

    /**
     * @return list<string> Every file under one folder of `site/`, relative to `site/`.
     */
    private function filesIn(string $folder): array
    {
        $root = $this->siteRoot . '/' . $folder;
        if (!is_dir($root)) {
            return [];
        }

        $paths = [];
        $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $paths[] = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }

        return $paths;
    }
}
