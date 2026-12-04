<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * What the matcher's last attempt for a title came to.
 *
 * | Case | Meaning |
 * |---|---|
 * | `Accepted` | One candidate passed every threshold and was stored as a `search` match |
 * | `Review` | Candidates were found and wait in Metadata Matches |
 * | `NotFound` | The provider found nothing for the folder's name |
 */
enum MetadataProviderMatchState: string
{
    case Accepted = 'accepted';
    case Review = 'review';
    case NotFound = 'not_found';
}
