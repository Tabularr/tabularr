<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\AppTagChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins how the Save form's app tag changes are read and refused. */
final class AppTagChangeTest extends TestCase
{
    public function testAPayloadIsTrimmedDeduplicatedAndEmptyEntriesDropped(): void
    {
        $parsed = AppTagChange::listFromPayload([
            ['connection_id' => '3', 'add' => [' 5 ', '5', ''], 'remove' => '9', 'create' => ['Keep Forever']],
            ['connection_id' => 4, 'add' => [], 'remove' => []],
            ['connection_id' => 5, 'send' => ['12', 12, 0, -1]],
        ]);

        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        self::assertEquals([new AppTagChange(3, ['5'], ['9'], ['Keep Forever']), new AppTagChange(5, send: [12])], $parsed->getValue());
    }

    public function testAnEntryWithNothingToChangeIsEmpty(): void
    {
        self::assertSame(
            [true, false, false],
            [(new AppTagChange(1))->isEmpty(), (new AppTagChange(1, create: ['x']))->isEmpty(), (new AppTagChange(1, send: [3]))->isEmpty()],
        );
    }

    #[DataProvider('refusedPayloads')]
    public function testARefusedPayloadNamesItsProblem(mixed $payload, string $message): void
    {
        $parsed = AppTagChange::listFromPayload($payload);

        self::assertSame([false, $message], [$parsed->isSuccess(), $parsed->getMessage()]);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function refusedPayloads(): iterable
    {
        yield 'not a list' => [['connection_id' => 1], 'Connection tag changes must be a list.'];
        yield 'a scalar' => ['x', 'Connection tag changes must be a list.'];
        yield 'an entry that is not an object' => [[1], 'Each connection tag change must be an object.'];
        yield 'no connection' => [[['add' => ['1']]], 'Each connection tag change names a connection.'];
        yield 'a connection twice' => [[['connection_id' => 1, 'add' => ['1']], ['connection_id' => 1, 'remove' => ['2']]], 'Each connection appears once in the connection tag changes.'];
        yield 'added and removed' => [[['connection_id' => 1, 'add' => ['1'], 'remove' => ['1']]], 'A tag cannot be added and removed in one save.'];
        yield 'a long name' => [[['connection_id' => 1, 'create' => [str_repeat('a', 81)]]], 'A new tag name must be 80 characters or fewer.'];
        yield 'a name that is not UTF-8' => [[['connection_id' => 1, 'create' => ["Caf\xe9"]]], 'A new tag name must be valid UTF-8 text.'];
        yield 'a control character beside a byte that is not UTF-8' => [[['connection_id' => 1, 'create' => ["a\x07\xe9"]]], 'A new tag name must be valid UTF-8 text.'];
        yield 'a control character' => [[['connection_id' => 1, 'create' => ["a\x07b"]]], 'A new tag name cannot contain control characters.'];
    }
}
