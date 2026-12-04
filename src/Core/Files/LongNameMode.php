<?php

declare(strict_types=1);

namespace App\Core\Files;

/** The resolved limits applied to a destination name. */
enum LongNameMode: string
{
    case Refuse = 'refuse';
    case FitFileNames = 'fit_file_names';
    case FitWindowsPaths = 'fit_windows_paths';
}
