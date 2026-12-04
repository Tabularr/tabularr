<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TaskOptionNames;
use PHPUnit\Framework\TestCase;

/**
 * A task option's description sets each name of another option, and each name of its own
 * choices, apart as a name, as a Settings description does. A one-word choice of another option,
 * such as ASS or TVDB, is left as it is, because the same word is usually a format or a service
 * there rather than the choice.
 */
final class TaskOptionNamesTest extends TestCase
{
    public function testADescriptionNamesItsOwnChoicesAndTheTasksOtherOptions(): void
    {
        $names = self::namesOf(TaskOptionNames::marked([
            [
                'key' => 'found', 'label' => 'Found Files', 'type' => 'select',
                'options' => [['value' => 'list', 'label' => 'List Only'], ['value' => 'record', 'label' => 'Record in Trash'], ['value' => 'delete', 'label' => 'Delete']],
                'description' => 'List Only names each file, Record in Trash lists them in Trash, and Delete removes them, whatever Dry Run says.',
            ],
            ['key' => 'dry', 'label' => 'Dry Run', 'type' => 'checkbox', 'description' => 'Changes nothing. Found Files still lists.'],
            [
                'key' => 'format', 'label' => 'Format', 'type' => 'select',
                'options' => [['value' => 'ass', 'label' => 'ASS'], ['value' => 'srt', 'label' => 'SRT Only']],
                'description' => 'The format to write.',
            ],
            ['key' => 'note', 'label' => 'Note', 'type' => 'text', 'description' => 'An ASS file keeps its styles, unlike SRT Only, and Format is read first.'],
            ['key' => 'plain', 'label' => 'Plain', 'type' => 'text'],
        ]));

        self::assertSame([['Record in Trash', 'List Only', 'Dry Run', 'Delete'], ['Found Files'], null, ['SRT Only', 'Format'], null], $names);
    }

    public function testANameIsFoundOnlyAsWholeWordsAndInItsOwnCapitals(): void
    {
        $names = self::namesOf(TaskOptionNames::marked([
            ['key' => 'a', 'label' => 'Score', 'type' => 'number', 'description' => 'The score of a file.'],
            ['key' => 'b', 'label' => 'Target', 'type' => 'number', 'description' => 'Files under the Scoreboard or a score are left.'],
        ]));

        self::assertSame([null, null], $names);
    }

    public function testAWarningIsSearchedAsTheDescriptionIs(): void
    {
        $names = self::namesOf(TaskOptionNames::marked([
            ['key' => 'a', 'label' => 'Keep Chapters', 'type' => 'checkbox', 'description' => 'Chapters stay.', 'warning' => 'Strip Tags removes them anyway.'],
            ['key' => 'b', 'label' => 'Strip Tags', 'type' => 'checkbox'],
        ]));

        self::assertSame([['Strip Tags'], null], $names);
    }

    /**
     * The `names` of each field, or null for a field that has none.
     *
     * @param list<mixed> $schema
     * @return list<mixed>
     */
    private static function namesOf(array $schema): array
    {
        return array_map(static fn(mixed $field): mixed => is_array($field) ? ($field['names'] ?? null) : null, $schema);
    }
}
