<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Tasks\System\FailedRunLine;
use PHPUnit\Framework\TestCase;

/**
 * A failed run's line names the kind of failure in Tabularr's words, a full disk before a folder
 * because a full disk is the one a person can fix at once, and leaves the system's message out.
 */
final class FailedRunLineTest extends TestCase
{
    public function testEachKindOfFailureReadsAsASentenceWithoutTheSystemsMessage(): void
    {
        $line = static fn(Result $failure): string => FailedRunLine::of('The support export', 'it wrote no new file', 'Export Support Database', $failure);

        self::assertSame(
            'The support export failed, because a disk was full, so it wrote no new file. Free some space, then run Export Support Database again.',
            $line(Result::fileSystemFailure('fwrite(): write of 8192 bytes failed with errno=28 No space left on device')),
        );
        self::assertSame(
            NameMark::fromStars('The support export failed, because Tabularr could not use a folder or a file it needs, so it wrote no new file. The run\'s *Run Info* names it.'),
            $line(Result::fileSystemFailure('Failed to create the support export folder: /data/<b>support</b>')),
        );
        self::assertSame(
            NameMark::fromStars('The support export failed, so it wrote no new file. The run\'s *Run Info* says why.'),
            $line(Result::databaseFailure('UNIQUE constraint failed: api_tokens.token')),
        );
    }
}
