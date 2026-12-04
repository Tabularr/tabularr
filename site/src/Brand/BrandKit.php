<?php

declare(strict_types=1);

namespace Site\Brand;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The logo kit the Brand page offers: the files of `brand/logo/kit/`, the guide and one zip.
 *
 * Each file is served under `/assets/brand/` at its path in the kit. The development server
 * reads the kit and the guide from `brand/logo/` and builds the zip on request. A release
 * tree holds copies in `public/assets/brand/`, where `build-release.php` also writes the zip.
 */
final readonly class BrandKit
{
    /** The kit's folder, relative to the repository. */
    public const string KIT_DIR = 'brand/logo/kit';

    /** The brand guidelines, relative to the repository. */
    public const string GUIDE_FILE = 'brand/logo/tabularr-brand-guidelines.pdf';

    /** The folder of a release tree that holds the kit, the guide and the zip. */
    public const string TREE_DIR = 'public/assets/brand';

    /** The URL path every download sits under. */
    public const string URL = '/assets/brand/';

    public const string GUIDE = 'tabularr-brand-guidelines.pdf';

    public const string ZIP = 'tabularr-logo-kit.zip';

    /** The folder the zip unpacks into, as `brand/logo/build.py` names it. */
    public const string ZIP_FOLDER = 'tabularr-logo-kit';

    /** The wordmark font's license, which the kit carries beside the art. */
    public const string FONT_LICENSE = 'RUBIK-OFL.txt';

    /** The kit's folders of art, one per format. Only the app icon comes as an `.ico`. */
    private const array FORMATS = ['svg', 'png', 'ico'];

    /**
     * @param string $kitDir The folder holding `svg/`, `png/`, `ico/` and the font license.
     * @param string|null $zipFile The built zip, or null to build it on request.
     */
    public function __construct(
        private string $kitDir,
        private string $guideFile,
        private ?string $zipFile,
    ) {}

    /**
     * The release tree's copy when the tree holds one, or the repository's kit beside the site.
     */
    public static function forSite(string $siteRoot): self
    {
        $tree = $siteRoot . '/' . self::TREE_DIR;
        if (is_file($tree . '/' . self::ZIP)) {
            return new self($tree, $tree . '/' . self::GUIDE, $tree . '/' . self::ZIP);
        }

        $repository = dirname($siteRoot);

        return new self($repository . '/' . self::KIT_DIR, $repository . '/' . self::GUIDE_FILE, null);
    }

    /**
     * Every file of the kit, with its source, by its path in the kit, such as `svg/mark/tabularr-mark-light.svg`.
     *
     * @return array<string, string>
     */
    public function kitFiles(): array
    {
        $files = [];
        foreach (self::FORMATS as $format) {
            $root = $this->kitDir . '/' . $format;
            if (!is_dir($root)) {
                continue;
            }
            $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($walk as $file) {
                if ($file instanceof SplFileInfo && $file->isFile()) {
                    $files[$format . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $file->getPathname();
                }
            }
        }
        if (is_file($this->kitDir . '/' . self::FONT_LICENSE)) {
            $files[self::FONT_LICENSE] = $this->kitDir . '/' . self::FONT_LICENSE;
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * The files copied as they are: the kit and the guide, by their path under {@see URL}.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        $files = $this->kitFiles();
        if (is_file($this->guideFile)) {
            $files[self::GUIDE] = $this->guideFile;
        }

        return $files;
    }

    /**
     * The source of a path under {@see URL}, or null when the kit holds no such file.
     */
    public function source(string $path): ?string
    {
        return $this->files()[$path] ?? null;
    }

    /**
     * The zip of the kit and the guide, laid out as `brand/logo/build.py` lays it out.
     *
     * @param int $time The Unix time every entry is dated.
     */
    public function zip(int $time): string
    {
        $entries = [];
        foreach ($this->files() as $path => $source) {
            $entries[self::ZIP_FOLDER . '/' . $path] = (string) file_get_contents($source);
        }

        return ZipBuilder::build($entries, $time);
    }

    /**
     * The zip a download sends: the built file in a release tree, or one built now.
     */
    public function zipBytes(): string
    {
        return $this->zipFile !== null ? (string) file_get_contents($this->zipFile) : $this->zip(time());
    }

    /**
     * The zip's size in bytes, which the development server learns by building it.
     */
    public function zipSize(): int
    {
        return $this->zipFile !== null ? (int) filesize($this->zipFile) : strlen($this->zip(time()));
    }
}
