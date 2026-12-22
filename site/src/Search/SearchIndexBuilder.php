<?php

declare(strict_types=1);

namespace Site\Search;

use Site\Api\ApiReference;
use Site\Changelog\Changelog;
use Site\Content\TaskCatalog;
use Site\Markdown\RenderedPage;
use Site\Menu\Menu;
use Site\Menu\MenuPage;

/**
 * Builds the search index from the rendered pages, the API reference and the changelog.
 *
 * A written page gives one record for its title and the text before its first `##` heading,
 * which on a task's page also matches the task's search terms, words the page need not hold that
 * Run Task's search matches too, such as OCR, though the text a result shows leaves them out,
 * one record for each `##` section, and one for each fold, whose text its section leaves out so
 * a match links to the fold and opens it. An operation gives one record, and so does each shown
 * changelog entry. A record keeps its text without markup and its folded words.
 *
 * @phpstan-import-type RecordArray from SearchIndex
 * @phpstan-import-type FieldArray from ApiReference
 */
final readonly class SearchIndexBuilder
{
    /** A tag that ends a run of text, so the words on either side stay apart. */
    private const string BLOCK_TAG = '~<(?:/?(?:p|li|ol|ul|h[1-6]|t[dhr]|table|pre|div|figure|figcaption|blockquote|details|summary|dt|dd)\b[^>]*|br\b[^>]*)>~i';

    /** A fold as `SiteBlocks` writes it: its anchor, its label and its body. */
    private const string FOLD = '~<details class="docs-fold" id="([^"]*)"><summary>(.*?)</summary>(.*?)</details>~s';

    /**
     * @param \Closure(MenuPage): RenderedPage $render Renders a written page as the site shows it.
     * @param TaskCatalog|null $tasks The tasks whose search terms their pages' records hold.
     * @return list<RecordArray>
     */
    public static function build(Menu $menu, ApiReference $api, Changelog $changelog, \Closure $render, ?TaskCatalog $tasks = null): array
    {
        $records = [];
        foreach (array_keys(Menu::SECTIONS) as $section) {
            foreach ($menu->groups($section) as $group) {
                foreach ($group->pages as $page) {
                    if ($page->method === '') {
                        array_push($records, ...self::pageRecords($page, $group->title, $render($page)->bodyHtml, self::searchTerms($page, $tasks)));
                    }
                }
            }
        }

        foreach ($api->data['groups'] as $group) {
            foreach ($group['operations'] as $operation) {
                $fields = [...$operation['parameters'], ...$operation['body']['fields']];
                $text   = $operation['method'] . ' ' . $operation['path'] . ' '
                    . self::plainText($operation['descriptionHtml'] !== '' ? $operation['descriptionHtml'] : $operation['lede'])
                    . ' ' . implode(' ', array_map(self::fieldText(...), $fields));
                $url = '/api/' . $group['slug'] . '/' . $operation['slug'];

                $records[] = self::record('api', $group['title'], $operation['summary'], $url, $text);
            }
        }

        foreach ($changelog->versions as $version) {
            foreach ($version->entries as $entry) {
                $place     = implode(' / ', array_filter([$version->label, $entry->kind, $entry->category ?? '']));
                $records[] = self::record('changelog', $place, $entry->title, $version->url() . '#' . $entry->anchor, self::plainText($entry->bodyHtml));
            }
        }

        return $records;
    }

    /**
     * Text without markup: tags gone, entities read, and runs of white space made one space.
     */
    public static function plainText(string $html): string
    {
        $text = preg_replace(['~<button\b[^>]*>.*?</button>~is', self::BLOCK_TAG], ['', ' '], $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * The page's own record, then one per `##` section and one per fold, each linked by its id.
     *
     * @return list<RecordArray>
     */
    private static function pageRecords(MenuPage $page, string $groupTitle, string $html, string $terms = ''): array
    {
        $folds = [];
        $html  = preg_replace_callback(
            self::FOLD,
            static function (array $m) use ($page, $groupTitle, &$folds): string {
                $anchor  = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $folds[] = self::record($page->section, $groupTitle . ' / ' . $page->title, self::plainText($m[2]), $page->url() . '#' . $anchor, self::plainText($m[3]));

                return '';
            },
            $html,
        ) ?? $html;

        $parts   = preg_split('~(?=<h2\b)~', $html) ?: [$html];
        $intro   = array_shift($parts);
        $records = [self::record($page->section, $groupTitle, $page->title, $page->url(), $page->description . ' ' . self::plainText($intro), $terms)];

        foreach ($parts as $part) {
            if (preg_match('~^<h2\b[^>]*\bid="([^"]*)"[^>]*>(.*?)</h2>(.*)$~s', $part, $m) !== 1) {
                continue;
            }
            $anchor    = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $records[] = self::record($page->section, $groupTitle . ' / ' . $page->title, self::plainText($m[2]), $page->url() . '#' . $anchor, self::plainText($m[3]));
        }

        return [...$records, ...$folds];
    }

    /** The search terms of the task a page is about, as one text, or empty for any other page. */
    private static function searchTerms(MenuPage $page, ?TaskCatalog $tasks): string
    {
        $terms = $page->task === '' ? null : ($tasks?->task($page->task)['search_terms'] ?? null);

        return is_array($terms) ? implode(' ', array_filter($terms, is_string(...))) : '';
    }

    /**
     * @param FieldArray $field
     */
    private static function fieldText(array $field): string
    {
        return $field['name'] . ' ' . self::plainText($field['descriptionHtml']);
    }

    /**
     * @return RecordArray
     */
    private static function record(string $section, string $place, string $title, string $url, string $text, string $terms = ''): array
    {
        $text = trim($text);

        // The terms are matched but not shown, because a result shows its text as the page's own words.
        return [
            'section'  => $section,
            'place'    => $place,
            'title'    => $title,
            'url'      => $url,
            'text'     => $text,
            'titleKey' => Words::key($title),
            'textKey'  => Words::key(trim($text . ' ' . $terms)),
        ];
    }
}
