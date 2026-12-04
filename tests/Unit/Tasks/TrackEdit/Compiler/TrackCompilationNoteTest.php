<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompilationNote;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class TrackCompilationNoteTest extends TestCase
{
    public function testCarriesItsCodeTypeAndMessage(): void
    {
        $note = new TrackCompilationNote(TrackCompilationNoteCode::FileSkipped, StreamKind::Audio, 'Skipped.');

        self::assertSame(TrackCompilationNoteCode::FileSkipped, $note->code);
        self::assertSame(StreamKind::Audio, $note->kind);
        self::assertSame('Skipped.', $note->message);
    }
}
