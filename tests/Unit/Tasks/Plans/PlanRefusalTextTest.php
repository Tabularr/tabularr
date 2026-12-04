<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Tasks\Plans\CopyPlan;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\RenamePlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a dialog shows when it posts a plan a person can get wrong. It names no posted field. */
final class PlanRefusalTextTest extends TestCase
{
    /** @return iterable<string, array{Result<mixed>, string}> */
    public static function refusals(): iterable
    {
        $entry = ['media_file_id' => 1, 'path' => 'D:/m/old.mkv'];
        $rename = static fn(string $name): Result => RenamePlan::fromArray(['version' => 1, 'mode' => 'explicit', 'entries' => [$entry + ['new_name' => $name]]]);

        yield 'a move with no destination' => [MovePlan::fromArray(['version' => 1, 'destination_dir' => ' ', 'entries' => [$entry]]), 'Choose a destination folder.'];
        yield 'a copy with no destination' => [CopyPlan::fromArray(['version' => 1, 'destination_dir' => ' ', 'entries' => [$entry]]), 'Choose a destination folder.'];
        yield 'a rename with no name' => [$rename(''), 'Every file needs a new name.'];
        yield 'a rename into another folder' => [$rename('sub/dir.mkv'), 'A new name cannot contain a folder separator.'];
    }

    /** @param Result<mixed> $refused */
    #[DataProvider('refusals')]
    public function testARefusedPlanIsANoticeInWordsOfTheDialog(Result $refused, string $message): void
    {
        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame($message, $refused->getMessage());
        self::assertSame(LogLevel::Notice, $refused->getLogLevel());
    }
}
