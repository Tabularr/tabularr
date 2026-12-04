<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Library\Files\TrashMoveRecords;
use App\Library\Files\TrashRecordHint;
use Override;

/** Keeps the owed trash records a test's code writes, in memory, so the test can read them. */
final class RecordedTrashMoves implements TrashMoveRecords
{
    /** @var array<string, array{source: string, anchor: string, hint: TrashRecordHint|null}> By trash path. */
    public array $owed = [];

    /** @var list<array{0: int, 1: string}> */
    public array $released = [];

    /** A failure every write answers, when set. */
    public ?string $failWith = null;

    #[Override]
    public function owe(string $trashPath, string $sourcePath, string $anchorPath, ?TrashRecordHint $hint = null): Result
    {
        if ($this->failWith !== null) {
            return Result::databaseFailure($this->failWith);
        }
        $this->owed[$trashPath] = ['source' => $sourcePath, 'anchor' => $anchorPath, 'hint' => $hint];

        return Result::successWithInt(count($this->owed));
    }

    #[Override]
    public function forget(string $trashPath): Result
    {
        $had = isset($this->owed[$trashPath]) ? 1 : 0;
        unset($this->owed[$trashPath]);

        return Result::successWithInt($had);
    }

    #[Override]
    public function recordsCopyOf(string $trashPath, string $sourcePath): Result
    {
        return Result::successWithBool(($this->owed[$trashPath]['source'] ?? null) === $sourcePath);
    }

    #[Override]
    public function releaseTitle(int $jobId, string $titlePath): Result
    {
        $this->released[] = [$jobId, $titlePath];

        return Result::successWithInt(0);
    }
}
