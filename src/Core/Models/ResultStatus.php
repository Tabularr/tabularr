<?php

declare(strict_types=1);

namespace App\Core\Models;

enum ResultStatus: string
{
    case Success = 'success';
    case NoOp = 'no_op';
    case Failure = 'failure';
}
