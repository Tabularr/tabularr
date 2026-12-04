<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;

/**
 * Whether two paths name one file, as the disk answers it.
 *
 * {@see PathNormalizer::onDiskKey()} knows how the host usually compares names, and a folder can
 * differ from its host: an NFS share, a folder Windows was told to compare exactly, a
 * case-sensitive APFS volume. So two spellings that share a key are asked about by device and
 * inode, and names the same or with different keys cost no read. Where the disk gives no answer
 * they count as one file, because a file two jobs change at once is lost and a wait is not.
 */
class SameFileOnDisk
{
    private readonly HostPlatform $platform;

    /** @param UnreachableRootGuard|null $guard What asks the disk. Nothing is answered without one. */
    public function __construct(
        private readonly ?UnreachableRootGuard $guard,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /** The key two paths must share before the disk is asked about them. */
    public function key(string $path): string
    {
        return PathNormalizer::onDiskKey($path, $this->platform);
    }

    /** Whether the host compares names loosely enough for two spellings to share a key. */
    public function hasSpellings(): bool
    {
        return $this->platform->hasCaseInsensitiveNames();
    }

    /** Whether the two paths name one file. */
    public function isOne(string $first, string $second): bool
    {
        $first = PathNormalizer::normalize($first);
        $second = PathNormalizer::normalize($second);
        if ($first === $second) {
            return true;
        }
        if ($this->key($first) !== $this->key($second)) {
            return false;
        }

        $answer = $this->identities($first, $second);
        if (in_array(null, $answer, true) || in_array('', $answer, true) || $answer[0] === $answer[1]) {
            return true;
        }

        // A share that went quiet between the two questions, or that numbers a file afresh for
        // each, answers differently the second time.
        return $this->identities($first, $second) !== $answer;
    }

    /** Whether `$ancestor` is `$path` or a folder above it. */
    public function holds(string $ancestor, string $path): bool
    {
        $within = self::prefixAsDeepAs($ancestor, $path);

        return $within !== null && $this->isOne($ancestor, $within);
    }

    /**
     * The start of `$path` with as many names as `$ancestor` has, or null when it has fewer. Names
     * are counted, because folding one can change its length.
     */
    public static function prefixAsDeepAs(string $ancestor, string $path): ?string
    {
        $ancestor = PathNormalizer::normalize($ancestor);
        $segments = explode('/', PathNormalizer::normalize($path));
        $depth = substr_count($ancestor, '/') + 1;

        return $ancestor !== '' && count($segments) >= $depth ? implode('/', array_slice($segments, 0, $depth)) : null;
    }

    /**
     * Whether `$name` is on the disk as a file other than `$file`, read in this process for a run,
     * which reads its files anyway. A name that is not there is no file, and it may be how a service
     * on another machine spells this one.
     */
    public static function namesAnotherFile(string $name, string $file): bool
    {
        $named = DiskOps::answer(DiskOps::IDENTITY, WindowsLongPath::forPhp($name));
        if (!is_string($named)) {
            return false;
        }
        $own = DiskOps::answer(DiskOps::IDENTITY, WindowsLongPath::forPhp($file));

        return $named === '' || $own === '' ? !HostPlatform::current()->hasCaseInsensitiveNames() : $named !== $own;
    }

    /**
     * The device and inode of each path: `''` where the filesystem numbers no files, false where
     * nothing is there, and null where the disk gave no answer.
     *
     * @return array{string|false|null, string|false|null}
     */
    protected function identities(string $first, string $second): array
    {
        $answers = $this->guard?->ask([[DiskOps::IDENTITY, $first], [DiskOps::IDENTITY, $second]]) ?? [];
        $read = static function (int $index) use ($answers): string|false|null {
            $answer = $answers[$index] ?? null;

            return is_string($answer) || $answer === false ? $answer : null;
        };

        return [$read(0), $read(1)];
    }
}
