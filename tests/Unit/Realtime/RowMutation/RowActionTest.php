<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\RowMutation;

use App\Realtime\RowMutation\RowAction;
use PHPUnit\Framework\TestCase;

final class RowActionTest extends TestCase
{
    public function testEnumValues(): void
    {
        $this->assertSame('replace', RowAction::Replace->value);
        $this->assertSame('insert', RowAction::Insert->value);
        $this->assertSame('remove', RowAction::Remove->value);
        $this->assertSame('add_remove', RowAction::AddRemove->value);
        $this->assertSame('insert_many', RowAction::InsertMany->value);
        $this->assertSame('add_remove_many', RowAction::AddRemoveMany->value);
    }

    public function testIsStringBacked(): void
    {
        $this->assertIsString(RowAction::Replace->value);
    }

    public function testFromString(): void
    {
        $this->assertSame(RowAction::Replace, RowAction::from('replace'));
        $this->assertSame(RowAction::Insert, RowAction::from('insert'));
        $this->assertSame(RowAction::Remove, RowAction::from('remove'));
        $this->assertSame(RowAction::AddRemove, RowAction::from('add_remove'));
        $this->assertSame(RowAction::InsertMany, RowAction::from('insert_many'));
        $this->assertSame(RowAction::AddRemoveMany, RowAction::from('add_remove_many'));
    }
}
