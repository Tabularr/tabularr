<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\SearchField;
use PHPUnit\Framework\TestCase;

/**
 * The search field box every view opens and closes.
 *
 * Every search field looking the same depends on this markup, so the classes, the icon and
 * the escaping are pinned here.
 */
final class SearchFieldTest extends TestCase
{
    private const string ICON = '<i class="fa-solid fa-magnifying-glass search-field-icon" aria-hidden="true"></i>';

    public function testTheDefaultBoxHoldsTheMagnifierBeforeTheInput(): void
    {
        self::assertSame('<div class="search-field">' . self::ICON, SearchField::open());
        self::assertSame('</div>', SearchField::close());
    }

    public function testTheSmallFillBoxCarriesBothModifiersAndAHook(): void
    {
        self::assertSame(
            '<div class="search-field search-field--sm search-field--fill hook">' . self::ICON,
            SearchField::open(small: true, fill: true, extra: 'hook'),
        );
    }

    public function testEveryAttributeIsEscapedAndATrueValueIsBare(): void
    {
        self::assertSame(
            '<div class="search-field" title="a &quot;b&quot; &lt;c&gt;" data-x>' . self::ICON,
            SearchField::open(attributes: ['title' => 'a "b" <c>', 'data-x' => true]),
        );
    }
}
