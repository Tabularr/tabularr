<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Where a media manager lists the item a title holds a row for, read by the id the row stores.
 *
 * {@see MediaManagerTitleListings} holds one service per type. A library scan asks it before a
 * title whose folder is gone moves to a new folder, see docs/MEDIA_IDENTITY.md "A title folder
 * moved outside the app keeps its title".
 */
interface MediaManagerTitleListing extends ConnectionPort
{
    /**
     * Whether the connection serving `$folder` lists, at `$folder`, the item that the title at
     * `$titlePath` holds a row of that connection for. A title with no such row, or an item the
     * service no longer holds, is false. A request the service did not answer is a failure.
     *
     * @return Result<bool>
     */
    public function listsTitleAt(string $titlePath, string $folder): Result;

    /**
     * Whether the connection serving `$titlePath` holds a title at that folder now, asked by the
     * id the title's row stores and then by the id in the folder's name, so a title it took up
     * again after letting it go is found too. The question sends the service nothing to change.
     * A folder no connection serves, and a title the service holds nowhere or at another folder,
     * is false. A request the service did not answer is a failure.
     *
     * @return Result<bool>
     */
    public function holdsTitle(string $titlePath): Result;
}
