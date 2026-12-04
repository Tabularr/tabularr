<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The names each task option's description and warning mention, which the Run Task dialog sets in
 * semibold through `optionNameHtml()`, as a Settings description sets its names through
 * {@see OptionName}.
 *
 * A name is the label of another option of the same task, a choice of the option itself, or a
 * choice of two or more words of another option. A one-word choice of another option, such as ASS
 * or TVDB, is left out, because the same word in a description is usually the format or the
 * service rather than the choice. A name counts only as whole words in its own capitals, and the
 * longest comes first, so the browser marks "Merge Duplicates Only" before "Merge Duplicates".
 */
final class TaskOptionNames
{
    /**
     * The schema with `names` added to each field whose texts mention a name, in the order the
     * browser marks them.
     *
     * @param list<mixed> $schema
     * @return list<mixed>
     */
    public static function marked(array $schema): array
    {
        $labels = [];
        foreach ($schema as $field) {
            if (is_array($field) && is_string($field['label'] ?? null) && $field['label'] !== '') {
                $labels[] = $field['label'];
            }
        }

        foreach ($schema as $index => $field) {
            if (!is_array($field)) {
                continue;
            }
            $text = trim((is_string($field['description'] ?? null) ? $field['description'] : '') . "\n" . (is_string($field['warning'] ?? null) ? $field['warning'] : ''));
            if ($text === '') {
                continue;
            }
            $own = is_string($field['label'] ?? null) ? $field['label'] : '';
            $candidates = [...array_filter($labels, static fn(string $label): bool => $label !== $own), ...self::choices($field)];
            foreach ($schema as $other) {
                if ($other !== $field && is_array($other)) {
                    $candidates = [...$candidates, ...array_filter(self::choices($other), static fn(string $choice): bool => str_contains($choice, ' '))];
                }
            }
            $names = array_values(array_filter(
                array_unique($candidates),
                static fn(string $name): bool => $name !== $own && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u', $text) === 1,
            ));
            if ($names === []) {
                continue;
            }
            usort($names, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $field['names'] = $names;
            $schema[$index] = $field;
        }

        return $schema;
    }

    /**
     * The labels of a field's choices, which are either strings or `value` and `label` pairs.
     *
     * @param array<array-key, mixed> $field
     * @return list<string>
     */
    private static function choices(array $field): array
    {
        $choices = [];
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $choice) {
            $label = is_array($choice) ? ($choice['label'] ?? null) : $choice;
            if (is_string($label) && trim($label) !== '') {
                $choices[] = $label;
            }
        }

        return $choices;
    }
}
