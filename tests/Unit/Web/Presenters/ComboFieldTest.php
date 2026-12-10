<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ComboField;
use PHPUnit\Framework\TestCase;

/** The host of a combobox a view draws in place of a select. */
final class ComboFieldTest extends TestCase
{
    public function testTheHostCarriesItsAttributesAndTheConfiguration(): void
    {
        $html = ComboField::html(
            ComboField::options(['a' => 'Apple', 'b' => 'Pear & Plum']),
            'b',
            ['name' => 'fruit', 'className' => 'combobox--sm'],
            ['id' => 'fruit', 'data-action-change' => 'fruit.pick', 'hidden' => false, 'data-ready' => true, 'title' => null],
        );

        self::assertSame(
            '<div id="fruit" data-action-change="fruit.pick" data-ready data-combo="'
            . htmlspecialchars('{"options":[{"value":"a","label":"Apple"},{"value":"b","label":"Pear & Plum"}],"value":"b","name":"fruit","className":"combobox--sm"}', ENT_QUOTES)
            . '"></div>',
            $html,
        );
    }

    public function testWrittenAttributesGoOnTheHostAsTheyAre(): void
    {
        self::assertStringStartsWith(
            '<div id="pick" hx-trigger="change consume" hx-vals="{&quot;a&quot;:1}" autofocus data-combo=',
            ComboField::html([], '', [], ['id' => 'pick'], ' hx-trigger="change consume" hx-vals="{&quot;a&quot;:1}" autofocus'),
        );
    }

    public function testOptionsKeepTheOrderAndTurnNumericKeysIntoText(): void
    {
        self::assertSame([['value' => '2', 'label' => 'Two'], ['value' => '1', 'label' => 'One']], ComboField::options([2 => 'Two', 1 => 'One']));
    }
}
