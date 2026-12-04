<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Library\Rename\FilenameTemplateTokenTable;
use PHPUnit\Framework\TestCase;
use Site\Api\ConditionKeys;

/**
 * Holds the manual's Reference pages to what the app accepts: Filename tokens to the rename
 * engine's token table, and the written parts of Filter conditions to the API description.
 */
final class ReferencePagesTest extends TestCase
{
    private const string REFERENCE = __DIR__ . '/../../../site/content/manual/reference';

    private const string SPEC = __DIR__ . '/../../../api/openapi.json';

    public function testFilenameTokensNamesEveryTokenTheEngineFillsAndNoOther(): void
    {
        $page = self::read('filename-tokens.md');
        preg_match_all('/`\{([A-Za-z][A-Za-z0-9 ._-]*)(?::[^`{}]*)?\}`/', $page, $written);
        $named = array_unique(array_map(FilenameTemplateTokenTable::simplify(...), $written[1]));

        $missing = array_diff(array_keys(FilenameTemplateTokenTable::byKey()), $named);
        self::assertSame([], array_values($missing), 'Filename tokens leaves out a token the engine fills.');

        preg_match_all('/^\| ((?:`\{[^`{}]+\}`(?:, )?)+) \|/m', $page, $cells);
        preg_match_all('/`\{([^`{}]+)\}`/', implode(' ', $cells[1]), $rows);
        self::assertNotEmpty($rows[1]);
        foreach ($rows[1] as $token) {
            $name = explode(':', $token)[0];
            self::assertTrue(
                FilenameTemplateTokenTable::isKnown($name) || preg_match('/^[a-z_]+\.[a-z_]+$/', $name) === 1,
                sprintf('Filename tokens lists {%s}, which the engine does not know.', $token),
            );
        }
    }

    public function testFilenameTokensShowsEveryTokenThePickerInsertsAsItInsertsIt(): void
    {
        $page = self::read('filename-tokens.md');
        foreach (FilenameTemplateTokenTable::builderScopes() as $scope) {
            foreach ($scope['categories'] as $category) {
                foreach ($category['rows'] as $row) {
                    self::assertStringContainsString('`{' . $row['insert'] . '}`', $page, 'Filename tokens leaves out a token the picker inserts.');
                }
            }
        }
    }

    public function testFilterConditionsNamesEveryKindOperatorAndSourceTheDescriptionHas(): void
    {
        $page = self::read('filter-conditions.md');
        $keys = ConditionKeys::fromFile(self::SPEC);
        self::assertNotSame([], $keys->keys);

        foreach (array_unique(array_column($keys->keys, 'kind')) as $kind) {
            self::assertStringContainsString('| `' . $kind . '` |', $page, sprintf('Kinds of value leaves out %s.', $kind));
        }
        $operators = self::operators();
        self::assertNotSame([], $operators);
        foreach ($operators as $operator) {
            self::assertStringContainsString('| `' . $operator . '` |', $page, sprintf('Operators leaves out %s.', $operator));
        }

        preg_match_all('/`([a-z]+_?)`/', (string) strstr((string) strstr($page, '## Keys'), '## Operators', true), $prefixes);
        foreach (array_keys($keys->bySource()) as $source) {
            $named = array_filter($prefixes[1], static fn(string $prefix): bool => $prefix === $source || (str_ends_with($prefix, '_') && str_starts_with($source, $prefix)));
            self::assertNotSame([], $named, sprintf('Keys names no builder source for %s.', $source));
        }
    }

    /**
     * The operators the description's `Condition` schema takes.
     *
     * @return list<string>
     */
    private static function operators(): array
    {
        $node = json_decode((string) file_get_contents(self::SPEC), true);
        foreach (['components', 'schemas', 'Condition', 'properties', 'operator', 'enum'] as $part) {
            $node = is_array($node) ? ($node[$part] ?? null) : null;
        }

        return is_array($node) ? array_values(array_filter($node, is_string(...))) : [];
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(self::REFERENCE . '/' . $file);
    }
}
