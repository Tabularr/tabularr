<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

/** Which episode a media manager has a file on once the file has its new name. */
enum RenamedFilePlace: string
{
    /** The one it had the file on before, because the new name was made from it, as by Rename from Template. */
    case Held = 'held';

    /** The one the new name numbers, because a person typed the name or a rule made it, and the one before where the name numbers none. */
    case Named = 'named';
}
