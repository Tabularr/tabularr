<?php

declare(strict_types=1);

namespace App\Web\PresetPreview;

use App\Config\Model\LibraryKind;
use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\HeaderLabelWidth;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Presets\FilterRuleCheck;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Presenters\HeaderLabelResolver;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableOrdering;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\StyleMarkedSets;
use App\Web\Query\StyleWhenQueryBuilder;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowColumnResolver;
use App\Web\Services\StyleEvaluator;
use App\Web\Services\WorkFolderScope;

/**
 * Draws a preset over the invented library as the Media Table draws it over a real one.
 *
 * It uses the table's own query, style, and cell classes, and reads no setting, connection, or
 * file of an install. {@see PresetPreviewFactory} wires it for the preset website's build, and
 * {@see \App\Web\PresetBrowser\LibraryPresetPreview} over a person's own library.
 */
final readonly class PresetPreview
{
    /** Above the invented library's size, so one page holds every file. */
    private const int PAGE_SIZE = 500;

    public function __construct(
        private SqliteStatementRunner $runner,
        private MediaRowEnrichmentRepository $enrichment,
        private MediaRowColumnResolver $columnResolver,
        private MediaFilterRuleResolver $ruleResolver,
        private ResultHandler $resultHandler,
        private PresetPreviewFactory $factory,
        private ?CalculatedRollupMaterializer $rollups = null,
        /** @var (\Closure(MediaQueryState, array<string>, \Closure(MediaQueryState): Result<array<int, array<string, mixed>>>): Result<array<int, array<string, mixed>>>)|null */
        private ?\Closure $filterSets = null,
    ) {}

    /**
     * The ids of the files a filter preset's config matches. A filter with a rule this version
     * cannot apply fails, because part of a filter is a different filter.
     *
     * @param array<int|string, mixed> $config
     * @return Result<list<int>>
     */
    public function matches(array $config): Result
    {
        $checked = FilterRuleCheck::forImport($config);
        if ($checked->isFailure()) {
            return $checked;
        }
        $rules = Cast::toList($checked->getValue()['config'][UiPreset::FILTER_RULES_KEY] ?? null);
        $state = $this->state();
        $state->filterRules = $this->ruleResolver->resolveStandaloneRules($rules, $this->libraries());
        $rows = $this->all((new MediaTableQueryBuilder())->buildAllIdsQuery($state));
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_values(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue())),
            'Preview matches read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The library's files under the columns of a column preset's config, with a style preset's
     * config applied when one is given.
     *
     * @param array<int|string, mixed> $columns
     * @param array<int|string, mixed>|null $style
     * @return Result<PreviewTable>
     */
    public function table(array $columns, ?array $style = null): Result
    {
        return $this->draw($columns, $style, $this->state());
    }

    /**
     * How many files the filter rules find. No rules find every file, and a rule this version
     * cannot apply fails, because part of a filter is a different filter.
     *
     * @param list<array<string, mixed>> $rules
     * @param bool $isChecked Whether the rules come of a preset a check passed, as a style preset's do,
     *                        which has more conditions than a filter may.
     * @return Result<int>
     */
    public function count(array $rules, bool $isChecked = false): Result
    {
        $state = $this->filtered($rules, null, $isChecked);
        if ($state->isFailure()) {
            return $state;
        }
        $counted = $this->withRollups($state->getValue(), [], fn(MediaQueryState $state): Result => $this->all((new MediaTableQueryBuilder())->buildCountQuery($state)), !$isChecked);
        if ($counted->isFailure()) {
            return $counted;
        }

        return Result::successWithInt(RowCast::int(array_values($counted->getValue()[0] ?? [])[0] ?? null), 'Preview count read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of the files the rules find, one past `$cap` at most, so more than `$cap` of them says
     * "more than `$cap`", and fewer are every file the rules find. A style's rules are read from one
     * set for each source they read, {@see StyleMarkedSets}, which stops as soon as it holds more than
     * `$cap` files, and rules no set reads are left to the table's own statement, which stops at
     * that file too. A rule this version cannot apply fails, as in {@see count()}.
     *
     * @param list<array<string, mixed>> $rules
     * @return Result<list<int>>
     */
    public function idsUpTo(array $rules, int $cap, bool $isChecked = false): Result
    {
        $state = $this->filtered($rules, null, $isChecked);
        if ($state->isFailure()) {
            return $state;
        }
        $read = $this->withRollups($state->getValue(), [], function (MediaQueryState $state) use ($cap): Result {
            $sets = StyleMarkedSets::plan($state, $cap);
            if ($sets !== null) {
                $ids = $sets->idsUpTo($this->all(...));

                return $ids->isFailure() ? $ids : Result::successWithArray(array_map(static fn(int $id): array => ['id' => $id], $ids->getValue()));
            }
            $ids = (new MediaTableQueryBuilder())->buildAllIdsQuery($state);

            return $this->all(new BuiltQuery('SELECT id FROM (' . $ids->sql . ' LIMIT ' . ($cap + 1) . ')', $ids->bindings));
        }, !$isChecked);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(
            array_values(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $read->getValue())),
            'Read the files the preset finds, up to ' . $cap . ' and one more.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The first files the filter rules find, in path order, under a column preset's config with a
     * style applied when one is given: a style preset's config, or the evaluator of the style
     * presets a person's Media page has on.
     *
     * @param array<int|string, mixed> $columns
     * @param array<int|string, mixed>|StyleEvaluator|null $style
     * @param list<array<string, mixed>> $rules
     * @return Result<PreviewTable>
     */
    public function page(array $columns, array|StyleEvaluator|null $style, array $rules, int $limit, bool $isChecked = false): Result
    {
        $state = $this->filtered($rules, $limit, $isChecked);
        if ($state->isFailure()) {
            return $state;
        }

        return $this->draw($columns, $style, $state->getValue(), !$isChecked);
    }

    /**
     * The first of the files `$ids` names, in path order, as {@see page()} draws the first files its
     * rules find. `$ids` are every file the rules find, as {@see idsUpTo()} reads them under its cap,
     * so the page reads those files alone and tests no rule again.
     *
     * @param array<int|string, mixed> $columns
     * @param array<int|string, mixed>|StyleEvaluator|null $style
     * @param list<int> $ids
     * @return Result<PreviewTable>
     */
    public function pageOf(array $columns, array|StyleEvaluator|null $style, array $ids, int $limit): Result
    {
        $state = $this->state();
        $state->perPage = $limit;
        $first = $this->all(new BuiltQuery(
            'SELECT mf.id FROM media_files mf WHERE mf.id IN (SELECT value FROM json_each(:ids))'
            . MediaTableOrdering::buildOrderBy($state) . ' LIMIT ' . $limit,
            [':ids' => [Json::encodeValue($ids) ?? '[]', SQLITE3_TEXT]],
        ));
        if ($first->isFailure()) {
            return $first;
        }
        $state->sortedPageIds = array_values(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $first->getValue()));

        return $this->draw($columns, $style, $state);
    }

    /**
     * The flat view's state with the rules applied, which have to pass the import's own check.
     *
     * @param list<array<string, mixed>> $rules
     * @return Result<MediaQueryState>
     */
    private function filtered(array $rules, ?int $limit, bool $isChecked): Result
    {
        $state = $this->state();
        $state->perPage = $limit ?? self::PAGE_SIZE;
        if ($rules === []) {
            return Result::successWithObject($state, 'Preview state with no rules.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (!$isChecked) {
            $checked = FilterRuleCheck::forImport([UiPreset::FILTER_RULES_KEY => $rules]);
            if ($checked->isFailure()) {
                return $checked;
            }
            $rules = Cast::toList($checked->getValue()['config'][UiPreset::FILTER_RULES_KEY] ?? null);
        }
        $state->filterRules = $this->ruleResolver->resolveStandaloneRules($rules, $this->libraries());

        return Result::successWithObject($state, 'Preview state with ' . count($rules) . ' rules.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int|string, mixed> $columns
     * @param array<int|string, mixed>|StyleEvaluator|null $style
     * @return Result<PreviewTable>
     */
    private function draw(array $columns, array|StyleEvaluator|null $style, MediaQueryState $state, bool $withSets = false): Result
    {
        /** @var array<string, array<string, mixed>> $configs */
        $configs = [];
        foreach (UiPresetRepository::sanitizedConfig('column', $columns) as $column) {
            $column = Cast::toStringKeyedArray($column);
            if (($column['enabled'] ?? false) === true) {
                $configs[Cast::toString($column['key'] ?? '')] = $column;
            }
        }
        $keys = array_map(Cast::toString(...), array_keys($configs));

        $fetched = $this->withRollups($state, $keys, fn(MediaQueryState $state): Result => $this->all((new MediaTableQueryBuilder())->buildDataQuery($state, $keys)), $withSets);
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $rows = array_values(array_map(MediaTableRow::fromRow(...), $fetched->getValue()));
        $rows = $this->columnResolver->resolveMediaManagerLookupColumns($rows, $keys);
        $rows = $this->columnResolver->resolveFileColumnLookups($rows, $keys, $this->libraryNames(...));
        $rows = $this->columnResolver->resolveMultiTrackColumns($rows, $keys, SettingsRegistry::defaultBool('ui.mediainfo_friendly_labels'));

        $presenter = $this->factory->presenter($style === null ? null : $this->evaluator($style, $rows, $keys));
        $metadata = MediaColumnReferenceCatalog::columns();
        $labels = (new HeaderLabelResolver())->resolve($keys, $configs, $metadata);

        return Result::successWithObject(new PreviewTable(
            array_map(static fn(string $key): array => self::header($key, $labels[$key]['label'] ?? '', $configs[$key], $metadata[$key] ?? []), $keys),
            array_map(static function (MediaTableRow $row) use ($presenter, $keys, $metadata, $configs): array {
                $values = $row->toArray();

                return [
                    'id'    => $row->id,
                    'cells' => array_map(static fn(string $key): string => $presenter->renderCellFromMetadata($key, $values, $metadata, $configs), $keys),
                ];
            }, $rows),
        ), 'Preview drawn.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A style preset's first style on a made-up value that meets its condition, as a cell of one
     * of its columns draws it, or null when the style still draws nothing. A style no file of the
     * library meets is shown this way, and its Only When rules are taken as met.
     *
     * @param array<int|string, mixed> $style
     */
    public function sample(array $style, string $columnKey): ?string
    {
        $styles = array_map(
            static fn(mixed $one): array => ['when' => []] + Cast::toStringKeyedArray($one),
            Cast::toList($style['styles'] ?? null),
        );
        $evaluator = $this->evaluator(['styles' => $styles], [], [$columnKey]);
        $rule = $evaluator->rulesFor($columnKey)[0]['rule'] ?? null;
        if ($rule === null) {
            return null;
        }
        $first = $rule->values[0] ?? '';
        $value = match ($rule->operator) {
            'is_null'     => null,
            'is_not_null' => 'Value',
            'gt'          => (string) ((float) $first + 1),
            'lt'          => (string) ((float) $first - 1),
            default       => $first,
        };
        $metadata = MediaColumnReferenceCatalog::columns();
        $cell = $this->factory->presenter($evaluator)->renderCellFromMetadata(
            $columnKey,
            ['id' => 0, Cast::toString($metadata[$columnKey]['row_key'] ?? '') => $value],
            $metadata,
            [$columnKey => ['key' => $columnKey]],
        );

        return self::isStyled($cell) ? $cell : null;
    }

    /** Whether a cell, or one value of it, is drawn by a style, as a decoration or as a shape. */
    public static function isStyled(string $cell): bool
    {
        return preg_match('~class="style-(?:deco|shape)["-]~', $cell) === 1;
    }

    /**
     * The style's evaluator with every match the database decides already read. A style preset's
     * config gets an evaluator of its own, and an evaluator given is read into as it is.
     *
     * @param array<int|string, mixed>|StyleEvaluator $style
     * @param list<MediaTableRow> $rows
     * @param list<string> $keys
     */
    private function evaluator(array|StyleEvaluator $style, array $rows, array $keys): StyleEvaluator
    {
        $evaluator = $style instanceof StyleEvaluator ? $style : $this->factory->evaluator($style);
        $ids = array_map(static fn(MediaTableRow $row): int => $row->id, $rows);
        $when = new StyleWhenQueryBuilder(new FilterConditionBuilder());
        $libraries = $this->libraries();
        foreach ($evaluator->whenGroupsFor($keys) as $groupKey => $group) {
            $query = $when->build($this->ruleResolver->resolveStandaloneRules($group['rules'], $libraries), $group['cell_source'], $ids);
            $matched = $query === null ? null : $this->enrichment->fetchStyleWhenMatches($query)->log($this->resultHandler, __METHOD__);
            if ($matched !== null && $matched->isSuccess()) {
                $evaluator->applyWhenMatches($groupKey, $matched->getValue());
            }
        }
        $this->columnResolver->resolveJsonBlobStyleMatches($ids, $keys, $evaluator);

        return $evaluator;
    }

    /**
     * One column's header. A column with a width of its own keeps it, and an Auto or Fit Content
     * column is as wide as it opens in the Media Table, which draws none narrower than its header.
     *
     * @param array<array-key, mixed> $config
     * @param array<string, mixed> $metadata
     * @return array{key: string, label: string, width: string, align: string}
     */
    private static function header(string $key, string $label, array $config, array $metadata): array
    {
        $width = Cast::toString($config['width'] ?? '');
        $opens = max((int) Cast::toString($metadata['default_width'] ?? '160px'), HeaderLabelWidth::header($label));
        $display = is_array($metadata['display'] ?? null) ? $metadata['display'] : [];

        return [
            'key'   => $key,
            'label' => $label,
            'width' => in_array($width, ['', 'auto', 'max-content'], true) ? $opens . 'px' : $width,
            'align' => Cast::toString($display['align'] ?? ''),
        ];
    }

    /** @return list<array{id: int, name: string}> */
    private function libraries(): array
    {
        $names = $this->libraryNames();

        return array_map(static fn(int $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), $names);
    }

    /** @return array<int, string> */
    private function libraryNames(): array
    {
        $result = $this->all(new BuiltQuery('SELECT id, name FROM libraries', []))->log($this->resultHandler, __METHOD__);
        $names = [];
        foreach ($result->isSuccess() ? $result->getValue() : [] as $row) {
            $names[RowCast::int($row['id'] ?? null)] = RowCast::string($row['name'] ?? null);
        }

        return $names;
    }

    /**
     * Every file of the library the table shows, in path order, as the flat view's first page. The
     * files of a work folder and of a removed library are left out, as the table leaves them out.
     */
    private function state(): MediaQueryState
    {
        $state = self::flatState();
        $folders = $this->all(new BuiltQuery('SELECT id FROM libraries WHERE kind = :kind OR deleted_at IS NOT NULL', [':kind' => [LibraryKind::WorkFolder->value, SQLITE3_TEXT]]))->log($this->resultHandler, __METHOD__);
        WorkFolderScope::apply($state, array_values(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $folders->isSuccess() ? $folders->getValue() : [])));

        return $state;
    }

    /** The flat view's first page of every file, in path order. */
    private static function flatState(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'file.file_path';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = self::PAGE_SIZE;
        $state->view = 'flat';
        $state->path = '';
        $state->mode = 'paged';

        return $state;
    }

    /**
     * Runs `$read` over the library's rollups of titles and volumes, which the Media page keeps
     * on this connection, so a preset that reads a title's or a volume's total builds it once and
     * a later Preview or Media page reads the one kept. With `$withSets`, as for a filter's rules,
     * it also reads the filter sets the Media page keeps, so a rule that compares a file with the
     * other files of its title is answered once for both. A style's hundreds of conditions read
     * the rollups alone, because a set for each would cost more than it saves. Without the Media
     * page's rollups, as on the preset website's invented library, each statement groups its own.
     *
     * @param list<string> $keys
     * @param \Closure(MediaQueryState): Result<array<int, array<string, mixed>>> $read
     * @return Result<array<int, array<string, mixed>>>
     */
    private function withRollups(MediaQueryState $state, array $keys, \Closure $read, bool $withSets): Result
    {
        if ($withSets && $this->filterSets !== null && $state->filterRules !== []) {
            return ($this->filterSets)($state, $keys, $read);
        }
        if ($this->rollups === null || !$this->rollups->materializeForRequest($state, $keys)) {
            return $read($state);
        }
        try {
            return $read($state);
        } finally {
            $this->rollups->cleanup();
        }
    }

    /** @return Result<array<int, array<string, mixed>>> */
    private function all(BuiltQuery $query): Result
    {
        return $this->runner->fetchAll($query->sql, $query->bindings, 'preset preview', LogCategory::forClass(self::class));
    }
}
