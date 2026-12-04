<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What a child that asks about a path heard. A path is unchecked when its child did not start
 * in time, which says nothing about the storage behind it.
 */
enum PathAnswer
{
    case Answered;
    case Silent;
    case Unchecked;
}
