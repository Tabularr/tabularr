<?php

declare(strict_types=1);

namespace PresetSite\Drawer;

use App\Core\Utils\Cast;
use App\Core\Utils\StoredColor;
use App\Library\TitleTags\TagSets\TagSet;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Presets\ImportedPreset;
use App\MediaTable\Presets\StyleDisplay;
use App\MediaTable\Presets\StyleIcon;
use PresetSite\Text\TextRules;

/**
 * What the site asks of a preset beyond what Tabularr's own Import does, since strangers see it.
 *
 * Its icons come with Tabularr, so no picture of a company is among them and no visitor's browser asks
 * another host. Its colors can be seen. Its texts are plain.
 */
final readonly class SiteRules
{
    /** A color without a see-through part, which could hide a file's name. */
    private const string HEX = '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/iD';

    private const array COLORS = ['iconColor', 'borderColor', 'fillColor', 'textColor'];

    /**
     * @param list<string> $icons The names of Tabularr's own solid icons.
     */
    public function __construct(
        private array $icons,
    ) {}

    /**
     * Each problem as a sentence that names the place.
     *
     * @return list<string>
     */
    public function problems(ImportedPreset $preset): array
    {
        $problems = self::text($preset->name, 'The name');
        array_push($problems, ...match ($preset->kind) {
            'column' => self::columns($preset->config),
            'filter' => self::rules(Cast::toList($preset->config['rules'] ?? null), 'Rule'),
            default  => $this->styles(Cast::toList($preset->config['styles'] ?? null)),
        });
        // A text at a place the rules above do not know.
        if ($problems === []) {
            $problems = self::anyText($preset->config);
        }

        return $problems;
    }

    /**
     * What the site asks of a tag set beyond what the app's reader does: plain texts everywhere, icons
     * that come with Tabularr, and colors of Tabularr's own or HEX. The reader already refused a set
     * that carries a connection, a link, a send, a safety policy, or a library.
     *
     * @return list<string>
     */
    public function tagSetProblems(TagSet $set): array
    {
        $problems = self::text($set->name, 'The name');
        foreach ($set->groups as $position => $group) {
            $label = 'Group ' . ($position + 1);
            array_push($problems, ...self::text($group->name, $label), ...$this->tagLook($group->color, $group->icon, $label));
        }
        foreach ($set->tags as $position => $tag) {
            $label = 'Tag ' . ($position + 1);
            array_push($problems, ...self::text($tag->label, $label), ...self::text($tag->description, $label . ': the description'), ...$this->tagLook($tag->color, $tag->icon, $label));
        }
        foreach ($set->rules as $position => $rule) {
            $label = 'Rule ' . ($position + 1);
            array_push($problems, ...self::text($rule->name, $label), ...self::text($rule->description, $label . ': the description'), ...self::rules($rule->conditions, $label . ', condition'));
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function tagLook(?string $color, ?string $icon, string $label): array
    {
        $problems = $icon === null ? [] : $this->icon($icon, $label);
        if ($color !== null && !self::isColor($color)) {
            $problems[] = $label . ': ' . self::quoted($color) . ' is not taken as a color. Use one of Tabularr’s own colors or a HEX value such as #ff8800.';
        }

        return $problems;
    }

    /**
     * The problems of every text the config holds.
     *
     * @return list<string>
     */
    private static function anyText(mixed $part): array
    {
        if (is_array($part)) {
            return array_merge([], ...array_values(array_map(self::anyText(...), $part)));
        }

        return is_string($part) ? self::text($part, 'The part ' . self::quoted($part)) : [];
    }

    /**
     * @param array<array-key, mixed> $columns
     * @return list<string>
     */
    private static function columns(array $columns): array
    {
        $problems = [];
        foreach (array_values($columns) as $position => $column) {
            $column = Cast::toStringKeyedArray($column);
            array_push($problems, ...self::text(Cast::toString($column['label'] ?? ''), 'The name of column ' . ($position + 1)), ...self::field(explode('.', Cast::toString($column['key'] ?? ''))[0]));
        }

        return $problems;
    }

    /**
     * @param array<array-key, mixed> $rules
     * @return list<string>
     */
    private static function rules(array $rules, string $label): array
    {
        $problems = [];
        foreach (array_values($rules) as $position => $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            array_push($problems, ...self::values($rule['values'] ?? null, $label . ' ' . ($position + 1)), ...self::field(Cast::toString($rule['source'] ?? '')));
        }

        return $problems;
    }

    /**
     * @param array<array-key, mixed> $styles
     * @return list<string>
     */
    private function styles(array $styles): array
    {
        $problems = [];
        foreach (array_values($styles) as $position => $style) {
            $style      = Cast::toStringKeyedArray($style);
            $label      = 'Style ' . ($position + 1);
            $decoration = Cast::toStringKeyedArray($style['decoration'] ?? null);
            $display    = Cast::toStringKeyedArray($decoration[StyleDisplay::KEY] ?? null);
            $colors     = [...array_map(static fn(string $key): mixed => $decoration[$key] ?? '', self::COLORS), $display['color'] ?? '', ...Cast::toList($display['scale'] ?? null)];
            array_push(
                $problems,
                ...self::values($style['values'] ?? null, $label),
                ...self::rules(Cast::toList($style['when'] ?? null), $label . ', Only When rule'),
                ...$this->icon(Cast::toString($decoration['icon'] ?? ''), $label),
                ...self::text(Cast::toString($display['from'] ?? ''), $label . ': From'),
                ...self::text(Cast::toString($display['to'] ?? ''), $label . ': To'),
            );
            foreach ($colors as $color) {
                $color = Cast::toString($color);
                if ($color !== '' && !self::isColor($color)) {
                    $problems[] = $label . ': ' . self::quoted($color) . ' is not taken as a color. Use one of Tabularr’s own colors or a HEX value such as #ff8800.';
                }
            }
            foreach (Cast::toList($style['columns'] ?? null) as $column) {
                array_push($problems, ...self::field(Cast::toString(Cast::toStringKeyedArray($column)['source'] ?? '')));
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function values(mixed $values, string $label): array
    {
        $problems = [];
        foreach (Cast::toList($values) as $value) {
            array_push($problems, ...self::text(Cast::toString($value), $label . ': the value ' . self::quoted(Cast::toString($value))));
        }

        return $problems;
    }

    /**
     * A task's results are columns of one run, which no page here has.
     *
     * @return list<string>
     */
    private static function field(string $source): array
    {
        return $source === TaskResultFields::SOURCE ? ['It names a column of a task’s results, which only that run can show.'] : [];
    }

    /**
     * @return list<string>
     */
    private static function text(string $text, string $label): array
    {
        $problem = TextRules::problem($text);

        return $problem === null ? [] : ["{$label} {$problem}."];
    }

    /**
     * @return list<string>
     */
    private function icon(string $icon, string $label): array
    {
        if ($icon === '' || in_array($icon, StyleIcon::AUTOMATIC, true) || (str_starts_with($icon, 'utf:') && TextRules::problem(substr($icon, 4)) === null)) {
            return [];
        }
        $solid = StyleIcon::fontAwesome($icon);
        if ($solid !== null && in_array($solid['class'], $this->icons, true) && ($solid['color'] === '' || self::isColor($solid['color']))) {
            return [];
        }

        return [$label . ': the icon ' . self::quoted($icon) . ' does not come with Tabularr. Icons from an online catalog or a logo set are not taken.'];
    }

    private static function isColor(string $color): bool
    {
        return in_array($color, StoredColor::PALETTE, true) || in_array($color, StoredColor::THEME_TOKENS, true) || preg_match(self::HEX, $color) === 1;
    }

    private static function quoted(string $text): string
    {
        return '“' . mb_substr($text, 0, 40, 'UTF-8') . '”';
    }
}
