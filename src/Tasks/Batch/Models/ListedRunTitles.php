<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

/**
 * The title folders of a run that holds its whole list, grouped from the list by the title folder a
 * closure gives each file.
 */
final class ListedRunTitles implements RunTitles
{
    /** @param array<string, list<string>> $filesByTitle each title folder's files, in the order of its first file */
    private function __construct(private readonly array $filesByTitle) {}

    /**
     * @param list<string> $files The run's files, in its order.
     * @param \Closure(string): string $titleOf The title folder of a file, '' for none.
     */
    public static function of(array $files, \Closure $titleOf): self
    {
        $filesByTitle = [];
        foreach ($files as $file) {
            $filesByTitle[$titleOf($file)][] = $file;
        }

        return new self(array_combine(array_map(strval(...), array_keys($filesByTitle)), array_values($filesByTitle)));
    }

    #[\Override]
    public function titles(): iterable
    {
        foreach ($this->filesByTitle as $titlePath => $files) {
            yield new RunTitle($titlePath, $files[0], count($files));
        }
    }

    #[\Override]
    public function filesOf(array $titlePaths): array
    {
        if (count($titlePaths) === 1) {
            return $this->filesByTitle[$titlePaths[0]] ?? [];
        }
        $wanted = array_flip($titlePaths);
        $files = [];
        foreach ($this->filesByTitle as $titlePath => $titleFiles) {
            if (isset($wanted[$titlePath])) {
                array_push($files, ...$titleFiles);
            }
        }

        return $files;
    }
}
