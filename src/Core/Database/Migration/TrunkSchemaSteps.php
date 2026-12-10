<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * Names the schema steps of a checkout that the trunk does not have, or has in another form,
 * by asking git.
 *
 * Two branches can each hold a different step with one version number, so each step's file is
 * compared with the trunk's file at the same path by its contents, and not by its number. The
 * trunk is develop, or master in a repository with no develop. It costs one `git ls-tree` and one
 * `git hash-object`, which {@see SharedCopyGuard} spends only when a checkout would bring a
 * shared database copy up to its schema.
 */
final readonly class TrunkSchemaSteps
{
    /** The branches whose schema steps may update a shared database copy, of which the first that exists counts. */
    public const array TRUNKS = ['develop', 'master'];

    /** @var \Closure(string, list<string>, string): ?string */
    private \Closure $git;

    /**
     * @param (\Closure(string, list<string>, string): ?string)|null $git what git prints for the
     *        arguments in a checkout, given an input, or null when it fails; null runs git itself,
     *        and a test passes the answers it needs
     */
    public function __construct(?\Closure $git = null)
    {
        $this->git = $git ?? self::runGit(...);
    }

    /**
     * The trunk and every step of `$stepFiles` it lacks or holds in another form, by class name,
     * or why git could not compare them.
     *
     * @param array<string, string> $stepFiles each step's file, by class name
     * @return array{trunk: string, lacking: list<string>}|string
     */
    public function compare(string $checkout, array $stepFiles, bool $caseInsensitive): array|string
    {
        $trunk = null;
        foreach (self::TRUNKS as $candidate) {
            if (($this->git)($checkout, ['rev-parse', '--verify', '--quiet', 'refs/heads/' . $candidate], '') !== null) {
                $trunk = $candidate;
                break;
            }
        }
        if ($trunk === null) {
            return 'This repository has no ' . implode(' or ', self::TRUNKS) . ' branch to compare the schema steps with, '
                . 'so a worktree does not open the shared database copy.';
        }

        $relative = array_map(
            static fn(string $file): ?string => self::relativeTo($checkout, $file, $caseInsensitive),
            $stepFiles,
        );
        $paths = array_values(array_filter($relative, 'is_string'));
        $folders = array_values(array_unique(array_map('dirname', $paths)));
        $trunkTree = ($this->git)($checkout, ['ls-tree', '-r', $trunk, '--', ...$folders], '');
        $hashes = ($this->git)($checkout, ['hash-object', '--stdin-paths'], implode("\n", $paths) . "\n");
        $hashLines = preg_split('/\R/', trim((string) $hashes)) ?: [];
        if ($trunkTree === null || $hashes === null || count($hashLines) !== count($paths)) {
            return "Git could not compare this worktree's schema steps with {$trunk}'s, so it does not open the shared database copy.";
        }

        return [
            'trunk' => $trunk,
            'lacking' => self::stepsTrunkLacks($relative, self::treeBlobs($trunkTree), array_combine($paths, $hashLines)),
        ];
    }

    /**
     * Each file's blob, by its path, from the lines `git ls-tree -r <branch> -- <folder>` prints.
     *
     * @return array<string, string>
     */
    public static function treeBlobs(string $lsTree): array
    {
        $blobs = [];
        foreach (preg_split('/\R/', $lsTree) ?: [] as $line) {
            if (preg_match('/^\d+ blob ([0-9a-f]+)\t(.+)$/', $line, $match) === 1) {
                $blobs[$match[2]] = $match[1];
            }
        }

        return $blobs;
    }

    /**
     * `$file` relative to `$root`, with forward slashes as git writes it, or null when the file
     * lies outside the root.
     */
    public static function relativeTo(string $root, string $file, bool $caseInsensitive): ?string
    {
        $root = PathNormalizer::normalize($root) . '/';
        $file = PathNormalizer::normalize($file);
        $inside = $caseInsensitive ? stripos($file, $root) === 0 : str_starts_with($file, $root);

        return $inside ? substr($file, strlen($root)) : null;
    }

    /**
     * The schema steps whose file the trunk does not hold, or holds with other contents, by
     * class name.
     *
     * @param array<string, string|null> $stepFiles each step's file relative to the checkout, by class name
     * @param array<string, string> $trunkBlobs each file's blob on the trunk, by path
     * @param array<string, string> $treeBlobs each step file's blob in the checkout, by path
     * @return list<string>
     */
    public static function stepsTrunkLacks(array $stepFiles, array $trunkBlobs, array $treeBlobs): array
    {
        $lacking = [];
        foreach ($stepFiles as $class => $path) {
            $blob = $path === null ? null : ($treeBlobs[$path] ?? null);
            if ($blob === null || ($trunkBlobs[$path] ?? null) !== $blob) {
                $lacking[] = $class;
            }
        }

        return $lacking;
    }

    /**
     * What git printed for the arguments in `$checkout`, given `$input` on its standard input, or
     * null when git could not run or failed.
     *
     * The input goes through a file, because git answers each line it reads as it reads it, and a
     * pipe that this process is still writing while git's answers fill the other pipe holds both
     * processes waiting on each other. Its error output goes to the null device for the same reason.
     *
     * @param list<string> $arguments
     */
    private static function runGit(string $checkout, array $arguments, string $input): ?string
    {
        $inputFile = tempnam(sys_get_temp_dir(), 'trunk-steps-');
        if ($inputFile === false || file_put_contents($inputFile, $input) === false) {
            return null;
        }
        try {
            $nullDevice = HostPlatform::current()->isWindows() ? 'NUL' : '/dev/null';
            $git = @proc_open(
                ['git', '-C', $checkout, ...$arguments],
                [0 => ['file', $inputFile, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $nullDevice, 'w']],
                $pipes,
                null,
                null,
                ['bypass_shell' => true],
            );
            if (!is_resource($git)) {
                return null;
            }
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);

            return proc_close($git) === 0 ? $output : null;
        } finally {
            @unlink($inputFile);
        }
    }
}
