<?php

declare(strict_types=1);

namespace App\Backup\SupportExport;

use App\Config\AppDataRoot;
use App\Core\Files\FolderListing;
use App\Core\Utils\GzipFile;

/**
 * The finished files of the two support exports, which Settings, Logs lists with a Download
 * button each.
 *
 * Export Support Database keeps one library file and one file of task logs and events, and
 * Export Support Logs keeps one log archive, because each run removes the files of the run
 * before it. A file a run is still writing ends in `.tmp` and is never listed. A download
 * serves a name only when it is one of the listed files, so a request reaches nothing else in
 * the support folder and nothing outside it.
 */
final readonly class SupportExportFiles
{
    /** The button of the task-log half of a database export. */
    private const string TASK_LOGS_BUTTON = 'Download Task Logs and Events';

    /** @param string|null $directory The support folder, or null for the one under the data root. */
    public function __construct(private ?string $directory = null) {}

    /**
     * The files of the newest Export Support Database run, the library file first.
     *
     * @return list<array{name: string, button: string, size_bytes: int}>
     */
    public function database(): array
    {
        $files = [];
        foreach ($this->names() as $name) {
            if (!str_starts_with($name, SupportExportService::NAME_PREFIX)
                || !(str_ends_with($name, '.db') || str_ends_with($name, '.db' . GzipFile::SUFFIX))) {
                continue;
            }
            $tasks = str_contains($name, SupportExportService::RUNTIME_SUFFIX . '.db');
            $files[] = ['name' => $name, 'button' => $tasks ? self::TASK_LOGS_BUTTON : 'Download Library', 'size_bytes' => $this->size($name)];
        }
        usort($files, static fn(array $a, array $b): int => [$a['button'] === self::TASK_LOGS_BUTTON, $a['name']] <=> [$b['button'] === self::TASK_LOGS_BUTTON, $b['name']]);

        return $files;
    }

    /**
     * The archive of the newest Export Support Logs run.
     *
     * @return list<array{name: string, button: string, size_bytes: int}>
     */
    public function logs(): array
    {
        $files = [];
        foreach ($this->names() as $name) {
            if (str_starts_with($name, SupportLogExportService::NAME_PREFIX) && str_ends_with($name, '.log' . GzipFile::SUFFIX)) {
                $files[] = ['name' => $name, 'button' => 'Download Logs', 'size_bytes' => $this->size($name)];
            }
        }

        return $files;
    }

    /** The full path of `$name` when it is one of the listed files, or null. */
    public function downloadPath(string $name): ?string
    {
        foreach ([...$this->database(), ...$this->logs()] as $file) {
            if ($file['name'] === $name) {
                return $this->folder() . '/' . $name;
            }
        }

        return null;
    }

    /** @return list<string> The names of the plain files in the support folder, sorted. */
    private function names(): array
    {
        $folder = $this->folder();
        $entries = is_dir($folder) ? (FolderListing::scan($folder) ?: []) : [];

        return array_values(array_filter($entries, static fn(string $name): bool => is_file($folder . '/' . $name)));
    }

    private function size(string $name): int
    {
        return (int) (@filesize($this->folder() . '/' . $name) ?: 0);
    }

    private function folder(): string
    {
        return rtrim($this->directory ?? AppDataRoot::supportExportDir(), '/\\');
    }
}
