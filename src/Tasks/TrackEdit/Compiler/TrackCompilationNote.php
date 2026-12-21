<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\StreamKind;

/**
 * One outcome the version 2 settings chose for a file, which the result panel shows.
 *
 * `kind` is the track type the note is about, or null for the whole file. `message` is a
 * sentence a person reads. `unheld` names what a MOV cannot hold of the edit, as "the language
 * Zulu", for a {@see TrackCompilationNoteCode::MovCannotHold} note, and is empty for every other.
 */
final readonly class TrackCompilationNote
{
    public function __construct(
        public TrackCompilationNoteCode $code,
        public ?StreamKind $kind,
        public string $message,
        public string $unheld = '',
    ) {}
}
