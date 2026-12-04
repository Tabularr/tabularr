<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/** Why a connection's stored data is being deleted. */
enum ConnectionDataClearReason: string
{
    case Deleted = 'deleted';
    case Cleared = 'cleared';
}
