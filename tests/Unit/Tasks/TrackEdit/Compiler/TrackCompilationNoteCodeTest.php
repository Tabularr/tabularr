<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use PHPUnit\Framework\TestCase;

final class TrackCompilationNoteCodeTest extends TestCase
{
    /** The values are the identifiers the result panel switches on. */
    public function testValues(): void
    {
        self::assertSame(
            ['none_matched_kept_all', 'none_matched_removed', 'file_skipped', 'original_language_unknown', 'no_default_match', 'minimum_kept', 'keep_list_empty', 'multiple_defaults', 'mp4_without_default', 'mov_cannot_hold'],
            array_map(static fn(TrackCompilationNoteCode $code): string => $code->value, TrackCompilationNoteCode::cases()),
        );
    }
}
