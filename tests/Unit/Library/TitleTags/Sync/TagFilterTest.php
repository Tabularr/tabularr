<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Core\Utils\NameMark;
use App\Library\TitleTags\Sync\TagFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Name and title filters preserve their operators and reject unsafe patterns. */
final class TagFilterTest extends TestCase
{
    /** @return array<string, array{string, string, string|int, string, int, bool}> */
    public static function operatorCases(): array
    {
        return [
            'name is' => ['name', 'is', 'nf', 'NF', 4, true],
            'name contains' => ['name', 'contains', 'DL', 'dont-dl-x265', 4, true],
            'name starts with' => ['name', 'starts_with', 'UP', 'upgradinatorr_upgrade', 4, true],
            'name ends with' => ['name', 'ends_with', 'UPGRADE', 'upgradinatorr_upgrade', 4, true],
            'name matches' => ['name', 'matches', '^dont[-_]dl', 'DONT-DL-X265', 4, true],
            'titles less than' => ['titles', 'less_than', 5, 'nf', 4, true],
            'titles more than' => ['titles', 'more_than', '5', 'nf', 6, true],
            'titles less than boundary' => ['titles', 'less_than', 5, 'nf', 5, false],
            'titles more than boundary' => ['titles', 'more_than', 5, 'nf', 5, false],
            'name keeps separators distinct' => ['name', 'is', 'waiting_for_subs', 'waiting-for-subs', 2, false],
        ];
    }

    #[DataProvider('operatorCases')]
    public function testEveryOperator(
        string $field,
        string $operator,
        string|int $value,
        string $name,
        int $titles,
        bool $expected,
    ): void {
        $parsed = TagFilter::fromArray(compact('field', 'operator', 'value'));
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());

        $matched = $parsed->getValue()->matches($name, $titles);
        self::assertTrue($matched->isSuccess(), $matched->getMessage());
        self::assertSame($expected, $matched->getValue());
    }

    public function testRegexTreatsSlashAsTextAndMatchesUnicodeIgnoringCase(): void
    {
        $parsed = TagFilter::fromArray(['field' => 'name', 'operator' => 'matches', 'value' => '^été/été$']);
        self::assertTrue($parsed->isSuccess());
        $matched = $parsed->getValue()->matches('ÉTÉ/ÉTÉ', 0);
        self::assertTrue($matched->isSuccess());
        self::assertTrue($matched->getValue());
    }

    public function testRegexCanMatchItsOwnDelimiterCharacters(): void
    {
        $parsed = TagFilter::fromArray(['field' => 'name', 'operator' => 'matches', 'value' => '^a\\~b#c$']);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $matched = $parsed->getValue()->matches('a~b#c', 0);
        self::assertTrue($matched->isSuccess());
        self::assertTrue($matched->getValue());
    }

    /** @return array<string, array{mixed}> */
    public static function invalidRows(): array
    {
        return [
            'not a row' => [42],
            'missing field' => [['operator' => 'is', 'value' => 'nf']],
            'wrong name operator' => [['field' => 'name', 'operator' => 'less_than', 'value' => 'nf']],
            'wrong titles operator' => [['field' => 'titles', 'operator' => 'contains', 'value' => 2]],
            'empty name' => [['field' => 'name', 'operator' => 'is', 'value' => '']],
            'invalid regex' => [['field' => 'name', 'operator' => 'matches', 'value' => '(']],
            'catastrophic regex' => [['field' => 'name', 'operator' => 'matches', 'value' => '(a+)+$']],
            'long regex' => [['field' => 'name', 'operator' => 'matches', 'value' => str_repeat('a', 257)]],
            'control character' => [['field' => 'name', 'operator' => 'matches', 'value' => "a\nb"]],
            'negative titles' => [['field' => 'titles', 'operator' => 'less_than', 'value' => -1]],
            'fractional titles' => [['field' => 'titles', 'operator' => 'more_than', 'value' => '1.5']],
            'oversized titles' => [['field' => 'titles', 'operator' => 'more_than', 'value' => str_repeat('9', 30)]],
        ];
    }

    #[DataProvider('invalidRows')]
    public function testInvalidRowsAreNamed(mixed $row): void
    {
        $parsed = TagFilter::fromArray($row, 'Filter 3');
        self::assertTrue($parsed->isFailure());
        self::assertStringContainsString('Filter 3', $parsed->getMessage());
    }

    public function testRuntimeRegexLimitIsAnErrorInsteadOfNoMatch(): void
    {
        $parsed = TagFilter::fromArray(['field' => 'name', 'operator' => 'matches', 'value' => '(b+)+$']);
        self::assertTrue($parsed->isSuccess());

        $matched = $parsed->getValue()->matches(str_repeat('b', 80) . '!', 0);
        self::assertTrue($matched->isFailure());
        self::assertStringContainsString('match limit', $matched->getMessage());
    }

    /** Plain name filters trim their saved value and compare Unicode without case. */
    public function testPlainNameFilterTrimsAndMatchesUnicode(): void
    {
        $parsed = TagFilter::fromArray(['field' => 'name', 'operator' => 'is', 'value' => '  ÉTÉ  ']);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        self::assertSame('ÉTÉ', $parsed->getValue()->value);
        $matched = $parsed->getValue()->matches('Été', 0);
        self::assertTrue($matched->isSuccess(), $matched->getMessage());
        self::assertTrue($matched->getValue());
        $blank = TagFilter::fromArray(['field' => 'name', 'operator' => 'is', 'value' => '  ']);
        self::assertTrue($blank->isFailure());
    }

    /** Regex limits count characters and leave unescaped delimiter characters usable. */
    public function testRegexAcceptsItsMaximumUnicodeLengthAndAnUnescapedTilde(): void
    {
        $boundary = TagFilter::fromArray(['field' => 'name', 'operator' => 'matches', 'value' => str_repeat('é', 256)]);
        self::assertTrue($boundary->isSuccess(), $boundary->getMessage());
        $tilde = TagFilter::fromArray(['field' => 'name', 'operator' => 'matches', 'value' => '^a~b$']);
        self::assertTrue($tilde->isSuccess(), $tilde->getMessage());
        $matched = $tilde->getValue()->matches('a~b', 0);
        self::assertTrue($matched->isSuccess(), $matched->getMessage());
        self::assertTrue($matched->getValue());
    }

    /** Validation reports malformed fields before they reach matching. */
    public function testMalformedFilterFieldsAndCountsKeepTheirValidationReasons(): void
    {
        foreach ([
            [42, 'Filter must have a field, operator, and value.'],
            [['field' => 'name', 'operator' => 1, 'value' => 'kids'], 'Filter must have a field and operator.'],
            [['field' => 1, 'operator' => 'is', 'value' => 'kids'], 'Filter must have a field and operator.'],
            [['field' => 'titles', 'operator' => 'less_than', 'value' => true], NameMark::fromStars('Filter needs a nonnegative *Titles* count.')],
            [['field' => 'titles', 'operator' => 'less_than', 'value' => 1.0], NameMark::fromStars('Filter needs a nonnegative *Titles* count.')],
        ] as [$row, $message]) {
            $refused = TagFilter::fromArray($row);
            self::assertTrue($refused->isFailure());
            self::assertSame($message, $refused->getMessage());
        }
    }

    public function testNegativeRuntimeTitleCountIsAnError(): void
    {
        $parsed = TagFilter::fromArray(['field' => 'titles', 'operator' => 'more_than', 'value' => 0]);
        self::assertTrue($parsed->isSuccess());
        self::assertTrue($parsed->getValue()->matches('nf', -1)->isFailure());
    }
}
