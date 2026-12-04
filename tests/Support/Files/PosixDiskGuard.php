<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\DiskOps;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use Override;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * An {@see UnreachableRootGuard} over a made-up disk whose one top is `/`, on any host.
 *
 * A path is answered in the host's own separator, as `realpath()` answers it, so the top is `\`
 * on Windows. A caller's handling of a disk that starts at `/` is then tested where the suite
 * runs, and not on a POSIX host alone. `$asked` lists every path asked, in `/` form.
 */
final class PosixDiskGuard extends UnreachableRootGuard
{
    /** @var list<string> */
    public array $asked = [];

    /** @param list<string> $folders Every folder of the disk beside `/`, in `/` form. */
    public function __construct(private readonly array $folders)
    {
        parent::__construct(
            new SpyLogger(),
            new SettableMonotonicClock(),
            new InProcessDiskQuestions(),
            new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'),
        );
    }

    /** `$path` as this host spells it. */
    public static function native(string $path): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    #[Override]
    public function ask(array $questions, ?float $patienceSeconds = null): array
    {
        $answers = [];
        foreach ($questions as $index => [$op, $path]) {
            $unix = str_replace('\\', '/', $path);
            $this->asked[] = $unix;
            $answers[$index] = !in_array($unix, ['/', ...$this->folders], true) ? false : match ($op) {
                DiskOps::REALPATH, DiskOps::FINAL_PATH => self::native($unix),
                DiskOps::IS_DIR => true,
                DiskOps::LIST => $this->entries($unix),
                default => false,
            };
        }

        return $answers;
    }

    /** @return list<string> */
    private function entries(string $folder): array
    {
        $prefix = rtrim($folder, '/') . '/';
        $names = [];
        foreach ($this->folders as $candidate) {
            if (str_starts_with($candidate, $prefix) && !str_contains(substr($candidate, strlen($prefix)), '/')) {
                $names[] = substr($candidate, strlen($prefix));
            }
        }

        return $names;
    }
}
