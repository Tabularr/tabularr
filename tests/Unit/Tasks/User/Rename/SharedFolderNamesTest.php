<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Tasks\User\Rename\SharedFolderNames;
use PHPUnit\Framework\TestCase;

/** {@see SharedFolderNames}: the titles of one run that would get one new folder name. */
final class SharedFolderNamesTest extends TestCase
{
    public function testEachTitleThatWouldShareANameNamesAnother(): void
    {
        $shared = SharedFolderNames::among([
            '/tv/Alpha One' => '/tv/Alpha...',
            '/tv/Alpha Two' => '/tv/Alpha...',
            '/tv/Alpha Six' => '/tv/ALPHA...',
            '/tv/Beta One'  => '/tv/Beta...',
            '/tv2/Beta Two' => '/tv2/Beta...',
        ]);

        self::assertSame('Alpha Two', $shared->otherThan('/tv/Alpha One'));
        self::assertSame('Alpha One', $shared->otherThan('/tv/Alpha Two'));
        self::assertSame('Alpha One', $shared->otherThan('/tv/Alpha Six'), 'a share can ignore the letter case that tells the two names apart');
        self::assertNull($shared->otherThan('/tv/Beta One'), 'the same name in another folder is free');
        self::assertNull($shared->otherThan('/tv2/Beta Two'));
        self::assertNull(SharedFolderNames::none()->otherThan('/tv/Alpha One'));
    }
}
