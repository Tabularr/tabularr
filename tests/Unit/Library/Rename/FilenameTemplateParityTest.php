<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Config\Model\MediaKind;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\FilenameTemplateTokenTable;
use App\Library\Rename\TemplateContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PHP half of the shared filename-template parity fixture.
 *
 * The JS half (tests/js/filename-template.test.js) runs the same
 * tests/Fixtures/filename-template-parity.json cases.
 */
final class FilenameTemplateParityTest extends TestCase
{
    /**
     * @param array<string, bool|float|int|string|null> $context
     */
    #[DataProvider('parityCases')]
    public function testRenderMatchesFixtureExpectation(
        string $template,
        ?string $scope,
        array $context,
        ?string $expected,
        ?string $skip,
    ): void {
        $kind = $scope === null ? null : MediaKind::from($scope);
        $rendered = FilenameTemplateEngine::render($template, TemplateContext::fromArray($context, $kind));
        if ($skip !== null) {
            self::assertTrue($rendered->isSkip());
            self::assertSame($skip, $rendered->skipReason);
            return;
        }
        self::assertFalse($rendered->isSkip());
        self::assertSame($expected, $rendered->stem);
    }

    public function testEveryCatalogTokenRendersFromACannedContext(): void
    {
        foreach (FilenameTemplateTokenTable::entries() as $row) {
            if ($row['unfillable']) {
                // Paired with a token that does resolve, because a template whose every
                // token came back empty is a skip rather than a name.
                $empty = FilenameTemplateEngine::render(
                    '{Series Title}{' . $row['token'] . '}',
                    TemplateContext::fromArray(['seriestitle' => 'X']),
                );
                self::assertFalse($empty->isSkip(), $row['token'] . ' skipped');
                self::assertSame('X', $empty->stem, $row['token'] . ' should render empty when unfillable, not stay literal');
                continue;
            }
            if ($row['key'] === 'customformat') {
                $template = '{Custom Format:X}';
                $context = TemplateContext::fromArray(['customformat:X' => 'X']);
                $expected = 'X';
            } elseif (in_array($row['key'], [...FilenameTemplateTokenTable::NUMBER_KEYS, 'seriesyear', 'releaseyear', 'tvdbid', 'tmdbid'], true)) {
                $template = '{' . $row['token'] . '}';
                $context = TemplateContext::fromArray([$row['key'] => 1]);
                $expected = '1';
            } else {
                $template = '{' . $row['token'] . '}';
                $context = TemplateContext::fromArray([$row['key'] => 'X']);
                $expected = 'X';
            }
            $rendered = FilenameTemplateEngine::render($template, $context);
            self::assertFalse($rendered->isSkip(), $row['token'] . ' skipped');
            self::assertSame($expected, $rendered->stem, $row['token'] . ' should print the canned value, not stay literal');
        }
    }

    /**
     * The fixture carries the token list so the JS half asserts the same set. Its own
     * KNOWN_KEYS drifting from this table is what leaves a token literal in the preview
     * and resolved in the worker.
     */
    public function testKnownKeysFixtureMatchesTheTokenTable(): void
    {
        self::assertSame(
            array_keys(FilenameTemplateTokenTable::byKey()),
            self::fixture()['known_keys'],
        );
    }

    /** The JS half blocks the same ids and columns, read from the fixture rather than restated. */
    public function testBlockedFieldsFixtureMatchesTheTokenTable(): void
    {
        self::assertSame(FilenameTemplateTokenTable::BLOCKED_FIELDS, self::fixture()['blocked_fields']);
        self::assertSame(FilenameTemplateTokenTable::BLOCKED_COLUMN_NAMES, self::fixture()['blocked_column_names']);
        self::assertSame(FilenameTemplateTokenTable::BLOCKED_ADDRESS_NAMES, self::fixture()['blocked_address_names']);
    }

    /** The JS half pads and requires the same keys, read from the fixture rather than restated. */
    public function testNumberAndRequiredKeysFixtureMatchesTheTokenTable(): void
    {
        $required = [];
        foreach (FilenameTemplateTokenTable::builderScopes() as $scope => $entry) {
            $required[$scope] = $entry['required'];
        }

        self::assertSame(FilenameTemplateTokenTable::NUMBER_KEYS, self::fixture()['number_keys']);
        self::assertSame($required, self::fixture()['required_by_scope']);
    }

    /**
     * docs/FILENAME_TEMPLATE_TOKENS.md is the human form of the catalog, and it says so.
     * A token added to the table and not to the doc leaves the doc quietly incomplete.
     */
    public function testEveryCatalogTokenHasADocRow(): void
    {
        $path = dirname(__DIR__, 3) . '/../docs/FILENAME_TEMPLATE_TOKENS.md';
        $doc = file_get_contents($path);
        self::assertIsString($doc, 'Could not read docs/FILENAME_TEMPLATE_TOKENS.md.');

        $missing = [];
        foreach (FilenameTemplateTokenTable::byKey() as $key => $row) {
            if (!str_contains($doc, '`' . $key . '`')) {
                $missing[] = $key;
            }
        }
        self::assertSame([], $missing, 'Catalog tokens with no row in docs/FILENAME_TEMPLATE_TOKENS.md.');
    }

    /**
     * @return iterable<string, array{string, ?string, array<string, bool|float|int|string|null>, ?string, ?string}>
     */
    public static function parityCases(): iterable
    {
        foreach (self::fixture()['cases'] as $case) {
            yield $case['name'] => [
                $case['template'],
                $case['scope'],
                $case['context'],
                $case['expected'],
                $case['skip'],
            ];
        }
    }

    /**
     * @return array{known_keys: list<string>, number_keys: list<string>, required_by_scope: array<string, list<string>>, blocked_fields: list<string>, blocked_column_names: list<string>, blocked_address_names: list<string>, cases: list<array{name: string, template: string, scope: string|null, context: array<string, bool|float|int|string|null>, expected: ?string, skip: ?string}>}
     */
    private static function fixture(): array
    {
        $path = dirname(__DIR__, 3) . '/Fixtures/filename-template-parity.json';
        $json = file_get_contents($path);
        self::assertIsString($json, 'Could not read the filename-template parity fixture.');
        /** @var array{known_keys: list<string>, number_keys: list<string>, required_by_scope: array<string, list<string>>, blocked_fields: list<string>, blocked_column_names: list<string>, blocked_address_names: list<string>, cases: list<array{name: string, template: string, scope: string|null, context: array<string, bool|float|int|string|null>, expected: ?string, skip: ?string}>} $data */
        $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);

        return $data;
    }
}
