<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\DateField;
use PHPUnit\Framework\TestCase;

/**
 * Tabularr's own date and time field draws a text box that posts what the native field posted,
 * in a frame that carries the field's kind and limits for `app/date-field`, and escapes
 * everything it takes.
 */
final class DateFieldTest extends TestCase
{
    public function testADateFieldCarriesItsKindItsLimitsAndItsOwnAttributes(): void
    {
        $html = DateField::html(DateField::DATE, '2026-12-03', ['id' => 'when', 'name' => 'date', 'required' => true, 'disabled' => false], min: '2026-01-01', max: '2026-12-31');

        self::assertStringStartsWith('<div class="combobox date-field" data-date-field="date" data-min="2026-01-01" data-max="2026-12-31">', $html);
        self::assertStringContainsString('<input type="text" class="combobox-input date-field__input" value="2026-12-03"', $html);
        self::assertStringContainsString(' id="when" name="date" required>', $html, 'A true attribute is bare and a false one is left out.');
        self::assertStringContainsString('placeholder="YYYY-MM-DD"', $html);
        self::assertStringContainsString('aria-label="Show the Calendar"', $html);
        self::assertStringNotContainsString('type="date"', $html);
    }

    public function testATimeFieldIsSmallWithItsStepAndItsHookClass(): void
    {
        $html = DateField::html(DateField::TIME, '03:00', ['name' => 'at'], step: 30, small: true, extra: 'setup-time');

        self::assertStringStartsWith('<div class="combobox date-field combobox--sm setup-time" data-date-field="time" data-step="30">', $html);
        self::assertStringContainsString('placeholder="HH:MM"', $html);
        self::assertStringContainsString('aria-label="Show the Times"', $html);
    }

    public function testEverythingItTakesIsEscaped(): void
    {
        $html = DateField::html(DateField::DATETIME, '"><b>', ['data-x' => '<i>'], min: '"', extra: '"x');

        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<i>', $html);
        self::assertStringContainsString('value="&quot;&gt;&lt;b&gt;"', $html);
        self::assertStringContainsString('data-min="&quot;"', $html);
        self::assertStringContainsString('aria-label="Show the Calendar and the Times"', $html);
    }

    /**
     * A date and a time shows a space before its time, as its placeholder does, and posts the native
     * form from a hidden input that carries its name.
     */
    public function testADateAndATimeShowsASpaceAndPostsTheNativeForm(): void
    {
        $html = DateField::html(DateField::DATETIME, '2025-01-05T09:07', ['name' => 'when', 'aria-label' => 'When']);

        self::assertStringContainsString('<input type="text" class="combobox-input date-field__input" value="2025-01-05 09:07"', $html);
        self::assertStringContainsString('<input type="hidden" class="date-field__value" name="when" value="2025-01-05T09:07">', $html);
        self::assertSame(1, substr_count($html, 'name="when"'), 'Only the hidden input posts.');
    }
}
