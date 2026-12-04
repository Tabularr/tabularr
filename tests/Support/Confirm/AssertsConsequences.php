<?php

declare(strict_types=1);

namespace Tests\Support\Confirm;

use App\Web\Confirm\Consequence;

/**
 * Holds a confirm's lines to what its action writes.
 *
 * A write no line declares fails, and so does a line whose writes the action no longer makes.
 * See docs/CODING_STANDARDS.md "A confirm that destroys data".
 */
trait AssertsConsequences
{
    /**
     * @param list<Consequence> $consequences the lines the confirm shows
     * @param list<string> $writes what {@see WriteRecorder::during()} recorded
     * @param array<string, string> $unlisted a write that loses the reader nothing, as `table` for
     *                                        any write to it or as the write itself, and why
     */
    private static function assertConfirmListsTheWrites(array $consequences, array $writes, array $unlisted): void
    {
        self::assertNotSame([], $writes, 'The action wrote nothing, so this test proves nothing.');
        self::assertNotSame([], $consequences);

        $declared = array_merge(...array_map(static fn(Consequence $consequence): array => $consequence->writes(), $consequences));
        $covered = static function (string $write) use ($unlisted): bool {
            foreach (array_keys($unlisted) as $name) {
                if ($write === $name || str_starts_with($write, $name . '.')) {
                    return true;
                }
            }

            return false;
        };

        $unnamed = array_values(array_filter(array_diff($writes, $declared), static fn(string $write): bool => !$covered($write)));
        self::assertSame([], $unnamed, 'The action writes these and no line of its confirm says so. Add each to the line that covers it, or add a line: ' . implode(', ', $unnamed));

        $unwritten = array_values(array_diff($declared, $writes));
        self::assertSame([], $unwritten, 'The confirm declares these and the action does not write them: ' . implode(', ', $unwritten));

        $lost = array_filter(array_keys($unlisted), static fn(string $name): bool => array_filter(
            $writes,
            static fn(string $write): bool => $write === $name || str_starts_with($write, $name . '.'),
        ) === []);
        self::assertSame([], array_values($lost), 'The test excuses these and the action does not write them: ' . implode(', ', $lost));

        foreach ($consequences as $consequence) {
            self::assertNotSame([], $consequence->writes());
            self::assertNotSame('', trim($consequence->text()));
        }
    }
}
