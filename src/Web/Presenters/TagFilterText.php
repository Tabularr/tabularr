<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * Words a tag filter for a sentence, such as "name starts with -" or "titles less than 5".
 *
 * It reads the saved row shape of a sync filter and a group join filter, field, operator and
 * value, and returns HTML with each value escaped in a `code` element. A row it does not know
 * is left out rather than guessed at.
 */
final class TagFilterText
{
    private const array PHRASES = [
        'name' => [
            'is' => 'name is',
            'contains' => 'name contains',
            'starts_with' => 'name starts with',
            'ends_with' => 'name ends with',
            'matches' => 'name matches',
        ],
        'titles' => [
            'less_than' => 'titles less than',
            'more_than' => 'titles more than',
        ],
    ];

    /** One filter row as HTML, or an empty string for a row it cannot word. */
    public static function html(mixed $filter): string
    {
        if (!is_array($filter)) {
            return '';
        }
        $field = $filter['field'] ?? null;
        $operator = $filter['operator'] ?? null;
        $value = $filter['value'] ?? null;
        if (!is_string($field) || !is_string($operator) || !isset(self::PHRASES[$field][$operator])) {
            return '';
        }
        if ($field === 'titles') {
            return is_int($value) || (is_string($value) && ctype_digit($value))
                ? self::PHRASES[$field][$operator] . ' ' . CountFormatter::format((int) $value)
                : '';
        }
        if (!is_string($value) || $value === '') {
            return '';
        }

        return self::PHRASES[$field][$operator] . ' <code class="code-token">'
            . ViewEscape::escape($value) . '</code>';
    }

    /**
     * Saved filter rows as one clause, joined by "or" because any one of them matches.
     *
     * @param array<int|string, mixed> $filters
     */
    public static function anyHtml(array $filters): string
    {
        $parts = [];
        foreach ($filters as $filter) {
            $part = self::html($filter);
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return implode(' or ', $parts);
    }

}
