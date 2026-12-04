<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsStoreReader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\SettingsSearchEntry;
use App\Web\Presenters\SettingsValueSummary;
use App\Web\Services\SettingsSearchIndex;
use App\Web\Services\SettingsSearchScope;
use App\Web\Services\SettingsValueLabels;
use App\Web\Templating\ViewRenderer;

/**
 * The global settings search: the results the settings header's popover swaps in.
 *
 * It answers with the result list alone, because the popover around it is rendered with the
 * page and HTMX replaces only what changed. The endpoint reads and never writes, so it
 * takes a GET with no CSRF token, and `AuthGuard` covers it like every other settings
 * route.
 *
 * Values are read here rather than in the index, because the index is built once per
 * process from the view sources while a value changes whenever somebody saves. Only the
 * matched keys are read, so a query costs one store read of at most
 * {@see \App\Config\SettingsRegistry::SETTINGS_SEARCH_RESULT_LIMIT} keys rather than of the whole
 * catalog.
 *
 * The index holds every row a page can draw, so {@see SettingsSearchScope} leaves out the ones
 * this install does not draw.
 */
final class SettingsSearchController
{
    public function __construct(
        private readonly SettingsSearchIndex $index,
        private readonly SettingsStoreReader $settingsStoreReader,
        private readonly SettingsValueLabels $valueLabels,
        private readonly ViewRenderer $viewRenderer,
        private readonly SettingsSearchScope $scope,
    ) {}

    public function search(Request $request): Response
    {
        $query = $request->getStringQuery('q');
        $entries = $this->index->search($query, drawn: $this->scope->draws(...));

        return Response::html($this->viewRenderer->render('partials/settings/search-results.php', [
            'query' => $query,
            'groups' => self::groupByPage($entries),
            'summaries' => $this->summaries($entries),
        ]));
    }

    /**
     * The value summary of every matched key that stores a value, keyed by key. A section, an
     * action, and a shortcut store none, so they have no summary.
     *
     * @param list<SettingsSearchEntry> $entries
     * @return array<string, string>
     */
    private function summaries(array $entries): array
    {
        $stored = array_values(array_filter($entries, static fn(SettingsSearchEntry $entry): bool => $entry->isStored()));
        $keys = array_map(static fn(SettingsSearchEntry $entry): string => $entry->key, $stored);
        $values = $keys === [] ? [] : $this->settingsStoreReader->loadForPage($keys);

        $summaries = [];
        foreach ($stored as $entry) {
            $summaries[$entry->key] = SettingsValueSummary::of(
                $entry->key,
                $values[$entry->key] ?? '',
                $entry->unit,
                $this->valueLabels->of($entry->key) + $entry->options,
            );
        }

        return $summaries;
    }

    /**
     * The hits grouped under the page they live on, in the order the search ranked them.
     *
     * A page keeps the position of its best hit, so the group a reader is most likely to
     * want stays at the top while its rows stay together.
     *
     * @param list<SettingsSearchEntry> $entries
     * @return list<array{page: string, title: string, icon: string, url: string, entries: list<SettingsSearchEntry>}>
     */
    private static function groupByPage(array $entries): array
    {
        $groups = [];
        foreach ($entries as $entry) {
            if (!isset($groups[$entry->page])) {
                $groups[$entry->page] = [
                    'page' => $entry->page,
                    'title' => $entry->pageTitle,
                    'icon' => $entry->pageIcon,
                    'url' => $entry->pageUrl(),
                    'entries' => [],
                ];
            }
            $groups[$entry->page]['entries'][] = $entry;
        }

        return array_values($groups);
    }
}
