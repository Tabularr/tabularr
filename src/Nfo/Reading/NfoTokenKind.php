<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** What an {@see NfoToken} is. A tag that closes itself is one opening token. */
enum NfoTokenKind
{
    case Open;
    case Close;
    case Text;
}
