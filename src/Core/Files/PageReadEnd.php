<?php

declare(strict_types=1);

namespace App\Core\Files;

/** Why a read inside {@see PageReads::during()} failed, as the failure reason of its Result. */
enum PageReadEnd
{
    /** A task moves the file on Windows, so the program that read it was ended. The file itself is sound. */
    case FileMoves;
}
