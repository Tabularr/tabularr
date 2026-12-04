<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Library\ValueObjects\EntryNumbers;

/**
 * Reads the volume and entry numbers a file name carries for one media kind.
 *
 * {@see MediaKindEntryParsers} holds one implementation per kind that reads names. A kind with
 * none, such as music, whose identity comes from its tags, reads as {@see EntryNumbers::none()}.
 */
interface MediaKindEntryParser
{
    public function parse(string $filePath): EntryNumbers;
}
