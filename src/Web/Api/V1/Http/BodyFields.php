<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

/**
 * Reads the typed fields of a v1 write body, and collects one `FieldError` per field that
 * has the wrong type, so a caller learns every bad field from one answer.
 *
 * Each reader answers null for an absent field, and for a field of the wrong type after
 * recording its error. {@see has()} and {@see isNull()} tell an absent field from an
 * explicit `null`, which a JSON Merge Patch reads as "clear this field".
 */
final class BodyFields
{
    /** @var list<FieldError> */
    private array $errors = [];

    /** @param array<string, mixed> $body */
    public function __construct(private readonly array $body) {}

    public function has(string $field): bool
    {
        return array_key_exists($field, $this->body);
    }

    public function isNull(string $field): bool
    {
        return $this->has($field) && $this->body[$field] === null;
    }

    /** Records `required` for a field the body leaves out or sends as null. */
    public function require(string $field): void
    {
        if (!$this->has($field) || $this->body[$field] === null) {
            $this->errors[] = new FieldError('/' . $field, 'required', sprintf('%s is required.', $field));
        }
    }

    /** A string, or null when the field is absent or null. */
    public function string(string $field): ?string
    {
        $value = $this->body[$field] ?? null;
        if ($value === null || is_string($value)) {
            return $value;
        }

        return $this->invalid($field, sprintf('%s is a string.', $field));
    }

    /**
     * One of `$values`, or null when the field is absent or null.
     *
     * @param non-empty-list<string> $values
     */
    public function oneOf(string $field, array $values): ?string
    {
        $value = $this->body[$field] ?? null;
        if ($value === null || (is_string($value) && in_array($value, $values, true))) {
            return $value;
        }

        return $this->invalid($field, sprintf('%s takes %s.', $field, implode(', ', $values)));
    }

    public function bool(string $field): ?bool
    {
        $value = $this->body[$field] ?? null;
        if ($value === null || is_bool($value)) {
            return $value;
        }

        return $this->invalid($field, sprintf('%s is true or false.', $field));
    }

    /** A row id, a whole number above zero. */
    public function positiveInt(string $field): ?int
    {
        $value = $this->body[$field] ?? null;
        if ($value === null || (is_int($value) && $value > 0)) {
            return $value;
        }

        return $this->invalid($field, sprintf('%s is a whole number above zero.', $field));
    }

    /**
     * A list of row ids, in the order sent and without repeats.
     *
     * @return list<int>|null
     */
    public function positiveIntList(string $field): ?array
    {
        $value = $this->body[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return $this->invalid($field, sprintf('%s is a list of IDs.', $field));
        }
        $ids = [];
        foreach ($value as $item) {
            if (!is_int($item) || $item < 1) {
                return $this->invalid($field, sprintf('%s is a list of IDs, each a whole number above zero.', $field));
            }
            $ids[] = $item;
        }

        return array_values(array_unique($ids));
    }

    /**
     * A list of strings, in the order sent and without repeats.
     *
     * @return list<string>|null
     */
    public function stringList(string $field): ?array
    {
        $value = $this->body[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return $this->invalid($field, sprintf('%s is a list of strings.', $field));
        }
        $strings = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                return $this->invalid($field, sprintf('%s is a list of strings.', $field));
            }
            $strings[] = $item;
        }

        return array_values(array_unique($strings));
    }

    /**
     * A JSON object. An empty array counts, because JSON `{}` decodes to one.
     *
     * @return array<string, mixed>|null
     */
    public function object(string $field): ?array
    {
        $value = $this->body[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return $this->invalid($field, sprintf('%s is an object.', $field));
        }
        $object = [];
        foreach ($value as $key => $item) {
            $object[(string) $key] = $item;
        }

        return $object;
    }

    /** The `validation_failed` problem naming every bad field, or null when every field read. */
    public function problem(): ?Problem
    {
        if ($this->errors === []) {
            return null;
        }

        return new Problem(ErrorCode::ValidationFailed, $this->errors[0]->message, $this->errors);
    }

    private function invalid(string $field, string $message): null
    {
        $this->errors[] = new FieldError('/' . $field, 'invalid', $message);

        return null;
    }
}
