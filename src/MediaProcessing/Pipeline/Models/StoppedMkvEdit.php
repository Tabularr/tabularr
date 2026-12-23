<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/** What became of an MKV whose edit was stopped, once what it held before was compared with it. */
enum StoppedMkvEdit
{
    /** Nothing was owed: the edit had finished or never began, or another file stands there now. */
    case NothingOwed;

    /** The file was torn, and it is as it was before the edit again. */
    case PutBack;

    /** The file could not be read or written, so it is looked at again later. */
    case Later;
}
