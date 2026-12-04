<?php

declare(strict_types=1);

/**
 * Makes `is_writable()` answer no inside the app's namespaces that once asked it, as PHP on
 * Windows answers for a folder on an SMB share that takes writes.
 *
 * A test requires it in a process of its own, because a function defined in a namespace stays
 * for the rest of the process.
 */

namespace Tests\Support\Files {
    final class IsWritableSaysNo
    {
        /** Whether the answer is no, or PHP's own answer is passed through. */
        public static bool $active = true;

        public static function answer(string $path): bool
        {
            return !self::$active && \is_writable($path);
        }
    }
}

namespace App\Core\Process {
    function is_writable(string $path): bool
    {
        return \Tests\Support\Files\IsWritableSaysNo::answer($path);
    }
}

namespace App\Core\Logging {
    function is_writable(string $path): bool
    {
        return \Tests\Support\Files\IsWritableSaysNo::answer($path);
    }
}

namespace App\Core\Database {
    function is_writable(string $path): bool
    {
        return \Tests\Support\Files\IsWritableSaysNo::answer($path);
    }
}

namespace App\Tasks\Extraction {
    function is_writable(string $path): bool
    {
        return \Tests\Support\Files\IsWritableSaysNo::answer($path);
    }
}

namespace App\Web\Services {
    function is_writable(string $path): bool
    {
        return \Tests\Support\Files\IsWritableSaysNo::answer($path);
    }
}

namespace App\Web {
    function is_writable(string $path): bool
    {
        return \Tests\Support\Files\IsWritableSaysNo::answer($path);
    }
}
