<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

/**
 * The orders a page of the rows waiting in Staged Files is read in, each ascending unless the
 * reader asks for descending: the date a row was staged, the original's file name in natural
 * order, the size of what Accept replaces, and the output's size over that.
 */
enum WaitingRowsOrder: string
{
    case Date = 'date';
    case File = 'file';
    case Size = 'size';
    case Percent = 'percent';
}
