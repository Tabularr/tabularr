<?php

declare(strict_types=1);

namespace Tests\Support\Database {
    /** Refuses selected filesystem operations inside an isolated test process. */
    final class SqliteSwapFaults
    {
        public static string $renameFrom = '';
        public static string $unlinkPath = '';
        /** Refuses every hard link, as a filesystem without them does. */
        public static bool $refuseLink = false;
        /** @var ?\Closure(string, string): bool */
        public static ?\Closure $refuseRename = null;
        /** @var ?\Closure(string, string): void */
        public static ?\Closure $afterRename = null;
    }
}

namespace App\Core\Database {
    use Tests\Support\Database\SqliteSwapFaults;

    /** Refuses the selected rename and delegates other paths to PHP. */
    function rename(string $from, string $to): bool
    {
        if ($from === SqliteSwapFaults::$renameFrom
            || (SqliteSwapFaults::$refuseRename !== null && (SqliteSwapFaults::$refuseRename)($from, $to))) {
            return false;
        }

        $renamed = \rename($from, $to);
        if ($renamed && SqliteSwapFaults::$afterRename !== null) {
            (SqliteSwapFaults::$afterRename)($from, $to);
        }

        return $renamed;
    }

    /** Refuses every hard link when asked and delegates otherwise to PHP. */
    function link(string $target, string $link): bool
    {
        return !SqliteSwapFaults::$refuseLink && \link($target, $link);
    }

    /** Refuses the selected removal and delegates other paths to PHP. */
    function unlink(string $path): bool
    {
        return $path !== SqliteSwapFaults::$unlinkPath && \unlink($path);
    }
}
