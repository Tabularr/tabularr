<?php

declare(strict_types=1);

namespace FeedbackSite\Release;

use FeedbackSite\Host\HostCheck;
use FilesystemIterator;
use PresetSite\Release\PresetTree;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Lists the files the feedback website's tree is copied from, by their path in the tree.
 *
 * The page around every page is tabularr.com's own, by the same files the preset website takes, and
 * `feedback/` holds no copy of any.
 */
final readonly class FeedbackTree
{
    /** The oldest PHP the feedback website runs on, which the upload command holds the host to. */
    public const string PHP_FLOOR = HostCheck::PHP_FLOOR;

    /** The extensions it needs, beside the function `mail`. */
    public const array EXTENSIONS = HostCheck::EXTENSIONS;

    /** The folders of `feedback/` a tree carries. `src/Dev` and `src/Release` stay here. */
    private const array FOLDERS = ['database', 'public', 'src/Form', 'src/Host', 'src/Http', 'src/Inbox', 'src/Limits', 'src/Mail', 'src/Store', 'src/View', 'templates'];

    /** The files beside them. Of `bin`, the scripts the host runs go, and the build and the router stay. */
    private const array FILES = ['autoload.php', 'bin/check-host.php', 'bin/hourly.php', 'bin/nightly.php', 'src/FeedbackApp.php', 'src/Shell.php'];

    public function __construct(
        private string $repository,
    ) {}

    /**
     * @return array<string, string> Each source file, by its path in the tree.
     */
    public function files(): array
    {
        $files = array_filter(
            (new PresetTree($this->repository))->files(),
            fn(string $source): bool => !str_starts_with($source, $this->repository . '/presets/'),
        );
        $root = $this->repository . '/feedback';
        foreach (self::FILES as $path) {
            $files[$path] = $root . '/' . $path;
        }
        foreach (self::FOLDERS as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof SplFileInfo && $file->isFile()) {
                    $path         = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    $files[$path] = $file->getPathname();
                }
            }
        }
        ksort($files);

        return $files;
    }
}
