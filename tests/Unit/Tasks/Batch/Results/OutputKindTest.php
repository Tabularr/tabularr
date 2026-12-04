<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\OutputKind;
use PHPUnit\Framework\TestCase;

final class OutputKindTest extends TestCase
{
    public function testEnumValues(): void
    {
        self::assertSame('move', OutputKind::Move->value);
        self::assertSame('trash', OutputKind::Trash->value);
        self::assertSame('trash_consumed', OutputKind::TrashConsumed->value);
        self::assertSame('add', OutputKind::Add->value);
        self::assertSame('add_independent', OutputKind::AddIndependent->value);
        self::assertSame('add_untracked', OutputKind::AddUntracked->value);
        self::assertSame('move_auxiliary', OutputKind::MoveAuxiliary->value);
    }

    public function testEnumCount(): void
    {
        // Replace is intentionally NOT a declarable kind. Content replacement is
        // derived from the recorded FileReplacement, never declared by a task.
        // Move / Trash / TrashConsumed / Add / AddIndependent / AddUntracked are the
        // declarable fates. (TrashConsumed soft-deletes an auxiliary file the item
        // absorbed. E.g. a sidecar embedded into its video. And may ride alongside a
        // replacement. AddUntracked declares a real file the library does not record,
        // which is what a copy to a destination outside every library produces.
        // MoveAuxiliary moves the row of a sidecar the item's rename took along. TrashJoined
        // soft-deletes a file whose content went into the item's new version.)
        self::assertCount(8, OutputKind::cases());
    }

    public function testFromAndTryFrom(): void
    {
        self::assertSame(OutputKind::Move, OutputKind::from('move'));
        self::assertSame(OutputKind::Trash, OutputKind::from('trash'));
        self::assertNull(OutputKind::tryFrom('replace'));
        self::assertNull(OutputKind::tryFrom('unknown'));
    }
}
