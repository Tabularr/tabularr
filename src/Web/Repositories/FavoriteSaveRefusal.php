<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/** A favorite save refusal independent of its displayed message. */
enum FavoriteSaveRefusal
{
    case EmptyPath;
    case DuplicatePath;
    case LimitReached;
    case NotFound;
}
