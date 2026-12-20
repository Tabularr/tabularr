<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Config\Model\MediaKind;
use App\Core\Files\EpisodeTitles;

/**
 * A flat, pre-resolved token map for one file.
 *
 * Keys are simplified Sonarr ids (`seriestitle`, `qualityfull`) or `{group.field}` ids
 * (`title.title`). Values are already mapped to what the token prints. The scope is the
 * file's {@see MediaKind}, which decides the builder scope the dialog opens on and the
 * numbers whose absence skips the file. `$episodeTitles` are the titles of the episodes of a
 * file of two or more, which a rename hands to Long Name Handling with the name it writes.
 * `$episodes` are every episode the file holds, each as its season and its number, for a text a
 * person reads. No token prints them, because a file name spells only a run of episodes.
 *
 * @phpstan-type ContextValue bool|float|int|string|null
 */
final readonly class TemplateContext
{
    /**
     * @param array<string, ContextValue> $values
     * @param list<array{int|null, int}> $episodes
     */
    public function __construct(
        public array $values,
        public ?MediaKind $scope = null,
        public ?EpisodeTitles $episodeTitles = null,
        public array $episodes = [],
    ) {}

    /**
     * @param array<string, ContextValue> $values
     * @param list<array{int|null, int}> $episodes
     */
    public static function fromArray(array $values, ?MediaKind $scope = null, ?EpisodeTitles $episodeTitles = null, array $episodes = []): self
    {
        return new self($values, $scope, $episodeTitles, $episodes);
    }

    /**
     * The JSON shape the bulk-rename dialog embeds, keyed later by media_file_id.
     *
     * @return array{scope: string|null, values: array<string, ContextValue>}
     */
    public function toArray(): array
    {
        return [
            'scope'  => $this->scope?->value,
            'values' => $this->values,
        ];
    }

    public function hasValue(string $key): bool
    {
        $value = $this->lookup($key);
        if ($value === null || $value === false) {
            return false;
        }
        if (is_int($value) || is_float($value) || $value === true) {
            return true;
        }

        return trim((string) $value) !== '';
    }

    public function print(string $key): string
    {
        $value = $this->lookup($key);
        if ($value === null || $value === false) {
            return '';
        }
        if ($value === true) {
            return '1';
        }

        return trim((string) $value);
    }

    public function intOrNull(string $key): ?int
    {
        $value = $this->lookup($key);
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    /** @return ContextValue */
    private function lookup(string $key): bool|float|int|string|null
    {
        if (array_key_exists($key, $this->values)) {
            return self::scalarOrNull($this->values[$key]);
        }
        $simple = FilenameTemplateTokenTable::simplify($key);
        if ($simple !== $key && array_key_exists($simple, $this->values)) {
            return self::scalarOrNull($this->values[$simple]);
        }

        return null;
    }

    /** @param ContextValue $value */
    private static function scalarOrNull(bool|float|int|string|null $value): bool|float|int|string|null
    {
        return $value;
    }
}
