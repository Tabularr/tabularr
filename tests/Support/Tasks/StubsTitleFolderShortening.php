<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Models\Result;
use App\Tasks\User\Rename\TitleFolderShortening;

/**
 * A {@see TitleFolderShortening} for a test of Shorten Long Paths for Windows that leaves Shorten
 * the Title Folder off: it moves no folder, plans nothing, and records each shortened name.
 */
trait StubsTitleFolderShortening
{
    private static function inertTitleFolders(): TitleFolderShortening
    {
        $titleFolders = self::createStub(TitleFolderShortening::class);
        $titleFolders->method('recordShortened')->willReturn(Result::successWithInt(1));

        return $titleFolders;
    }
}
