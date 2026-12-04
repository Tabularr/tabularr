<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Process\ExternalTool;
use App\Core\Process\ManagedToolLocations;

/**
 * Answers {@see ManagedToolLocations} from the pinned catalog.
 *
 * The adapter half of the port. It knows the two halves of the layout that Core does not,
 * which package ships a tool and where inside that package the executable sits, and hands
 * back a plain path.
 *
 * It consults the catalog rather than the install marker. The catalog describes the layout
 * of the version pinned now, so straight after a version bump this can name a path belonging
 * to a release that is not installed yet. The locator's own existence check settles that,
 * and a pinned layout with nothing at it is the state an Update button needs to see.
 */
final class CatalogManagedToolLocations implements ManagedToolLocations
{
    public function __construct(private readonly ToolDownloadCatalog $catalog) {}

    public function pathFor(ExternalTool $tool): ?string
    {
        return ManagedToolPaths::executablePath($tool, $this->catalog);
    }
}
