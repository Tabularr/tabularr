<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\FirstScanHold;
use App\Tasks\Jobs\UnfinishedFirstScans;

/**
 * The libraries the first scan notice names: each with a path whose first scan has not
 * started, which the folder watcher and the connections' triggers leave alone until it does,
 * and each whose first scan a failed or canceled scan, or a scan that completed with errors,
 * left unfinished. The Media page and Settings → Libraries render it through `partials/first-scan-notice.php`.
 */
final readonly class FirstScanNotice
{
    public function __construct(
        private FirstScanHold $firstScanHold,
        private UnfinishedFirstScans $unfinishedFirstScans,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The libraries to name, in name order, or none when every library has started its first
     * scan or the read failed.
     *
     * @return list<array{id: int, name: string}>
     */
    public function libraries(): array
    {
        $paths = $this->firstScanHold->notStartedPaths()->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return [];
        }
        $libraries = [];
        foreach ($paths->getValue() as $path) {
            $libraries[$path['library_id']] = ['id' => $path['library_id'], 'name' => $path['name']];
        }

        return array_values($libraries);
    }

    /**
     * The libraries whose first scan started and did not finish because a scan that reached
     * them ended failed, canceled, or completed with errors, in name order, less those in `$notStarted`, which the
     * notice already names as not scanned yet. None when the read failed.
     *
     * @param list<array{id: int, name: string}> $notStarted The libraries {@see libraries()} answered.
     * @return list<array{id: int, name: string}>
     */
    public function unfinishedLibraries(array $notStarted): array
    {
        $unfinished = $this->unfinishedFirstScans->libraries();
        if ($unfinished->isFailure()) {
            return [];
        }
        $named = array_column($notStarted, 'id');

        return array_values(array_filter($unfinished->getValue(), static fn(array $library): bool => !in_array($library['id'], $named, true)));
    }
}
