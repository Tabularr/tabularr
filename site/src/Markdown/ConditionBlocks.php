<?php

declare(strict_types=1);

namespace Site\Markdown;

use Site\Api\ConditionKeys;

/**
 * Expands `<!-- conditions:keys -->` into a table of every condition key the API description
 * lists, one `###` section per source, before the page is parsed.
 *
 * The app's help build passes no keys, because a package copies no API description into it,
 * so there the block says where the list is instead. A block inside a fenced code block is
 * left as written, and GitHub's preview hides the comment.
 *
 * @phpstan-import-type ConditionKeyArray from ConditionKeys
 */
final readonly class ConditionBlocks
{
    /** The blocks a page may place, each with what it renders. */
    public const array NAMES = [
        'keys' => 'Every condition key by its source, with its value, operators, tracks and comparison',
    ];

    /** A placed block: the whole line and its name. */
    public const string PATTERN = '/^<!--\s*conditions:([a-z-]+)\s*-->$/';

    /** What the block says where the keys are not passed, as in the app's help. */
    public const string ELSEWHERE = 'The website\'s copy of this page lists every condition key. Tabularr serves the same list in its API description at `/api/v1/openapi.json`, under `x-condition-keys` of the `ConditionKey` schema.';

    public function __construct(
        private ?ConditionKeys $keys,
    ) {}

    /**
     * The page's Markdown with every block expanded, and a problem for each block that names
     * no block, or that has no key to list.
     *
     * @return array{markdown: string, problems: list<string>}
     */
    public function expand(string $markdown): array
    {
        $lines    = explode("\n", $markdown);
        $fence    = null;
        $problems = [];
        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if (preg_match('/^(`{3,}|~{3,})/', $trimmed, $open) === 1) {
                if ($fence === null) {
                    $fence = $open[1][0];
                } elseif ($trimmed[0] === $fence) {
                    $fence = null;
                }
                continue;
            }
            if ($fence !== null || preg_match(self::PATTERN, $trimmed, $m) !== 1) {
                continue;
            }

            if (!isset(self::NAMES[$m[1]])) {
                $problems[]    = 'places the block conditions:' . $m[1] . ', and the site has ' . implode(', ', array_keys(self::NAMES));
                $lines[$index] = '';
                continue;
            }
            if ($this->keys === null) {
                $lines[$index] = "\n" . self::ELSEWHERE . "\n";
                continue;
            }
            if ($this->keys->keys === []) {
                $problems[]    = 'places conditions:' . $m[1] . ', and the API description lists no condition key';
                $lines[$index] = '';
                continue;
            }
            $lines[$index] = "\n" . $this->keyTables($this->keys) . "\n";
        }

        return ['markdown' => implode("\n", $lines), 'problems' => $problems];
    }

    private function keyTables(ConditionKeys $keys): string
    {
        $sections = [];
        foreach ($keys->bySource() as $source => $rows) {
            $lines = ['### `' . $source . '`', '', '| Key | Value | Operators | Also |', '|---|---|---|---|'];
            foreach ($rows as $row) {
                $lines[] = '| `' . $row['key'] . '` | ' . self::value($row) . ' | ' . self::codes($row['operators']) . ' | ' . self::also($row) . ' |';
            }
            $sections[] = implode("\n", $lines);
        }

        return implode("\n\n", $sections);
    }

    /**
     * The kind of value, and the values a `choice` key takes.
     *
     * @param ConditionKeyArray $row
     */
    private static function value(array $row): string
    {
        $kind = '`' . $row['kind'] . '`';

        return $row['choices'] === [] ? $kind : $kind . ', one of ' . self::codes($row['choices']);
    }

    /**
     * Whether a key names a track and whether it compares with another key.
     *
     * @param ConditionKeyArray $row
     */
    private static function also(array $row): string
    {
        $also = [];
        if ($row['perTrack']) {
            $also[] = 'A track';
        }
        if ($row['compareTo']) {
            $also[] = 'Another field';
        }

        return implode(', ', $also);
    }

    /**
     * @param list<string> $values
     */
    private static function codes(array $values): string
    {
        return implode(', ', array_map(static fn(string $value): string => '`' . str_replace(['|', '`'], ['\\|', ''], $value) . '`', $values));
    }
}
