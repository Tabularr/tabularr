<?php

declare(strict_types=1);

namespace App\Connections\Registry {
    /** Allowed: the authority spells both conditions. */
    final class ConnectionInUseSql
    {
        public static function row(string $alias): string
        {
            return '(' . $alias . '.enabled = 1 AND ' . $alias . '.deleted_at IS NULL)';
        }

        public static function canBeAskedRow(string $alias): string
        {
            return '(' . $alias . ".api_key <> '')";
        }
    }
}

namespace App\Core\Database\Migration\Steps {
    /** Allowed: a migration step keeps the SQL it shipped with. */
    final class FrozenStep
    {
        public const string SQL = 'SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL AND api_key <> \'\'';
    }
}

namespace App\Scheduling {
    /** Allowed: a schedule's own switch is not a connection's. */
    final class ScheduleReads
    {
        public const string SQL = 'SELECT id FROM schedules WHERE enabled = 1';
    }
}

namespace Tests\Elsewhere {
    /** Allowed: code outside App\ is not checked. */
    final class OutsideTheApp
    {
        public const string SQL = 'SELECT id FROM connections WHERE enabled = 1 AND deleted_at IS NULL';
    }
}
