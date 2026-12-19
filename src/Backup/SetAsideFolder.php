<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * The two folders Tabularr sets files aside in: the databases folder, which holds the set-aside
 * copies of `tabularr.db` and `runtime.db`, and the data folder, which holds a set-aside
 * `config.json`.
 */
enum SetAsideFolder: string
{
    case Databases = 'databases';
    case Data = 'data';
}
