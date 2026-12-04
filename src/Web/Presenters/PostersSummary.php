<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Http\RequestJson;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * The Posters view's footer: how many titles it shows, the files they matched with, and the
 * matching files that belong to no title, which no card shows and its link lists.
 */
final readonly class PostersSummary
{
    /** @param array<string, mixed> $state the view's state, which the link keeps */
    public static function html(int $titles, int $files, int $untitledFiles, bool $filterNarrows, array $state): string
    {
        $html = 'Showing <strong>' . ViewEscape::escape(CountFormatter::format($titles)) . '</strong> '
            . ViewEscape::escape(CountFormatter::noun($titles, 'title', 'titles'))
            . ', <strong data-footer-files="total">' . ViewEscape::escape(CountFormatter::format($files)) . '</strong>'
            . ' <span data-footer-files="noun">' . ViewEscape::escape(CountFormatter::noun($files, 'file', 'files')) . '</span>'
            . ($filterNarrows ? ' matching' : '');
        if ($untitledFiles > 0) {
            $html .= ', <a class="reference-link" data-action="posters-view.untitled" href="' . ViewEscape::escape(self::untitledHref($state)) . '">'
                . ViewEscape::escape(CountFormatter::withNoun($untitledFiles, 'file', 'files')) . ' in no title</a>';
        }

        return $html;
    }

    /**
     * Flat view of the files in no title, with the view's folder, libraries, search, and filter.
     *
     * @param array<string, mixed> $state
     */
    private static function untitledHref(array $state): string
    {
        $error = null;
        // The filter is the request's own query parameter, so it is decoded under the limits of a request.
        $stored = RequestJson::decodeValue(Cast::toString($state['temp_filters'] ?? ''), $error);
        $query = ['view' => 'flat', 'temp_filters' => (string) Json::encodeStored(self::withoutTitle(is_array($stored) ? array_values($stored) : []))];
        foreach (['path', 'q', 'library_ids', 'filter_preset_id'] as $key) {
            $value = Cast::toString($state[$key] ?? '');
            if ($value !== '') {
                $query[$key] = $value;
            }
        }

        return '/media?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The temporary filter's rules with "Title Path is empty" in each run an "or" ends, because
     * every file of a title has one.
     *
     * @param list<mixed> $rules
     * @return list<mixed>
     */
    private static function withoutTitle(array $rules): array
    {
        $untitled = ['source' => 'title', 'field' => 'title_path', 'operator' => 'is_null', 'values' => []];
        $out = [$untitled];
        foreach ($rules as $index => $rule) {
            $out[] = $rule;
            $ends = is_array($rule) && strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or';
            if ($ends && $index < count($rules) - 1) {
                $out[] = $untitled;
            }
        }

        return $out;
    }
}
