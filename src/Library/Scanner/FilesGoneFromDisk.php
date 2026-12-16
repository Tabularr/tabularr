<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Registry\LibraryRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\PathNormalizer;

/**
 * Which of some paths hold no file because the file is gone, told apart from a path Tabularr
 * cannot reach, by the rule a library scan marks a file missing by.
 *
 * A media server goes on listing a file at its old path until it scans its library, and the path
 * alone cannot say whether the file left or the disk did. The folder that held the file answers
 * where it is still there. Where it is gone too, as after Sonarr moved a series to another library
 * folder, the library folder the path lies in answers, and only while it lists something: a drive
 * or share that is not mounted often leaves its folder behind, empty, which is why
 * {@see ScanScopeResolver} takes no missing folder for a deleted one below an empty library folder.
 * A path in no library folder whose own folder is gone says nothing, because the connection that
 * gave it may lack a path mapping.
 *
 * Every question goes through {@see UnreachableRootGuard}, so a share that does not answer says
 * nothing and holds no page, and neither does a path under a folder where a share belongs and is
 * not mounted, which {@see AwayStorage} names as a scan judges it, even while another program wrote
 * into the bare folder.
 */
final class FilesGoneFromDisk
{
    public function __construct(
        private readonly UnreachableRootGuard $rootGuard,
        private readonly LibraryRegistry      $libraries,
    ) {}

    /**
     * The paths of `$paths` whose file is gone, as a set. A path that holds a file, and one nothing
     * is known of, is left out.
     *
     * @param list<string> $paths
     * @return array<string, true>
     */
    public function among(array $paths): array
    {
        $questions = [];
        $vouching = [];
        foreach ($paths as $path) {
            $root = $this->libraries->findLibraryOrWorkFolderPathForPath($path)?->path;
            $question = $root === null ? [DiskOps::IS_DIR, dirname($path)] : [DiskOps::HOLDS_ENTRIES, PathNormalizer::normalize($root)];
            $vouching[$path] = implode("\0", $question);
            $questions['file' . "\0" . $path] = [DiskOps::IS_FILE, $path];
            $questions[$vouching[$path]] = $question;
        }
        $answers = $this->answers($questions);
        $missing = array_values(array_filter($paths, static fn(string $path): bool => ($answers['file' . "\0" . $path] ?? null) === false && ($answers[$vouching[$path]] ?? false) === true));

        // A file below a folder this account may not open answers as a missing one does. One file
        // answers for its whole folder.
        $closed = [];
        foreach ($missing as $path) {
            $closed[dirname($path)] ??= [DiskOps::CLOSED_ABOVE, $path];
        }
        $refused = $this->answers($closed);

        return array_fill_keys(array_filter($missing, static fn(string $path): bool => ($refused[dirname($path)] ?? null) === false), true);
    }

    /**
     * What the disk answers to each question, by its key. A question that got no answer is left out.
     *
     * @param array<array-key, array{0: string, 1: string}> $questions
     * @return array<array-key, mixed>
     */
    private function answers(array $questions): array
    {
        $keys = array_keys($questions);
        $answers = [];
        foreach ($questions === [] ? [] : $this->rootGuard->ask(array_values($questions)) as $index => $answer) {
            $answers[$keys[$index]] = $answer;
        }

        return $answers;
    }
}
