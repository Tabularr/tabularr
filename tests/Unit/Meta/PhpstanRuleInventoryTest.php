<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The custom PHPStan rules are only a standard if every place that describes them agrees.
 *
 * A rule has to be in four places to do anything: the class exists, `phpstan.neon`
 * registers it (an unregistered rule is dead code that still reads as a gate), a
 * `*RuleTest` pins its message and its fixtures, and `docs/CODING_STANDARDS.md`'s
 * index lists it. The index is where anyone looks to find out what is enforced.
 *
 * `CLAUDE.md` states the count too, in the paragraph that sends a reader to that index,
 * and it was not one of the four. It said 48 while the directory held 49, which is the
 * drift this class exists to stop, one file over.
 *
 * That index claimed to list exactly the classes in `tests/PHPStan/Rules/`. It was
 * checked by reading it, and by 2026-09 it had lost a row
 * (`NoBracketPrefixInLogMessageRule`) and its count was stale. A sentence in the doc
 * saying "verify it by listing the directory" does not fail a build. This test does.
 *
 * `EntryPointScope` and `SourceTree` are the two files here that are not rules. The first
 * recognizes an entry-point path, file-scope code under `web/` or `bin/`, for the three rules
 * that exempt one. The second places a file relative to the source folder.
 */
final class PhpstanRuleInventoryTest extends TestCase
{
    private const string RULES_DIR = __DIR__ . '/../../PHPStan/Rules';
    private const string RULE_TESTS_DIR = __DIR__ . '/../PHPStan';
    private const string NEON = __DIR__ . '/../../../phpstan.neon';
    private const string STANDARDS = __DIR__ . '/../../../docs/CODING_STANDARDS.md';
    private const string CLAUDE_MD = __DIR__ . '/../../../CLAUDE.md';

    /** Not rules. The helpers the rules share. */
    private const array HELPERS = ['EntryPointScope', 'SourceTree'];

    /** @return array<string, array{string}> */
    public static function ruleProvider(): array
    {
        $names = [];
        foreach ((array) glob(self::RULES_DIR . '/*.php') as $path) {
            $name = basename((string) $path, '.php');
            if (!\in_array($name, self::HELPERS, true)) {
                $names[$name] = [$name];
            }
        }

        self::assertNotSame([], $names, 'no rule classes found — has tests/PHPStan/Rules moved?');

        return $names;
    }

    #[DataProvider('ruleProvider')]
    public function testEveryRuleIsRegisteredInPhpstanNeon(string $rule): void
    {
        self::assertStringContainsString(
            'class: Tests\PHPStan\Rules\\' . $rule . "\n",
            self::read(self::NEON),
            sprintf(
                '%s is not registered in phpstan.neon, so it never runs — an unregistered rule '
                . 'is dead code that still reads as a gate to anyone who finds the class.',
                $rule,
            ),
        );
    }

    #[DataProvider('ruleProvider')]
    public function testEveryRuleHasItsOwnRuleTest(string $rule): void
    {
        $path = self::RULE_TESTS_DIR . '/' . $rule . 'Test.php';

        self::assertFileExists(
            $path,
            sprintf(
                'tests/Unit/PHPStan/%sTest.php is missing. Every rule ships with a test pinning '
                . 'its message and positive/negative fixtures under tests/PHPStan/data/ — a rule '
                . 'nobody has watched fire is evidence of nothing.',
                $rule,
            ),
        );
    }

    #[DataProvider('ruleProvider')]
    public function testEveryRuleHasARowInTheCodingStandardsIndex(string $rule): void
    {
        self::assertMatchesRegularExpression(
            '/^\| `' . preg_quote($rule, '/') . '` +\|/m',
            self::read(self::STANDARDS),
            sprintf(
                '%s has no row in the "Custom PHPStan rules index" table in '
                . 'docs/CODING_STANDARDS.md. That table is where anyone looks to find out what '
                . 'is enforced, and it declares itself the completeness check — a rule missing '
                . 'from it is a rule nobody knows exists.',
                $rule,
            ),
        );
    }

    /**
     * A row in the index says a rule exists, and the section above says what it is for. A
     * rule with a row alone is never met by someone reading the section their change touches.
     */
    #[DataProvider('ruleProvider')]
    public function testEveryRuleIsNamedInASectionAboveTheIndex(string $rule): void
    {
        $standards = self::read(self::STANDARDS);
        $indexAt = strpos($standards, "\n## Custom PHPStan rules index\n");
        self::assertNotFalse($indexAt, 'the "Custom PHPStan rules index" heading is missing.');

        self::assertStringContainsString(
            '`' . $rule . '`',
            substr($standards, 0, $indexAt),
            sprintf(
                '%s appears only in the rules index. Name it in the section of '
                . 'docs/CODING_STANDARDS.md that states the rule it enforces.',
                $rule,
            ),
        );
    }

    /**
     * The index also carries a count, and a stale one quietly contradicts the table it
     * introduces. It is asserted separately from the rows so a failure says which of the
     * two drifted.
     */
    public function testTheDocumentedRuleCountMatchesTheDirectory(): void
    {
        $standards = self::read(self::STANDARDS);

        $matched = preg_match(
            '/\((\d+) as of \d{4}-\d{2}; EntryPointScope and SourceTree are helpers/',
            $standards,
            $match,
        );

        self::assertSame(
            1,
            $matched,
            'the rules index no longer states a count in the "(N as of YYYY-MM; …)" form.',
        );

        self::assertSame(
            count(self::ruleProvider()),
            (int) ($match[1] ?? 0),
            'the rule count in docs/CODING_STANDARDS.md disagrees with tests/PHPStan/Rules/.',
        );
    }

    /**
     * `CLAUDE.md` states the same count, in the paragraph that sends a reader to the index.
     *
     * It is the first thing anybody reads in this repository, so a wrong number there is
     * read more often than the right one in the document it points at. It said 48 while the
     * directory held 49.
     */
    public function testTheCountInClaudeMdMatchesTheDirectory(): void
    {
        $matched = preg_match('/(\d+) custom PHPStan rules/', self::read(self::CLAUDE_MD), $match);

        self::assertSame(1, $matched, 'CLAUDE.md no longer states a custom PHPStan rule count.');
        self::assertSame(
            count(self::ruleProvider()),
            (int) ($match[1] ?? 0),
            'the rule count in CLAUDE.md disagrees with tests/PHPStan/Rules/.',
        );
    }

    /**
     * The other direction: a row for a rule that no longer exists sends the next reader
     * looking for a file that was deleted or renamed.
     */
    public function testTheIndexListsNoRuleThatDoesNotExist(): void
    {
        preg_match_all('/^\| `(\w+Rule)` +\|/m', self::read(self::STANDARDS), $matches);

        $documented = $matches[1];
        sort($documented);

        $actual = array_keys(self::ruleProvider());
        sort($actual);

        self::assertSame($actual, $documented);
    }

    private static function read(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertNotFalse($contents, 'could not read ' . $path);

        return $contents;
    }
}
