<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Config\Model\SonarrSeriesType;

/**
 * One entry in a {@see RenamePlan}. It carries the base identity, the explicit target
 * basename in explicit mode or null in rules mode where the worker recomputes the name, and
 * the entry's zero-based number index, which drives sequential numbering in rules mode.
 *
 * `sidecars` is null unless an undo names the sidecars that go back with the file, each as
 * a path in the file's folder and the name it takes. One in the file's `Subs` folder names that
 * folder as it was. `plexPlaces` is what the app's `.plexmatch` said of files before the rename an
 * undo takes back, as `season:number` by path.
 */
final readonly class RenameEntry implements PlanEntryInterface
{
    public function __construct(
        public int     $mediaFileId,
        public string  $path,
        public ?string $newName,
        public int     $index,
        /** @var list<array{path: string, new_name: string, subfolder: string}>|null */
        public ?array  $sidecars = null,
        /** The folder an undo puts the file back in, or '' for the one it is in. */
        public string  $newFolder = '',
        /** @var array<string, string> */
        public array   $plexPlaces = [],
        /** The type Sonarr gives the file's series, for a plan of the Naming Formats. */
        public SonarrSeriesType $seriesType = SonarrSeriesType::Standard,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }
}
