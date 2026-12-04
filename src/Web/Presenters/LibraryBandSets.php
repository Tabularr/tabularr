<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\Statistics\LibraryStatisticsCalculator;

/**
 * The bar lists of the library band's drawer: each value of a dimension as a filter link, a
 * bar against the largest value, its count and its share of the whole.
 *
 * A list shows the first {@see LibraryStatisticsCalculator::TOP_N} values. The instance keeps
 * how many each dimension stores, so a list offers All, the breakdown modal, only when the cap
 * left values out. Overview's shorter lists name their drawer section instead, and All opens
 * it. Either All carries the count of values the dimension holds, as "All 195", and "100+"
 * once the payload's {@see LibraryStatisticsCalculator::STORE_N} cap cuts the count short. A
 * set with a `manage` URL offers Manage there instead. A row with a `library_id` links to that
 * library's table rather than the band's.
 *
 * @phpstan-type Rule array{source: string, field: string, operator: string, values: list<string|int>, connector?: string}
 * @phpstan-type Row array{label: string, count: int, note?: string, rules?: list<Rule>, library_id?: int, tip?: string}
 * @phpstan-type Set array{title: string, rows: non-empty-list<Row>, total: int, dimension: string|null, section?: string, stored?: int, manage?: string}
 */
final class LibraryBandSets
{
    /** @var array<string, int> */
    private array $storedRows = [];

    public function __construct(private readonly ?int $libraryId) {}

    /**
     * One breakdown dimension out of the statistics payload, each row linked to the filter
     * {@see LibraryStatsFilterLinks::forDimension()} maps the dimension onto, or null when the
     * payload holds no rows for it.
     *
     * @param string $rowKey the payload key that holds a row's label, such as `format`
     * @param string|null $section the drawer section that lists the dimension in full, whose
     *                             All replaces the breakdown modal's
     * @return Set|null
     */
    public function dimension(string $title, mixed $rows, string $dimension, int $total, string $rowKey = 'label', int $limit = LibraryStatisticsCalculator::TOP_N, ?string $section = null): ?array
    {
        $stored = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
        $filter = LibraryStatsFilterLinks::forDimension($dimension);
        $shown = [];
        foreach (array_slice($stored, 0, $limit) as $row) {
            $entry = ['label' => Cast::toString($row[$rowKey] ?? ''), 'count' => Cast::toInt($row['count'] ?? 0)];
            $rules = $filter === null ? null : LibraryStatsFilterLinks::rulesForRow($filter, $row, $rowKey);
            if ($rules !== null) {
                $entry['rules'] = $rules;
            }
            $shown[] = $entry;
        }

        $set = $section === null
            ? $this->built($title, $shown, $total, $dimension, count($stored))
            : $this->built($title, $shown, $total);
        if ($set !== null && $section !== null && count($stored) > count($shown)) {
            $set['section'] = $section;
            $set['stored'] = count($stored);
        }

        return $set;
    }

    /**
     * A list the view builds itself, such as the size ranges, whose rows carry their own rules.
     *
     * @param list<Row> $rows
     * @param int $stored how many rows the dimension stores, when `$dimension` names one
     * @return Set|null
     */
    public function built(string $title, array $rows, int $total, ?string $dimension = null, int $stored = 0): ?array
    {
        if ($dimension !== null) {
            $this->storedRows[$dimension] = $stored;
        }
        if ($rows === []) {
            return null;
        }

        return ['title' => $title, 'rows' => $rows, 'total' => $total, 'dimension' => $dimension];
    }

    /**
     * Deals the sets into columns in the order given, each into the shortest column so far,
     * so the first sets head the columns and the columns end at about the same height.
     *
     * @param list<Set|null> $sets
     * @return list<non-empty-list<Set>>
     */
    public static function columns(array $sets, int $columnCount): array
    {
        $sets = array_values(array_filter($sets, static fn(?array $set): bool => $set !== null));
        /** @var array<int, list<Set>> $columns */
        $columns = array_fill(0, max(1, $columnCount), []);
        $heights = array_fill(0, max(1, $columnCount), 0);
        foreach ($sets as $set) {
            $shortest = (int) array_search(min($heights), $heights, true);
            $columns[$shortest][] = $set;
            // A set's heading takes about two rows of height.
            $heights[$shortest] += count($set['rows']) + 2;
        }

        return array_values(array_filter($columns, static fn(array $column): bool => $column !== []));
    }

    /**
     * A set as its heading and bar list. A row's label links to the table filtered to it when
     * it carries rules, a real link so middle-click opens a tab, which temp-filter.js applies
     * without a reload on a plain click.
     *
     * @param Set $set
     */
    public function setHtml(array $set): string
    {
        $largest = max(1, ...array_map(static fn(array $row): int => $row['count'], $set['rows']));
        $noted = array_filter($set['rows'], static fn(array $row): bool => ($row['note'] ?? '') !== '') !== [];
        $html = '<section class="library-stats-set">'
            . '<h4 class="library-stats-set__head"><span>' . ViewEscape::escape($set['title']) . '</span>'
            . match (true) {
                isset($set['manage']) => self::manageLink($set['manage']),
                isset($set['section']) => self::sectionLink($set['section'], $set['stored'] ?? 0),
                default => $this->allLink($set['dimension'], count($set['rows'])),
            } . '</h4>'
            . '<div class="library-stats-bars' . ($noted ? ' library-stats-bars--noted' : '') . '">';
        foreach ($set['rows'] as $row) {
            $label = ViewEscape::escape($row['label']);
            $html .= (isset($row['rules']) && $row['rules'] !== []) || isset($row['library_id'])
                ? '<a class="library-stats-bars__label" data-temp-filter'
                    . ' href="' . ViewEscape::escape(LibraryStatsFilterLinks::href($row['rules'] ?? [], $row['library_id'] ?? $this->libraryId)) . '"'
                    . ' data-tooltip="' . (isset($row['tip']) ? ViewEscape::escape($row['tip']) : 'Show files where ' . ViewEscape::escape($set['title']) . ' is ' . $label) . '">' . $label . '</a>'
                : '<span class="library-stats-bars__label">' . $label . '</span>';
            $share = $set['total'] > 0 ? (int) round($row['count'] / $set['total'] * 100) : 0;
            $html .= Progress::html(max(1.5, round($row['count'] / $largest * 100, 1)), small: true)
                . ($noted ? '<span class="library-stats-bars__note">' . ViewEscape::escape($row['note'] ?? '') . '</span>' : '')
                . '<span class="library-stats-bars__count">' . ViewEscape::escape(CountFormatter::format($row['count'])) . '</span>'
                . '<span class="library-stats-bars__pct">' . $share . '%</span>';
        }

        return $html . '</div></section>';
    }

    /** All on an Overview list, which opens the drawer section that lists the dimension in full. */
    private static function sectionLink(string $section, int $stored): string
    {
        return '<span class="library-stats-set__all"><button type="button" class="btn btn--link" data-action="library-band.section"'
            . ' data-section="' . ViewEscape::escape($section) . '">' . self::allLabel($stored) . '</button></span>';
    }

    /** Manage on a set whose values are edited elsewhere, such as the libraries in Settings. */
    private static function manageLink(string $url): string
    {
        return '<a class="library-stats-set__all" href="' . ViewEscape::escape($url) . '">Manage</a>';
    }

    /**
     * All with the count of values behind it. A count at the stored cap is a floor, since the
     * payload keeps no more than that many values of a dimension.
     */
    private static function allLabel(int $stored): string
    {
        if ($stored <= 0) {
            return 'All';
        }

        return 'All ' . ViewEscape::escape(CountFormatter::format(min($stored, LibraryStatisticsCalculator::STORE_N)))
            . ($stored >= LibraryStatisticsCalculator::STORE_N ? '+' : '');
    }

    /**
     * The link that opens a dimension's every value in the breakdown modal, or '' when the
     * list already shows them all. Its spinner is its own hx-indicator, so it turns on at the
     * click, in a gutter the link always reserves.
     */
    private function allLink(?string $dimension, int $shownRows): string
    {
        if ($dimension === null || ($this->storedRows[$dimension] ?? 0) <= $shownRows) {
            return '';
        }
        $params = ['dimension' => $dimension];
        if ($this->libraryId !== null) {
            $params['library_id'] = (string) $this->libraryId;
        }

        return '<a href="#" class="library-stats-set__all"'
            . ' hx-get="' . ViewEscape::escape('/partials/library-stats/breakdown?' . http_build_query($params)) . '"'
            . ' hx-target="#ctx-dialog-anchor" hx-swap="innerHTML" hx-indicator="find .htmx-indicator">'
            . Spinner::html(extra: 'htmx-indicator')
            . self::allLabel($this->storedRows[$dimension])
            . '</a>';
    }
}
