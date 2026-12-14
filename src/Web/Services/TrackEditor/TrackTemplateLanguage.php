<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\Cast;
use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Web\Repositories\PresetTemplateRepository;

/**
 * Writes a track template for a language other than English.
 *
 * The shipped templates name English, and this swaps it in the name, the description, the
 * keywords, and every language of the recipe. A recipe lists `enm`, Middle English, beside `en`,
 * because some release writers tag English tracks with it, so `enm` takes the other language
 * too and a list keeps that language once. A template that names no English, and one that
 * already names the other language, stay as they are, because neither has a place for it.
 *
 * @phpstan-import-type Template from PresetTemplateRepository
 */
final class TrackTemplateLanguage
{
    /** The language the shipped templates are written for. */
    public const string CODE = 'en';
    public const string NAME = 'English';

    /** The code the shipped templates list beside {@see CODE}, Middle English, which some release writers tag English tracks with. */
    public const string BESIDE_CODE = 'enm';

    /** The condition fields of a custom rule whose value is a language. */
    private const array LANGUAGE_FIELDS = ['language', 'file_original_language'];

    /**
     * @param Template $template
     * @return Template
     */
    public static function in(array $template, string $code, string $name): array
    {
        $recipe = Cast::toStringKeyedArray($template['config']);
        $found = self::languages($recipe);
        if ($code === self::CODE || !in_array(self::CODE, $found, true) || in_array($code, $found, true)) {
            return $template;
        }
        $write = static fn(string $text): string => (string) preg_replace(
            ['/\b' . self::NAME . '\b/', '/\b' . strtolower(self::NAME) . '\b/'],
            [addcslashes($name, '\\$'), addcslashes(mb_strtolower($name), '\\$')],
            $text,
        );

        return [
            'id'          => $template['id'],
            'name'        => $write($template['name']),
            'category'    => $template['category'],
            'description' => $write($template['description']),
            'keywords'    => array_map($write, $template['keywords']),
            'preset_type' => $template['preset_type'],
            'config'      => self::mapLanguages($recipe, static fn(mixed $value): mixed => $value === self::CODE || $value === self::BESIDE_CODE ? $code : $value),
        ];
    }

    /**
     * Every language a recipe names, `original` included.
     *
     * @param array<string, mixed> $recipe
     * @return list<string>
     */
    public static function languages(array $recipe): array
    {
        $found = [];
        self::mapLanguages($recipe, static function (mixed $value) use (&$found): mixed {
            if (is_string($value)) {
                $found[] = $value;
            }

            return $value;
        });

        return $found;
    }

    /**
     * The recipe with every language it names passed through `$map`.
     *
     * @param array<string, mixed> $recipe
     * @param \Closure(mixed): mixed $map
     * @return array<string, mixed>
     */
    private static function mapLanguages(array $recipe, \Closure $map): array
    {
        foreach (TrackPresetFormMapper::KINDS as $kind) {
            if (is_array($recipe[$kind] ?? null)) {
                $recipe[$kind] = self::mapType(Cast::toStringKeyedArray($recipe[$kind]), $map);
            }
        }
        if (is_array($recipe['custom_rules'] ?? null)) {
            $recipe['custom_rules'] = array_map(
                static fn(mixed $rule): mixed => is_array($rule) ? self::mapRule(Cast::toStringKeyedArray($rule), $map) : $rule,
                $recipe['custom_rules'],
            );
        }

        return $recipe;
    }

    /**
     * @param array<string, mixed> $type the settings of one track type
     * @param \Closure(mixed): mixed $map
     * @return array<string, mixed>
     */
    private static function mapType(array $type, \Closure $map): array
    {
        if (is_array($type['keep'] ?? null) && is_array($type['keep']['languages'] ?? null)) {
            $type['keep']['languages'] = self::mapList($type['keep']['languages'], $map);
        }
        if (is_array($type['order'] ?? null) && is_array($type['order']['rules'] ?? null)) {
            $type['order']['rules'] = array_map(static function (mixed $rule) use ($map): mixed {
                if (is_array($rule) && ($rule['by'] ?? '') === SortCriterion::Language->value && is_array($rule['values'] ?? null)) {
                    $rule['values'] = self::mapList($rule['values'], $map);
                }

                return $rule;
            }, $type['order']['rules']);
        }
        foreach (['default', 'missing_language'] as $setting) {
            if (is_array($type[$setting] ?? null) && isset($type[$setting]['language'])) {
                $type[$setting]['language'] = $map($type[$setting]['language']);
            }
        }

        return $type;
    }

    /**
     * A list of languages passed through `$map`, with each language once, so `en` and `enm` that
     * both take one language leave it once in their place.
     *
     * @param array<array-key, mixed> $list
     * @param \Closure(mixed): mixed $map
     * @return list<mixed>
     */
    private static function mapList(array $list, \Closure $map): array
    {
        $mapped = [];
        foreach ($list as $value) {
            $value = $map($value);
            if (!in_array($value, $mapped, true)) {
                $mapped[] = $value;
            }
        }

        return $mapped;
    }

    /**
     * @param array<string, mixed> $rule
     * @param \Closure(mixed): mixed $map
     * @return array<string, mixed>
     */
    private static function mapRule(array $rule, \Closure $map): array
    {
        $rule['match'] = self::mapConditions($rule['match'] ?? [], $map);
        if (is_array($rule['edits'] ?? null) && is_array($rule['edits']['language'] ?? null) && isset($rule['edits']['language']['value'])) {
            $rule['edits']['language']['value'] = $map($rule['edits']['language']['value']);
        }

        return $rule;
    }

    /** @param \Closure(mixed): mixed $map */
    private static function mapConditions(mixed $node, \Closure $map): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (is_array($node['children'] ?? null)) {
            $node['children'] = array_map(static fn(mixed $child): mixed => self::mapConditions($child, $map), $node['children']);

            return $node;
        }
        $comparesAField = str_ends_with(Cast::toString($node['operator'] ?? ''), '_field');
        if (in_array($node['field'] ?? '', self::LANGUAGE_FIELDS, true) && isset($node['value']) && !$comparesAField) {
            $node['value'] = is_array($node['value']) ? array_map($map, $node['value']) : $map($node['value']);
        }

        return $node;
    }
}
