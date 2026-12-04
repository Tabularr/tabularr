<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Web\Http\Request;

/**
 * The `sort` a v1 collection request asked for, such as `sort=-addedAt,name`.
 *
 * Each collection names the fields it sorts by, and a leading `-` sorts that field
 * descending. A field outside the list is refused rather than ignored.
 */
final readonly class SortSpec
{
    /** @param non-empty-list<array{field: string, descending: bool}> $terms */
    public function __construct(public array $terms) {}

    /**
     * @param non-empty-list<string> $allowed
     * @param string $default The sort used when the request names none, in the same syntax.
     */
    public static function fromRequest(Request $request, array $allowed, string $default): self|Problem
    {
        $raw = $request->getStringQueryOrNull('sort') ?? $default;
        $terms = [];
        foreach (explode(',', $raw) as $term) {
            $term = trim($term);
            $descending = str_starts_with($term, '-');
            $field = $descending ? substr($term, 1) : $term;
            if (!in_array($field, $allowed, true)) {
                return Problem::invalidField('sort', 'unknown_field', sprintf('sort takes %s, each optionally led by -.', implode(', ', $allowed)));
            }
            foreach ($terms as $existing) {
                if ($existing['field'] === $field) {
                    return Problem::invalidField('sort', 'repeated_field', sprintf('sort names %s twice.', $field));
                }
            }
            $terms[] = ['field' => $field, 'descending' => $descending];
        }

        return new self($terms);
    }
}
