<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Site\Markdown\HeadingIds;

/**
 * The record of every heading the website has published in its guides, its manual, and its API pages,
 * in `tools/published-headings.json`.
 *
 * A bookmark, a link on another site, or the help of an older Tabularr can end in any of them, so a
 * page keeps answering each one, as a heading of its own or as an earlier name of one.
 * `php tools/published-headings.php` writes the record and `PublishedHeadingsTest` holds the pages to it.
 */
final class PublishedHeadings
{
    public const string PATH = __DIR__ . '/published-headings.json';

    /** The folders whose pages the record names, under `site/content`. */
    public const array SECTIONS = ['api', 'guides', 'manual'];

    private function __construct() {}

    /** @return array<string, list<string>> the ids of each page's published headings, by its path under `site/content` */
    public static function read(string $path = self::PATH): array
    {
        $json = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        $record = [];
        foreach (is_array($json) ? $json : [] as $page => $ids) {
            $record[(string) $page] = array_values(array_map(strval(...), array_filter((array) $ids, is_string(...))));
        }

        return $record;
    }

    /**
     * Writes one line for each page, so two branches that change different pages merge.
     *
     * @param array<string, list<string>> $record
     */
    public static function write(array $record, string $path = self::PATH): void
    {
        ksort($record);
        $lines = [];
        foreach ($record as $page => $ids) {
            $lines[] = '    ' . json_encode($page, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . ': ' . json_encode($ids, JSON_THROW_ON_ERROR);
        }
        file_put_contents($path, "{\n" . implode(",\n", $lines) . "\n}\n");
    }

    /**
     * The record with the headings of these pages added, and none taken out.
     *
     * @param array<string, list<string>> $record
     * @param array<string, string> $pages the text of each page, by its path under `site/content`
     * @return array<string, list<string>>
     */
    public static function with(array $record, array $pages): array
    {
        foreach ($pages as $page => $markdown) {
            $ids = array_values(array_unique([...$record[$page] ?? [], ...HeadingIds::ofFile($markdown)]));
            if ($ids !== []) {
                $record[$page] = $ids;
            }
        }

        return $record;
    }

    /** @return array<string, string> the text of each page of a content folder, by its path in it */
    public static function pagesOf(string $content): array
    {
        $pages = [];
        foreach (self::SECTIONS as $section) {
            $files = is_dir($content . '/' . $section)
                ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($content . '/' . $section, FilesystemIterator::SKIP_DOTS))
                : [];
            foreach ($files as $file) {
                if ($file instanceof SplFileInfo && $file->getExtension() === 'md') {
                    $pages[substr(str_replace('\\', '/', $file->getPathname()), strlen($content) + 1)] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        ksort($pages);

        return $pages;
    }

    /**
     * Each published heading that its page no longer answers. A page that moved answers for the
     * addresses its `moved_from` header names, and a page that is gone answers nothing.
     *
     * @param array<string, list<string>> $record
     * @param array<string, string> $pages the text of each page, by its path under `site/content`
     * @return list<string>
     */
    public static function problems(array $record, array $pages): array
    {
        $movedTo = [];
        foreach ($pages as $page => $markdown) {
            if (preg_match('/^moved_from:\R((?:[ \t]+- .*\R)+)/m', $markdown, $m) === 1) {
                foreach (preg_split('/\R/', trim($m[1])) ?: [] as $line) {
                    $movedTo[ltrim(trim($line), '- /') . '.md'] = $page;
                }
            }
        }
        $problems = [];
        foreach ($record as $published => $ids) {
            $page = isset($pages[$published]) ? $published : ($movedTo[$published] ?? null);
            foreach ($page === null ? [] : array_diff($ids, HeadingIds::ofFile($pages[$page])) as $id) {
                $problems[] = 'site/content/' . $page . ' no longer answers #' . $id . ', which the website published. Write <!-- earlier name: ' . $id
                    . ' --> on a line of its own right under the heading that has its text now.';
            }
        }

        return $problems;
    }
}
