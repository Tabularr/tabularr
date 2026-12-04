<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\CheckboxValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see CheckboxValue}, which reads a posted checkbox as a value and falls back to the
 * default only when the field is absent.
 */
final class CheckboxValueTest extends TestCase
{
    /** An absent field is a caller that predates it, so it gets the default in both directions. */
    public function testAnAbsentFieldAnswersTheDefault(): void
    {
        self::assertTrue(CheckboxValue::from(null, true));
        self::assertFalse(CheckboxValue::from(null, false));
    }

    /**
     * A present field is read for its value, so the hidden `0` beside an unchecked box turns
     * an on-by-default setting off.
     */
    #[DataProvider('postedValues')]
    public function testAPresentFieldIsReadForItsValue(mixed $posted, bool $expected): void
    {
        self::assertSame($expected, CheckboxValue::from($posted, !$expected));
    }

    /** @return array<string, array{mixed, bool}> */
    public static function postedValues(): array
    {
        return [
            'the hidden zero'        => ['0', false],
            'a checked box'           => ['1', true],
            'the browser default on' => ['on', true],
            'yes, padded and upper'  => ['  YES ', true],
            'the word false'         => ['false', false],
            'an empty string'        => ['', false],
            'a JSON true'            => [true, true],
        ];
    }
}
