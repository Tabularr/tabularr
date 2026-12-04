<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Web\Api\V1\Resources\FileHistoryResource;
use App\Web\Api\V1\Resources\JobFileResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A file's history names what a run did in the words a job file's `state` uses, and no other. */
final class FileHistoryStateTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function dispositions(): iterable
    {
        yield 'read and left' => ['evaluated', 'unchanged'];
        yield 'none recorded' => ['', 'unchanged'];
        yield 'changed' => ['changed', 'changed'];
        yield 'a tag written to the media manager' => ['media_manager_tag_added', 'changed'];
        yield 'an error' => ['error', 'failed'];
        yield 'skipped' => ['skipped', 'skipped'];
        yield 'processing' => ['processing', 'processing'];
        yield 'staged' => ['staged', 'staged'];
    }

    #[DataProvider('dispositions')]
    public function testEachDispositionIsAJobFileState(string $stored, string $state): void
    {
        self::assertSame($state, FileHistoryResource::state($stored));
        self::assertContains($state, JobFileResource::STATES);
    }
}
