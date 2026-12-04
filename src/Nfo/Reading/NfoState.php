<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** What came of reading one NFO file. */
enum NfoState: string
{
    /** The file gave at least one block, or an id from a file that holds only addresses. */
    case Read = 'read';

    /** The file is meant as XML and breaks a rule or a limit, which {@see NfoProblem} names. */
    case Unreadable = 'unreadable';

    /** The file is no XML at all, as the text art a release comes with is not. */
    case NotNfo = 'not_nfo';

    /** The file's root is none of {@see NfoRoot}. */
    case WrongRoot = 'wrong_root';

    /** The file is larger than {@see NfoLimits::FILE_BYTES}, and was not read. */
    case TooLarge = 'too_large';
}
