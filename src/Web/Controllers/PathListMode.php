<?php

declare(strict_types=1);

namespace App\Web\Controllers;

/** A path row either navigates to its folder or fills a destination field. */
enum PathListMode: string
{
    case Navigate = 'navigate';
    case Pick = 'pick';
}
