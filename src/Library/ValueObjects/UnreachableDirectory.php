<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

use App\Core\Utils\ListWords;

/**
 * A configured directory the scan had to leave out, and why.
 *
 * A path traveling on its own from {@see ScanScope} through
 * {@see \App\Library\Models\ScanStats} to the outcome sentence says only that this
 * machine cannot open the directory, and the reader's next question is why not, which
 * {@see \App\Core\Utils\PathReachability} can answer.
 *
 * The reason rides with the path rather than being looked up downstream, because the probe
 * belongs at the moment of the finding. By the time the outcome sentence is written the mount
 * may have come back, and a re-probe would either contradict the run's own decision or pay
 * another network timeout to agree with it.
 *
 * `$reason` is `''` when nothing could be worked out. See PathReachability's rule about not
 * inventing an explanation. A caller phrases that as a bare statement that it could not open
 * the directory.
 */
final readonly class UnreachableDirectory
{
    public function __construct(
        /** The directory as the user spelled it in config, which is what they search for. */
        public string $path,
        /** One or more plain sentences, or `''` when there is nothing to add. */
        public string $reason = '',
    ) {}

    /** Whether there is an explanation to show alongside the path. */
    public function hasReason(): bool
    {
        return $this->reason !== '';
    }

    /** The path and its reason, or the path alone when there is none, for a log line or list. */
    public function describe(): string
    {
        return $this->hasReason() ? $this->path . ': ' . $this->reason : $this->path;
    }

    /**
     * The set for a log line or a message, with the paths that share a reason listed together
     * and that reason stated once after them, as `a, b: reason; c: other reason`. Each reason
     * names its first `$listed` paths and counts the rest, as in `a, b, c, and 18 more: reason`.
     *
     * @param list<self> $directories
     */
    public static function describeAll(array $directories, int $listed = ListWords::LISTED): string
    {
        /** @var array<string, list<string>> $pathsByReason */
        $pathsByReason = [];
        foreach ($directories as $directory) {
            $pathsByReason['r' . $directory->reason][] = $directory->path;
        }

        $parts = [];
        foreach ($pathsByReason as $key => $paths) {
            $reason = substr($key, 1);
            $named = ListWords::firstAndMore($paths, $listed);
            $parts[] = $reason === '' ? $named : $named . ': ' . $reason;
        }

        return implode('; ', $parts);
    }

    /**
     * The paths alone, for a caller that needs a list for a count, a comparison or a scope
     * check rather than a report.
     *
     * @param list<self> $directories
     * @return list<string>
     */
    public static function paths(array $directories): array
    {
        return array_map(static fn(self $directory): string => $directory->path, $directories);
    }

    /**
     * The distinct reasons across a set, in the order they first appear.
     *
     * Six library paths on one dead mount share one reason, and repeating it six times turns a
     * sentence a user would read into a wall they would not. The paths are still listed
     * individually, and the explanation is what collapses.
     *
     * @param list<self> $directories
     * @return list<string>
     */
    public static function reasons(array $directories): array
    {
        $reasons = [];
        foreach ($directories as $directory) {
            if ($directory->hasReason() && !in_array($directory->reason, $reasons, true)) {
                $reasons[] = $directory->reason;
            }
        }

        return $reasons;
    }
}
