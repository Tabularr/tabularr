<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Config\Model\MediaKind;
use App\Library\Rename\TemplateContext;
use PHPUnit\Framework\TestCase;

/** Holds scalar token values, lookup precedence, and the serialized preview context. */
final class TemplateContextTest extends TestCase
{
    /** Serialized contexts carry the scope as its kind value and each scalar value. */
    public function testDefaultsAndSerializationPreserveTheContext(): void
    {
        self::assertSame(['scope' => null, 'values' => []], (new TemplateContext([]))->toArray());
        self::assertSame(['scope' => null, 'values' => []], TemplateContext::fromArray([])->toArray());

        $values = ['title.title' => 'A title', 'episode' => 0, 'flag' => false];
        foreach (MediaKind::cases() as $kind) {
            self::assertSame(['scope' => $kind->value, 'values' => $values], TemplateContext::fromArray($values, $kind)->toArray());
        }
    }

    /** Zero remains printable metadata while false and blank values remain absent. */
    public function testPresenceAndPrintingDistinguishFalseFromZero(): void
    {
        foreach ([
            [null, false, ''], [false, false, ''], [true, true, '1'],
            [0, true, '0'], [0.0, true, '0'], [2.5, true, '2.5'],
            ['', false, ''], ['  ', false, ''], [' title ', true, 'title'],
        ] as [$value, $present, $printed]) {
            $context = new TemplateContext(['value' => $value]);
            self::assertSame($present, $context->hasValue('value'));
            self::assertSame($printed, $context->print('value'));
        }
        $context = new TemplateContext([]);
        self::assertFalse($context->hasValue('missing'));
        self::assertSame('', $context->print('missing'));
    }

    /** Integer tokens accept numeric values and reject absent or nonnumeric values. */
    public function testIntegerLookupAcceptsNumbersAndRejectsOtherScalars(): void
    {
        foreach ([
            [null, null], ['', null], [false, null], [true, null],
            ['words', null], [0, 0], [12, 12], ['12', 12], ['-3', -3], [3.75, 3],
        ] as [$value, $expected]) {
            self::assertSame($expected, (new TemplateContext(['value' => $value]))->intOrNull('value'));
        }
        self::assertNull((new TemplateContext([]))->intOrNull('missing'));
    }

    /** An exact context key wins before the simplified token fallback. */
    public function testExactKeysTakePrecedenceOverSimplifiedTokenNames(): void
    {
        $context = new TemplateContext(['Series Title' => 'Exact', 'seriestitle' => 'Fallback']);
        self::assertSame('Exact', $context->print('Series Title'));
        self::assertSame('Fallback', $context->print('SERIES TITLE'));
        self::assertTrue($context->hasValue('SERIES TITLE'));
    }
}
