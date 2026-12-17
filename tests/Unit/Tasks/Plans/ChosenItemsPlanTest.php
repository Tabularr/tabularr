<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\ChosenItemsEntry;
use App\Tasks\Plans\ChosenItemsPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * The plan Keep Tracks and Choose Parts run a task again with: for each file, the items a person
 * chose, each by its ID with whether it is kept, in the person's order.
 */
final class ChosenItemsPlanTest extends TestCase
{
    use AssertsResults;

    public function testAnEntryKeepsItsItemsInThePersonsOrder(): void
    {
        $plan = self::assertSucceeded(ChosenItemsPlan::fromArray(['version' => 1, 'entries' => [[
            'media_file_id' => 40,
            'path' => '/movies/Film/Film pt1.mkv',
            'items' => [['id' => 'part:1', 'kept' => true], ['id' => 'part:3', 'kept' => true], ['id' => 'part:2', 'kept' => false]],
        ]]]));

        $entry = $plan->entries()[0];
        self::assertInstanceOf(ChosenItemsEntry::class, $entry);
        self::assertSame(['/movies/Film/Film pt1.mkv'], $plan->targetPaths());
        self::assertSame(['part:1', 'part:3'], $entry->keptInOrder());
        self::assertTrue($entry->keeps('part:3'));
        self::assertFalse($entry->keeps('part:2'));
        self::assertFalse($entry->keeps('part:9'));
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function badItems(): iterable
    {
        yield 'no items' => [[]];
        yield 'an ID twice' => [[['id' => 'stream:2', 'kept' => true], ['id' => 'stream:2', 'kept' => false]]];
        yield 'an empty ID' => [[['id' => '', 'kept' => true]]];
        yield 'no kept flag' => [[['id' => 'stream:2']]];
    }

    /** @param array<mixed> $items */
    #[DataProvider('badItems')]
    public function testAnEntryWithoutAClearChoiceIsRefused(array $items): void
    {
        $result = ChosenItemsPlan::fromArray(['version' => 1, 'entries' => [['media_file_id' => 40, 'path' => '/tv/a.mkv', 'items' => $items]]]);

        self::assertTrue($result->isFailure());
        self::assertSame('A plan entry lists its items, each with an ID and whether it is kept, and each ID once.', $result->getMessage());
    }
}
