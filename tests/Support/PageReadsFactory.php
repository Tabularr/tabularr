<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\PageReads;
use App\Core\Platform\HostPlatform;

/** The page reads of a system that moves a file while it is read, so a test about something else writes no record of its read. */
final class PageReadsFactory
{
    public static function none(): PageReads
    {
        return new PageReads(FileTransferFactory::silentLogger(), HostPlatform::Linux);
    }
}
