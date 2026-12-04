<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What {@see UploadStaging::append()} did with one chunk.
 *
 * Only `Accepted` wrote anything that stays. The other two leave the staging file as it
 * was before the request, and both are answered with the byte count the sender resumes
 * from.
 */
enum ChunkStatus: string
{
    /** The chunk was written at the offset the sender named and its checksum matched. */
    case Accepted = 'accepted';

    /** The staging file does not end where the sender thought, or another request holds it. */
    case OffsetMismatch = 'offset_mismatch';

    /** The bytes that arrived do not match the checksum or length the sender declared. */
    case ChecksumMismatch = 'checksum_mismatch';
}
