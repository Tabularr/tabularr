<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

/** What a media server said when it was asked to read a title's NFO files. */
enum NfoReadAnswer
{
    /** It took the request. */
    case Asked;

    /** No library of it that holds the title reads NFO files, so it was not asked. */
    case NotRead;
}
