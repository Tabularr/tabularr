<?php

declare(strict_types=1);

namespace Site\Api;

/**
 * The condition keys a search takes, read from `x-condition-keys` of the API description's
 * `ConditionKey` schema, in the description's order.
 *
 * @phpstan-type ConditionKeyArray array{key: string, kind: string, operators: list<string>, perTrack: bool, compareTo: bool, choices: list<string>}
 */
final readonly class ConditionKeys
{
    /**
     * @param list<ConditionKeyArray> $keys
     */
    public function __construct(
        public array $keys,
    ) {}

    /**
     * The keys of a description, or none when it is not JSON or lists none.
     */
    public static function fromJson(string $json): self
    {
        $list = json_decode($json, true);
        foreach (['components', 'schemas', 'ConditionKey', 'x-condition-keys'] as $part) {
            $list = is_array($list) ? ($list[$part] ?? null) : null;
        }
        if (!is_array($list)) {
            return new self([]);
        }

        $keys = [];
        foreach ($list as $key => $entry) {
            if (!is_string($key) || !is_array($entry)) {
                continue;
            }
            $keys[] = [
                'key'       => $key,
                'kind'      => is_string($entry['kind'] ?? null) ? $entry['kind'] : '',
                'operators' => self::strings($entry['operators'] ?? []),
                'perTrack'  => ($entry['perTrack'] ?? false) === true,
                'compareTo' => ($entry['compareTo'] ?? false) === true,
                'choices'   => self::strings($entry['choices'] ?? []),
            ];
        }

        return new self($keys);
    }

    /**
     * The keys of the description in a file, or none when the file cannot be read.
     */
    public static function fromFile(string $file): self
    {
        $json = is_file($file) ? file_get_contents($file) : false;

        return self::fromJson($json === false ? '' : $json);
    }

    /**
     * The keys by their source, the part of the key before the dot, in the order the sources
     * first appear.
     *
     * @return array<string, list<ConditionKeyArray>>
     */
    public function bySource(): array
    {
        $sources = [];
        foreach ($this->keys as $key) {
            $sources[strstr($key['key'], '.', true) ?: $key['key']][] = $key;
        }

        return $sources;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }
}
