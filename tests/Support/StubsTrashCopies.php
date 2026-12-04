<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;

/** A trash copy ledger stub that answers `find()` from a fixed map of copy ids to paths. */
trait StubsTrashCopies
{
    /** @param array<int, string> $paths */
    private static function trashCopies(array $paths): TrashCopyRepository
    {
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('find')->willReturnCallback(static fn(int $id): Result => Result::successWithNullableObject(
            isset($paths[$id])
                ? new TrashCopy($id, 5, '/media/a.mkv', null, 9, 'task', 'original_subtitle', $paths[$id], null, null, null, null, '2026-11-05 00:00:00')
                : null,
            TrashCopy::class,
            '',
        ));

        return $copies;
    }
}
