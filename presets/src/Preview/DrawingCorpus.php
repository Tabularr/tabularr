<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\FilterValueCheck;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MediaTable\Presets\StyleIcon;
use App\MediaTable\Presets\StyleShape;

/**
 * Preset files that between them use everything a preset can hold, which the build draws to learn
 * which of Tabularr's files a drawing loads.
 *
 * They hold every column in every format, every field under every operator and as a style's column,
 * every shape and kind of icon, and files that Import refuses or takes in part.
 */
final class DrawingCorpus
{
    private const int RULES = 40;

    /**
     * @return iterable<string> Each a file's text.
     */
    public static function files(): iterable
    {
        yield from self::columns();
        yield from self::filters();
        yield from self::styles();
        yield from self::tagSets();
        yield from self::refused();
    }

    /**
     * Tag sets whose rules between them read every field a rule of a set may read, by each of the
     * three file matches, over the files each kind of File Extensions names, and sets the reader refuses.
     * Between them they use every key a group, a tag, and a rule of a set's file may hold, which
     * `PresetDrawerTest` holds, because a key they leave out can need a class the host then lacks.
     *
     * @return iterable<string>
     */
    private static function tagSets(): iterable
    {
        $conditions = [];
        foreach (self::operands() as [$source, $field, $operator]) {
            $meta = MediaTableMetadata::filterFields()[$source . '.' . $field] ?? [];
            if (LibraryRuleReferences::isLibraryField($source, $field) || str_ends_with($field, 'remote_id') || ($meta['lookup_type'] ?? '') === 'title_tags') {
                continue;
            }
            $conditions[] = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => self::values($source, $field, $operator), 'connector' => count($conditions) % 2 === 0 ? 'and' : 'or'];
        }
        $modes = ['any_file', 'every_file', 'no_file'];
        $tags  = [
            ['key' => 'one', 'label' => 'One', 'description' => 'What it marks.', 'color' => 'style-teal', 'icon' => 'fa-star', 'group' => 'all', 'media_panel' => false],
            ['key' => 'two', 'label' => 'Two', 'color' => '#ff8800'],
            ['key' => 'three', 'label' => 'Three', 'group' => 'all', 'follow_group_color' => true, 'follow_group_icon' => true],
        ];
        // What a rule's File Extensions field can hold: groups and extensions, nothing, and one extension.
        $files = ['@video, iso', '', 'mkv'];
        foreach (array_chunk($conditions, self::RULES) as $position => $chunk) {
            yield self::tagSet([
                'groups' => [['key' => 'all', 'name' => 'All', 'color' => 'style-red', 'icon' => 'fa-film']],
                'tags'   => $tags,
                'rules'  => [['name' => 'A rule', 'description' => 'What it does.', 'tags' => ['one', 'two'], 'assignment_mode' => $position % 2 === 0 ? 'maintain' : 'add_only', 'file_match_mode' => $modes[$position % 3], 'file_extensions' => $files[intdiv($position, 3) % 3], 'conditions' => $chunk]],
            ]);
        }
        yield self::tagSet(['tags' => [['key' => 'one', 'label' => 'One', 'links' => [['remote_key' => '1']]]]]);
        yield self::tagSet(['tags' => [['key' => 'one', 'label' => 'One', 'icon' => 'fa-not-an-icon-of-tabularr']], 'rules' => [['name' => 'A rule', 'tags' => ['one'], 'assignment_mode' => 'maintain', 'file_match_mode' => 'any_file', 'conditions' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies']]]]]]);
        yield self::tagSet(['tags' => [['key' => 'one', 'label' => 'One', 'icon' => 'fa-not-an-icon-of-tabularr']]]);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function tagSet(array $config): string
    {
        return json_encode(['version' => 1, 'preset_type' => 'tag_set', 'name' => 'A tag set', 'config' => $config], JSON_THROW_ON_ERROR);
    }

    /**
     * @return iterable<string>
     */
    private static function columns(): iterable
    {
        yield json_encode(['version' => 1, 'preset_type' => 'column', 'name' => 'A preset', 'config' => [['key' => 'file.filename', 'enabled' => true]], 'source' => ['id' => 'aaaaaaaa', 'author' => 'Someone', 'license' => 'CC0 1.0', 'number' => 1, 'changed' => true]], JSON_THROW_ON_ERROR);
        $formats = [];
        foreach (MediaColumnReferenceCatalog::columns() as $key => $column) {
            foreach (array_keys(Cast::toStringKeyedArray($column['format_options'] ?? [])) as $index => $format) {
                $formats[$index][] = ['key' => $key, 'enabled' => true, 'format' => $format, 'width' => 'auto', 'label' => 'A name'];
            }
        }
        foreach ($formats as $columns) {
            foreach (array_chunk($columns, 120) as $chunk) {
                yield self::file('column', $chunk);
            }
        }
    }

    /**
     * @return iterable<string>
     */
    private static function filters(): iterable
    {
        $rules = [];
        foreach (self::operands() as [$source, $field, $operator]) {
            $rules[] = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => self::values($source, $field, $operator), 'connector' => count($rules) % 2 === 0 ? 'and' : 'or'] + self::by($source, $field);
        }
        foreach (array_chunk($rules, self::RULES) as $chunk) {
            yield self::file('filter', ['rules' => $chunk]);
        }
        yield self::file('filter', ['rules' => [
            ['source' => 'file', 'field' => 'file_mtime', 'operator' => 'gt', 'compare_to' => ['source' => 'general', 'field' => 'encoded_date'], 'connector' => 'and'],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'percent_below_gte', 'compare_to' => ['source' => 'calc_title', 'field' => 'avg_file_size'], 'percent' => '50', 'connector' => 'or'],
            ['source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['English'], 'track' => '1', 'connector' => 'and'],
            ['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['AAC'], 'track' => 'same'],
        ]]);
    }

    /**
     * @return iterable<string>
     */
    private static function styles(): iterable
    {
        $icons  = ['fa-star', 'fa-star-#ff8800', 'utf:★', 'utf:🇩🇪', ...StyleIcon::AUTOMATIC, ''];
        $styles = [];
        foreach (self::operands() as [$source, $field, $operator]) {
            $shape    = StyleShape::cases()[count($styles) % count(StyleShape::cases())];
            $styles[] = [
                'columns'    => [['source' => $source, 'field' => $field]],
                'operator'   => $operator,
                'values'     => self::values($source, $field, $operator),
                ...self::by($source, $field),
                'when'       => count($styles) % 7 === 0 ? [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['a']]] : [],
                'decoration' => [
                    'icon' => $icons[count($styles) % count($icons)], 'iconColor' => 'style-red', 'fillColor' => count($styles) % 2 === 0 ? 'style-teal' : '#ff8800', 'fillSoft' => count($styles) % 3 === 0,
                    'borderColor' => 'accent', 'textColor' => '#fff', 'iconOnly' => count($styles) % 5 === 0,
                    'display' => ['as' => $shape->value, 'form' => count($styles) % 2 === 0 ? 'behind' : 'beside', 'number' => true, 'from' => '0', 'to' => '100', 'scale' => count($styles) % 4 === 0 ? ['style-red', 'style-green'] : []],
                ],
            ];
        }
        foreach (array_chunk($styles, 60) as $chunk) {
            yield self::file('style', ['version' => 2, 'styles' => $chunk]);
        }
    }

    /**
     * @return iterable<string>
     */
    private static function refused(): iterable
    {
        yield '';
        yield '{';
        yield '[]';
        yield '{"preset_type":"other"}';
        yield '{"preset_type":"style","version":99,"config":{"styles":[]}}';
        yield '{"preset_type":"style","version":1,"made_with":"99.0.0","config":{"styles":[]}}';
        yield self::file('column', []);
        yield self::file('column', [['key' => 'nothing.here'], 'x', ['key' => 'file.filename', 'format' => 'none', 'more' => 1, 'label' => "a\u{200B}"]]);
        yield self::file('filter', ['rules' => [['source' => 'nothing', 'field' => 'here', 'operator' => 'eq']]]);
        yield self::file('filter', ['rules' => [['source' => 'file', 'field' => 'filename', 'operator' => 'nothing', 'values' => [['a']]]]]);
        yield self::file('filter', ['rules' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['1']]]]);
        yield self::file('filter', ['rules' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => [''], LibraryRuleReferences::BY => LibraryRuleReferences::BY_NAME]]]);
        yield self::file('filter', ['rules' => [['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => []]]]);
        yield self::file('filter', ['rules' => [['source' => 'file', 'field' => 'file_mtime', 'operator' => 'gt', 'values' => ['1080p']]]]);
        yield self::file('filter', ['rules' => array_fill(0, 61, ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['a']])]);
        yield self::file('style', ['styles' => [[], 'x', ['columns' => [['source' => 'a', 'field' => 'b']], 'operator' => 'eq', 'values' => ['a'], 'decoration' => ['icon' => '<b>', 'textColor' => 'x;y', 'display' => ['as' => 'x', 'scale' => ['x']]]]]]);
        yield self::file('style', ['more' => 1, 'styles' => [['columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'contains', 'values' => ['a'], 'decoration' => ['icon' => 'si-plex', 'textColor' => 'nope', 'display' => ['as' => 'x', 'form' => 'x', 'color' => 'x', 'scale' => ['x']]], 'track' => '900']]]);
    }

    /**
     * The mark of a rule or a style whose values are the names of libraries.
     *
     * @return array<string, string>
     */
    private static function by(string $source, string $field): array
    {
        return LibraryRuleReferences::isLibraryField($source, $field) ? [LibraryRuleReferences::BY => LibraryRuleReferences::BY_NAME] : [];
    }

    /**
     * Every field with each operator it takes.
     *
     * @return iterable<array{string, string, string}>
     */
    private static function operands(): iterable
    {
        foreach (MediaTableMetadata::filterFields() as $field) {
            foreach (array_unique(Cast::toStringList($field['operators'] ?? [])) as $operator) {
                yield [Cast::toString($field['source'] ?? ''), Cast::toString($field['field'] ?? ''), $operator];
            }
        }
    }

    /**
     * A value the field reads, which is one of its own where it has a list of them.
     *
     * @return list<string>
     */
    private static function values(string $source, string $field, string $operator): array
    {
        $listed = MediaTableMetadata::filterFields()[$source . '.' . $field]['static_values'] ?? null;
        $listed = is_array($listed) ? (array_is_list($listed) ? $listed : array_keys($listed)) : [];

        return in_array($operator, FilterValueCheck::VALUELESS_OPERATORS, true) ? [] : [Cast::toString($listed[0] ?? '1')];
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function file(string $kind, array $config): string
    {
        return json_encode(['version' => 1, 'preset_type' => $kind, 'name' => 'A preset', 'config' => $config], JSON_THROW_ON_ERROR);
    }
}
