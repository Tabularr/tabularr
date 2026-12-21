<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\StreamKind;

/**
 * Why a preset of a launch skips a file, which the launch keeps in the file's plan entry so the run
 * lists the file as skipped with that reason, as the task monitor shows it.
 *
 * {@see TrackCompilationNoteCode::FileSkipped} says that no track of the kind other than a
 * commentary track matches Tracks to Keep while If None Match is Skip the File,
 * {@see TrackCompilationNoteCode::Mp4WithoutDefault} that the edit would leave an MP4 with no
 * Default track of the kind, and {@see TrackCompilationNoteCode::MovCannotHold} that the edit would
 * leave a MOV with a language or a flag it cannot hold, which `unheld` names, as "the language Zulu".
 */
final readonly class TrackEditPresetSkip
{
    public function __construct(
        public TrackCompilationNoteCode $code,
        public StreamKind $kind,
        public string $unheld = '',
    ) {}

    /** @return array{code: string, kind: string, unheld?: string} */
    public function toArray(): array
    {
        $fields = ['code' => $this->code->value, 'kind' => $this->kind->value];

        return $this->unheld === '' ? $fields : [...$fields, 'unheld' => $this->unheld];
    }

    /** @return Result<self> */
    public static function fromArray(mixed $raw, int $index): Result
    {
        $fields = Cast::toStringKeyedArray($raw);
        $code = TrackCompilationNoteCode::tryFrom(Cast::toString($fields['code'] ?? ''));
        $kind = StreamKind::tryFrom(Cast::toString($fields['kind'] ?? ''));
        if (!is_array($raw) || $code === null || !$code->skipsTheFile() || $kind === null) {
            return Result::invalidArgumentFailure("[TrackEditPlan] Entry $index has an invalid reason for a skip.", LogLevel::Notice);
        }

        return Result::successWithObject(new self($code, $kind, Cast::toString($fields['unheld'] ?? '')));
    }
}
