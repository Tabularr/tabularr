<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\TitleTags\TagSets\TagSet;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Presenters\TitleTagChip;
use App\Web\PresetPreview\PresetPreview;
use App\Web\PresetPreview\PreviewTable;
use App\Web\PresetPreview\TagSetPreview;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\Kind;
use RuntimeException;
use Site\View\Html;

/**
 * Writes the drawings of one preset as HTML documents, each for a frame of its own.
 *
 * A drawing is the app's own cell HTML in a plain table, under the app's own stylesheets. The
 * files a preset marks come first, and the rest keep the library's order.
 */
final readonly class PreviewFrames
{
    private const int CARD_ROWS = 5;

    /** The columns a style's drawing shows, with the file name first. */
    private const int STYLE_COLUMNS = 5;

    /** Wide enough for a bar of 90 pixels and the longest number beside it. */
    private const string BAR_WIDTH = '190px';

    /** A row of what a style marks and each line of it past the first, as `frame.css` sets them. */
    private const int MARK_HEIGHT = 37;
    private const int MARK_LINE = 20;

    /** How many characters fit a line of each text column, at the width the page gives the frame. */
    private const int COLUMNS_LINE = 46;
    private const int CONDITION_LINE = 52;

    /** A filter's matched file, as the table's own rows mark it. */
    private const string MATCH_MARK = '<i class="fa-solid fa-check"></i>';

    /**
     * A rule's row in a tag set's drawing: its padding of 17 pixels with the border of 1 under it, and each line of its
     * text, as `frame.css` sets them. The page sizes the frame to this measure, so a row it counts short leaves the last
     * rules behind a scroll inside the frame.
     */
    private const int RULE_PADDING = 18;
    private const int RULE_LINE = 20;

    /** How many characters of the titles fit a line of their column, at the width the page gives the frame. */
    private const int TITLES_LINE = 44;

    /** How many of a tag set's tags its card shows. */
    private const int CARD_TAGS = 14;

    /** The icon of each kind of title in a tag set's drawing. */
    private const array KIND_ICONS = ['movie' => 'fa-film', 'series' => 'fa-tv', 'album' => 'fa-compact-disc'];

    /**
     * @param string $assets The address of the previews' stylesheets.
     * @param TagSetPreview|null $tagSets What draws a tag set, or null where the app that draws has none.
     */
    public function __construct(
        private PresetPreview $preview,
        private RuleWords $words,
        private string $assets,
        private ?TagSetPreview $tagSets = null,
    ) {}

    /** Whether the app that draws reads tag sets. */
    public function drawsTagSets(): bool
    {
        return $this->tagSets !== null;
    }

    /**
     * The drawings of a tag set: each rule with the tags it gives and the invented titles it tags,
     * and a card of its tags. `matches` is how many titles one rule or more tags, `marks` how tall
     * the table of rules is, and `empty` the rules that tag none.
     *
     * @return array{drawings: array<string, string>, matches: int|null, marks: int, empty: list<string>}
     */
    public function drawTagSet(TagSet $set): array
    {
        if ($this->tagSets === null) {
            throw new RuntimeException('This release of Tabularr draws no tag set.');
        }
        $drawn  = self::value($this->tagSets->draw($set));
        $titles = $drawn['titles'];
        $chips  = [];
        foreach ($set->tags as $tag) {
            $chips[$tag->key] = TitleTagChip::render(['label' => $tag->label, 'color' => $tag->color ?? '', 'icon' => $tag->icon ?? '']);
        }
        $rows    = '';
        $height  = self::RULE_LINE + self::RULE_PADDING;
        $tagged  = [];
        $empty   = [];
        foreach ($set->rules as $position => $rule) {
            $matching = $drawn['rules'][$position]['matching'] ?? [];
            $names    = array_map(static fn(int $id): string => '<li><i class="fa-solid ' . (self::KIND_ICONS[$titles[$id]['kind'] ?? ''] ?? 'fa-folder') . '" aria-hidden="true"></i>' . Html::e($titles[$id]['name'] ?? '') . '</li>', $matching);
            array_push($tagged, ...$matching);
            if ($matching === []) {
                $empty[] = $rule->name;
            }
            $when  = $this->whenWords($rule->conditions);
            $count = count($matching) . ' of ' . count($titles);
            $rows .= '<tr><td><div class="tagset-name">' . Html::e($rule->name) . '</div><div class="tagset-when">' . Html::e($when) . '</div><div class="tagset-mode">' . Html::e(self::modeWords($rule->fileMatchMode, $rule->assignmentMode)) . '</div></td>'
                . '<td><div class="tagset-chips">' . implode('', array_map(static fn(string $key): string => $chips[$key] ?? '', $rule->tags)) . '</div></td>'
                . '<td><div class="tagset-count">' . Html::e($count) . '</div>' . ($names === [] ? '<div class="tagset-none">No invented title</div>' : '<ul class="tagset-titles">' . implode('', $names) . '</ul>') . '</td></tr>';
            $nameLength = array_sum(array_map(static fn(int $id): int => mb_strlen($titles[$id]['name'] ?? '') + 4, $matching));
            $lines = max(3 + intdiv(mb_strlen($when), self::CONDITION_LINE), 1 + (int) ceil($nameLength / self::TITLES_LINE));
            $height += self::RULE_PADDING + self::RULE_LINE * $lines;
        }
        // The chips take the style a new install shows them in.
        $style = ' data-tag-style="' . Html::e(SettingsRegistry::defaultFor('ui.title_tag_style')) . '"';
        $table = '<table class="tagset-table"' . $style . '><colgroup><col class="tagset-rule-col"><col class="tagset-tags-col"><col></colgroup>'
            . '<thead><tr><th>Rule</th><th>Gives</th><th>Invented titles it tags</th></tr></thead><tbody>' . $rows . '</tbody></table>';
        $card = '<div class="tagset-card"' . $style . '>' . implode('', array_slice($chips, 0, self::CARD_TAGS))
            . (count($chips) > self::CARD_TAGS ? TitleTagChip::plain('+' . (count($chips) - self::CARD_TAGS)) : '') . '</div>';

        return [
            'drawings' => [Drawing::Table->value => $this->document('', $table), Drawing::Card->value => $this->document('card', $card)],
            'matches'  => count(array_unique($tagged)),
            'marks'    => $height,
            'empty'    => $empty,
        ];
    }

    /**
     * A rule's conditions in the app's own words.
     *
     * @param list<array<string, mixed>> $conditions
     */
    private function whenWords(array $conditions): string
    {
        $words = '';
        foreach ($this->words->rules($conditions) as $rule) {
            $words .= trim($rule['field'] . ' ' . $rule['operator'] . ' ' . $rule['values']) . ($rule['join'] === '' ? '' : ' ' . $rule['join'] . ' ');
        }

        return trim($words);
    }

    /** How a rule decides a title from its files, and whether it takes its tags off again. */
    private static function modeWords(string $fileMatch, string $assignment): string
    {
        return match ($fileMatch) {
            'every_file' => 'When every file matches',
            'no_file'    => 'When no file matches',
            default      => 'When a file matches',
        } . ($assignment === 'maintain' ? ', and takes its tags off when the title stops matching' : ', and leaves its tags on');
    }

    /**
     * @param array<int|string, mixed> $config
     * @return array{drawings: array<string, string>, matches: int|null, marks: int, empty: list<string>}
     */
    public function draw(Kind $kind, array $config): array
    {
        $matches = $kind === Kind::Filter ? self::value($this->preview->matches($config)) : null;
        $table   = self::value(match ($kind) {
            Kind::Column => $this->preview->table($config),
            Kind::Filter => $this->preview->table(self::columns($this->filterColumns($config))),
            Kind::Style  => $this->preview->table(self::columns($this->styleColumns($config)), $config),
            Kind::TagSet => throw new RuntimeException('A tag set is drawn by drawTagSet().'),
        });
        $rows  = self::order($table, $matches);
        $marks = $kind === Kind::Style ? $this->marks($config) : [];

        $drawings = [
            Drawing::Table->value => $this->document('', self::table($table, $rows, $matches)),
            Drawing::Card->value  => $this->document('card', self::table($table, array_slice($rows, 0, self::CARD_ROWS), $matches)),
        ];
        if ($marks !== []) {
            $drawings[Drawing::Marks->value] = $this->document('', '<table class="marks-table">' . implode('', array_column($marks, 'html')) . '</table>');
        }

        return ['drawings' => $drawings, 'matches' => $matches === null ? null : count($matches), 'marks' => array_sum(array_column($marks, 'height')), 'empty' => self::emptyColumns($table)];
    }

    /**
     * The columns a filter's drawing shows: the file name and what the rules read.
     *
     * @param array<int|string, mixed> $config
     * @return list<string>
     */
    private function filterColumns(array $config): array
    {
        $keys = ['file.filename' => true];
        foreach (Cast::toList(UiPresetRepository::sanitizedConfig('filter', $config)['rules'] ?? []) as $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            foreach ([$rule, Cast::toStringKeyedArray($rule['compare_to'] ?? null)] as $side) {
                if (isset($side['source'], $side['field'])) {
                    $keys[Cast::toString($side['source']) . '.' . Cast::toString($side['field'])] = true;
                }
            }
        }

        return array_keys($keys);
    }

    /**
     * The columns a style's drawing shows: the file name and the decorated columns that mark the
     * most files, up to five in all and in the preset's order. Columns that share their styles
     * take turns with the others, so a pack shows each of its templates.
     *
     * @param array<int|string, mixed> $config
     * @return list<string>
     */
    private function styleColumns(array $config): array
    {
        $keys = [];
        foreach (Cast::toList(UiPresetRepository::sanitizedConfig('style', $config)['styles'] ?? []) as $position => $style) {
            foreach (Cast::toList(Cast::toStringKeyedArray($style)['columns'] ?? []) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $keys[Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '')][] = $position;
            }
        }
        $styles = array_map(static fn(array $positions): string => implode(',', $positions), $keys);
        $keys  = array_values(array_diff(array_keys($keys), ['file.filename']));
        $table = self::value($this->preview->table(self::columns($keys), $config));
        $marked = [];
        foreach ($table->columns as $position => $column) {
            $marked[$column['key']] = count(array_filter($table->rows, static fn(array $row): bool => self::isMarked($row['cells'][$position])));
        }
        arsort($marked);
        $marked = array_filter($marked);
        $turns  = [];
        $seen   = [];
        foreach (array_keys($marked) as $key) {
            $turns[$key] = $seen[$styles[$key]] = ($seen[$styles[$key]] ?? 0) + 1;
        }
        asort($turns);
        $chosen = array_slice(array_keys($turns), 0, self::STYLE_COLUMNS - 1);

        return ['file.filename', ...array_values(array_intersect($keys, $chosen === [] ? array_slice($keys, 0, self::STYLE_COLUMNS - 1) : $chosen))];
    }

    /**
     * One row for each thing a style preset marks: a sample, the columns, and the condition.
     * Styles that draw the same thing on the same condition share a row.
     *
     * @param array<int|string, mixed> $config
     * @return list<array{html: string, height: int}>
     */
    private function marks(array $config): array
    {
        /** @var array<string, array{style: array<string, mixed>, columns: array<string, string>}> $groups */
        $groups = [];
        foreach (Cast::toList(UiPresetRepository::sanitizedConfig('style', $config)['styles'] ?? []) as $style) {
            $style = Cast::toStringKeyedArray($style);
            if (($style['enabled'] ?? false) !== true) {
                continue;
            }
            $key = json_encode(array_diff_key($style, ['id' => 0, 'columns' => 0]), JSON_THROW_ON_ERROR);
            $groups[$key] ??= ['style' => $style, 'columns' => []];
            foreach (Cast::toList($style['columns'] ?? []) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $source = Cast::toString($column['source'] ?? '');
                $field  = Cast::toString($column['field'] ?? '');
                $groups[$key]['columns'][$source . '.' . $field] = $this->words->field($source, $field);
            }
        }

        $rows = [];
        foreach ($groups as $group) {
            $names   = array_values($group['columns']);
            $shown   = array_slice($names, 0, 2);
            $rest    = count($names) - count($shown);
            $when    = array_values(array_map(Cast::toStringKeyedArray(...), Cast::toList($group['style']['when'] ?? [])));
            $columns   = implode(', ', $shown) . ($rest > 0 ? ", and {$rest} more" : '');
            $condition = $this->words->condition($group['style']) . ($when === [] ? '' : ', only when ' . $this->words->when($when));
            $lines     = max(1, (int) ceil(mb_strlen($columns) / self::COLUMNS_LINE), (int) ceil(mb_strlen($condition) / self::CONDITION_LINE));
            $rows[]    = [
                'html' => '<tr><td class="marks-sample">' . ($this->sample($group['style'], array_keys($group['columns'])) ?? '') . '</td>'
                    . '<td class="marks-columns">' . Html::e($columns) . '</td><td class="marks-condition">' . Html::e($condition) . '</td></tr>',
                'height' => self::MARK_HEIGHT + ($lines - 1) * self::MARK_LINE,
            ];
        }

        return $rows;
    }

    /**
     * The first value of the library the style draws, or of a file made to meet it.
     *
     * @param array<string, mixed> $style
     * @param list<string> $keys
     */
    private function sample(array $style, array $keys): ?string
    {
        $config = ['styles' => [$style]];
        $table  = self::value($this->preview->table(self::columns($keys), $config));
        foreach ($table->columns as $position => $column) {
            foreach ($table->rows as $row) {
                foreach (self::parts($row['cells'][$position]) as $part) {
                    if (self::isMarked($part)) {
                        return $part;
                    }
                }
            }
        }

        return $this->preview->sample($config, $keys[0]);
    }

    /** Whether a cell, or one value of it, is drawn by a style. */
    public static function isMarked(string $cell): bool
    {
        return PresetPreview::isStyled($cell);
    }

    /**
     * The values of a cell, which the app divides where a file has more than one.
     *
     * @return list<string>
     */
    public static function parts(string $cell): array
    {
        $parts = preg_split('~\s*<span class="mv-sep"[^>]*>.*?</span>\s*~', $cell);

        return $parts === false ? [$cell] : array_values(array_filter($parts, is_string(...)));
    }

    /** Whether a cell says nothing, as the app draws a value a file does not have. */
    public static function isEmpty(string $cell): bool
    {
        return in_array(trim(html_entity_decode(strip_tags($cell))), ['', '-', '—'], true) && !str_contains($cell, '<i ') && !str_contains($cell, '<img');
    }

    /**
     * The labels of the columns no file has a value for.
     *
     * @return list<string>
     */
    private static function emptyColumns(PreviewTable $table): array
    {
        $empty = [];
        foreach ($table->columns as $position => $column) {
            if (array_all($table->rows, static fn(array $row): bool => self::isEmpty($row['cells'][$position]))) {
                $empty[] = $column['label'];
            }
        }

        return $empty;
    }

    /**
     * The rows with the marked files first: a filter's matches, the files a style marks in the most
     * columns, or those that fill the most columns.
     *
     * @param list<int>|null $matches
     * @return list<array{id: int, cells: list<string>}>
     */
    private static function order(PreviewTable $table, ?array $matches): array
    {
        $isStyled = array_any($table->rows, static fn(array $row): bool => array_any($row['cells'], self::isMarked(...)));
        $weights  = array_map(static fn(array $row): int => match (true) {
            $matches !== null => in_array($row['id'], $matches, true) ? 1 : 0,
            $isStyled         => count(array_filter($row['cells'], self::isMarked(...))),
            default           => count(array_filter($row['cells'], static fn(string $cell): bool => !self::isEmpty($cell))),
        }, $table->rows);
        arsort($weights);

        return array_values(array_map(static fn(int $position): array => $table->rows[$position], array_keys($weights)));
    }

    /**
     * @param list<array{id: int, cells: list<string>}> $rows
     * @param list<int>|null $matches
     */
    private static function table(PreviewTable $table, array $rows, ?array $matches): string
    {
        $lane = $matches !== null;
        $html = '<div class="virtual-table-shell" data-virtual-scroll="true"' . ($lane ? ' data-additional-files="1"' : '') . '><table class="media-table media-table--fixed-rows"><colgroup>' . ($lane ? '<col class="lane-col">' : '');
        foreach ($table->columns as $position => $column) {
            // A column's usual width cuts off the number beside a bar, and a preview shows it.
            $bar   = array_any($rows, static fn(array $row): bool => str_contains($row['cells'][$position], ' data-style-shape="bar"'));
            $html .= '<col' . ($column['key'] === 'file.filename' ? ' class="name-col"' : '') . ' style="--col:' . Html::e($bar ? self::BAR_WIDTH : $column['width']) . '">';
        }
        $html .= '</colgroup><thead><tr>' . ($lane ? '<th></th>' : '');
        foreach ($table->columns as $column) {
            $html .= '<th data-column-key="' . Html::e($column['key']) . '">' . Html::e($column['label']) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $hit   = $lane && in_array($row['id'], $matches, true);
            $html .= '<tr class="media-row"' . ($lane ? ' data-filter-match="' . ($hit ? '1' : '0') . '"' : '') . '>' . ($lane ? '<td class="row-lane">' . ($hit ? self::MATCH_MARK : '') . '</td>' : '');
            foreach ($table->columns as $position => $column) {
                $html .= '<td data-column-key="' . Html::e($column['key']) . '"' . ($column['align'] === '' ? '' : ' data-align="' . Html::e($column['align']) . '"') . '><div class="vc' . ($column['key'] === 'file.filename' ? ' vc-filename' : '') . '">' . $row['cells'][$position] . '</div></td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    private function document(string $class, string $body): string
    {
        // A cell's link leads into the app, which a preview is not.
        $body = (string) preg_replace('~(<a\b[^>]*?)\shref="[^"]*"~', '$1', $body);
        $body = str_replace('/assets/flags/', $this->assets . '/flags/', $body);
        if (preg_match('~(?:src|href)="(?!' . preg_quote($this->assets, '~') . '/)[^"]*"~', $body, $foreign) === 1) {
            throw new RuntimeException('A preview loads ' . $foreign[0] . ', which the site does not hold.');
        }

        return '<!doctype html>' . "\n" . '<html lang="en" ' . Catalog::THEME_MARK . ($class === '' ? '' : ' class="' . $class . '"') . '><head><meta charset="utf-8"><title>Preview</title>'
            . '<link rel="stylesheet" href="' . $this->assets . '/preview.css"><link rel="stylesheet" href="' . $this->assets . '/frame.css"></head><body>' . $body . "</body></html>\n";
    }

    /**
     * @param list<string> $keys
     * @return list<array{key: string}>
     */
    private static function columns(array $keys): array
    {
        return array_map(static fn(string $key): array => ['key' => $key], $keys);
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private static function value(Result $result): mixed
    {
        if ($result->isFailure()) {
            throw new RuntimeException($result->getMessage());
        }

        return $result->getValue();
    }
}
