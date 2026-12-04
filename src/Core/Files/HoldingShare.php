<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;

/**
 * The network share that holds a path, and whether that share answers now, so a file task that
 * failed on a share can say that the share does not answer and name it.
 *
 * A share that goes away while a task runs does not always say so. On Windows, PHP reports a
 * folder it could not make on a share whose server stopped as "Invalid argument", a file it could
 * not open there as "No such file or directory", and a size it could not read as "stat failed",
 * which are the words of an ordinary missing file. The failure is therefore followed by one
 * question to the share itself, which costs one child process and only after something failed.
 *
 * The share is named as a person finds it: `//server/share` for a UNC path, the drive letter for
 * a mapped drive, and the mount point for a share mounted on Linux or a Mac.
 */
final class HoldingShare
{
    /** How long the share's root has to answer before it counts as not answering, in seconds. */
    public const float PATIENCE_SECONDS = 5.0;

    private readonly HostPlatform $platform;

    /** @var \Closure(): PathAnswerProbe */
    private readonly \Closure $probe;

    /** @var \Closure(string): bool */
    private readonly \Closure $opens;

    /**
     * @param ?HostPlatform $platform The running host when null, and a test seam.
     * @param ?\Closure(): PathAnswerProbe $probe Makes the probe that asks the share's root, the
     *        child of this machine when null.
     * @param ?\Closure(string): bool $opens Whether a share's root opens as a folder once it has
     *        answered, `is_dir()` when null.
     */
    public function __construct(
        private readonly NetworkShareLookup $lookup = new NetworkShareLookup(),
        private readonly MountTable $mountTable = new MountTable(),
        ?HostPlatform $platform = null,
        ?\Closure $probe = null,
        ?\Closure $opens = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
        $this->probe = $probe ?? static fn(): PathAnswerProbe => PathAnswerProbeFactory::forThisMachine();
        $this->opens = $opens ?? static fn(string $root): bool => is_dir(WindowsLongPath::forPhp($root));
    }

    /**
     * The share that holds `$path`, read from the spelling and the mount table without touching
     * the path, or '' when the path is on no network share.
     */
    public function nameOf(string $path): string
    {
        if (PathNormalizer::isBlank($path) || !$this->lookup->isNetworkShare($path)) {
            return '';
        }
        $unix = str_replace('\\', '/', trim($path));
        if (str_starts_with($unix, '//')) {
            $parts = explode('/', substr($unix, 2));

            return '//' . $parts[0] . (($parts[1] ?? '') === '' ? '' : '/' . $parts[1]);
        }
        if ($this->platform->isWindows()) {
            return preg_match('#^([A-Za-z]):#', $unix, $matches) === 1 ? strtoupper($matches[1]) . ':' : '';
        }

        return MountTable::mountPointIn($this->mountTable->lines(), $unix) ?? '';
    }

    /**
     * The share that holds `$path` when that share does not answer now, or '' when the path is
     * on no share or its share answers.
     *
     * The share's root is asked through a {@see PathAnswerProbe}, so a share whose server drops
     * every packet holds a child for at most {@see PATIENCE_SECONDS} and not this process. A root
     * that answered but does not open as a folder does not answer either, because that is how
     * Windows answers for a share whose server refuses the connection.
     */
    public function notAnswering(string $path): string
    {
        $share = $this->nameOf($path);
        if ($share === '') {
            return '';
        }
        $root = $this->platform->isWindows() && preg_match('#^[A-Za-z]:$#', $share) === 1 ? $share . '/' : $share;
        $answers = ($this->probe)()->await([$root], self::PATIENCE_SECONDS, static fn(string $path, float $seconds): bool => false);
        if ($answers->unchecked !== []) {
            return '';
        }

        return $answers->unanswered !== [] || !($this->opens)($root) ? $share : '';
    }
}
