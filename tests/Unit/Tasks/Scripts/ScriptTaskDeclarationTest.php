<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\Json;
use App\Core\ValueCatalog;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Scripts\ScriptTaskDeclaration;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use PHPUnit\Framework\TestCase;

/** A declaration written as the probe's JSON and read back into the same attribute and definition. */
final class ScriptTaskDeclarationTest extends TestCase
{
    private static function roundTrip(ScriptTaskDeclaration $declaration): ScriptTaskDeclaration
    {
        $json = Json::encodeValue($declaration->toArray(), ScriptTaskProbeAnswer::JSON_FLAGS);
        self::assertIsString($json);
        $error = null;
        $decoded = Json::decodeValue($json, $error);
        self::assertIsArray($decoded, (string) $error);
        $read = ScriptTaskDeclaration::fromArray($decoded);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    /**
     * Every built-in user task's attribute survives the trip, so the encoding knows every enum
     * an attribute holds, and a float default keeps its type.
     */
    public function testEveryBuiltInAttributeReadsBackUnchanged(): void
    {
        $scanner = new TaskClassScanner();
        $checked = 0;
        foreach ((new TaskRegistry())->all() as $definition) {
            if ($definition->getScope() !== TaskDefinition::SCOPE_USER) {
                continue;
            }
            $attribute = $scanner->getAttribute($definition->getClassName());
            self::assertNotNull($attribute);
            $declaration = new ScriptTaskDeclaration($definition->getClassName(), $attribute);

            self::assertEquals($attribute, self::roundTrip($declaration)->task, $definition->getLabel());
            $checked++;
        }

        self::assertGreaterThan(60, $checked);
    }

    /** A settings file carries a script task's row ids by the kind its option declares, which its stored declaration keeps. */
    public function testAnOptionKeepsTheKindOfItsRowIds(): void
    {
        $task = new Task(
            key: '9e0c41aa',
            label: 'Fixture Task',
            writesFiles: false,
            defaults: ['library_ids' => [], 'connection_ids' => []],
            optionsSchema: [
                ['key' => 'library_ids', 'type' => 'tag-input', 'label' => 'Libraries', RowReference::KEY => RowReference::Library],
                ['key' => 'connection_ids', 'type' => 'tag-input', 'label' => 'Connections', 'suggest' => ValueCatalog::Connection],
            ],
        );
        $read = self::roundTrip(new ScriptTaskDeclaration('Tabularr\ScriptTasks\Fixture', $task))->task;

        self::assertSame(
            [RowReference::Library, RowReference::Connection],
            array_map(static fn(mixed $field): ?RowReference => RowReference::ofField(is_array($field) ? $field : []), array_values($read->optionsSchema)),
        );
    }

    public function testTheDefinitionReadBackIsTheRegistrysOwn(): void
    {
        $task = new Task(
            key: '9e0c41aa',
            label: 'Fixture Task',
            writesFiles: false,
            category: 'find',
            defaults: ['ratio' => 30.0, 'languages' => []],
            optionsSchema: [['key' => 'languages', 'type' => 'tag-input', 'label' => 'Languages', 'suggest' => ValueCatalog::Language]],
            resultProfile: TaskResultProfile::Finder,
        );
        $read = self::roundTrip(new ScriptTaskDeclaration('Tabularr\ScriptTasks\Fixture', $task));

        self::assertEquals(TaskRegistry::fromAttribute('Tabularr\ScriptTasks\Fixture', $task), $read->definition());
        self::assertSame(30.0, $read->task->defaults['ratio']);
        $field = $read->task->optionsSchema[0];
        self::assertIsArray($field);
        self::assertSame(ValueCatalog::Language, $field['suggest'] ?? null);
        self::assertSame(TaskResultProfile::Finder, $read->task->resultProfile);
    }

    /** A script's label declarations survive the stored answer, and a row stored before they existed takes their defaults. */
    public function testTheLabelDeclarationsReadBackAndAnOlderRowTakesTheirDefaults(): void
    {
        $task = new Task(key: '9e0c41ab', label: 'Fixture Edit', writesFiles: true, keepsNoCopy: true, lossy: true, experimental: 'Its encoder settings are new.');
        $read = self::roundTrip(new ScriptTaskDeclaration('Tabularr\ScriptTasks\FixtureEdit', $task))->definition('FixtureEdit.php');

        self::assertSame(['irreversible', true, 'Its encoder settings are new.'], [$read->effect()?->value, $read->isLossy(), $read->experimentalReason()]);

        $stored = (new ScriptTaskDeclaration('Tabularr\ScriptTasks\FixtureEdit', $task))->toArray();
        unset($stored['task']['lossy'], $stored['task']['keepsNoCopy'], $stored['task']['renamesOnly'], $stored['task']['changesConnectedApps'], $stored['task']['experimental']);
        $older = ScriptTaskDeclaration::fromArray($stored);

        self::assertTrue($older->isSuccess(), $older->getMessage());
        self::assertSame(['modifies', false, ''], [$older->getValue()->definition()->effect()?->value, $older->getValue()->task->lossy, $older->getValue()->task->experimental]);
    }

    public function testAnArrayWithoutAClassAndTaskIsRefused(): void
    {
        self::assertTrue(ScriptTaskDeclaration::fromArray(['task' => []])->isFailure());
        self::assertTrue(ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => 'no'])->isFailure());
    }

    public function testAMissingRequiredArgumentIsRefused(): void
    {
        $refused = self::refusalOf(ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => ['key' => '9e0c41aa', 'label' => 'X']]));

        self::assertStringContainsString('has no writesFiles', $refused);
    }

    public function testAnArgumentOfTheWrongTypeIsRefused(): void
    {
        $refused = self::refusalOf(ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => ['key' => '9e0c41aa', 'label' => 'X', 'writesFiles' => 'yes']]));

        self::assertStringContainsString('has a writesFiles of the wrong type', $refused);
    }

    public function testAnUnknownResultProfileIsRefused(): void
    {
        $refused = self::refusalOf(ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => ['key' => '9e0c41aa', 'label' => 'X', 'writesFiles' => false, 'resultProfile' => 'loud']]));

        self::assertStringContainsString('has a resultProfile of the wrong type', $refused);
    }

    public function testAnUnknownToolIsRefused(): void
    {
        $refused = self::refusalOf(ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => ['key' => '9e0c41aa', 'label' => 'X', 'writesFiles' => false, 'requiredTools' => ['nope']]]));

        self::assertStringContainsString('has a requiredTools of the wrong type', $refused);
    }

    public function testTheConnectionDeclarationsReadBackAndAnUnknownRoleIsRefused(): void
    {
        $task = ['key' => '9e0c41aa', 'label' => 'X', 'writesFiles' => false, 'requiredConnections' => ['MediaManager'], 'connectionKinds' => ['series']];
        $read = ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => $task]);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['MediaManager'], $read->getValue()->toArray()['task']['requiredConnections']);
        self::assertSame(['series'], $read->getValue()->toArray()['task']['connectionKinds']);
        self::assertStringContainsString(
            'has a requiredConnections of the wrong type',
            self::refusalOf(ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => ['requiredConnections' => ['Sonarr']] + $task])),
        );
        self::assertStringContainsString(
            'has a connectionKinds of the wrong type',
            self::refusalOf(ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => ['connectionKinds' => ['film']] + $task])),
        );
    }

    public function testAnUnknownArgumentIsRefused(): void
    {
        $refused = self::refusalOf(ScriptTaskDeclaration::fromArray(['class' => 'X', 'task' => ['key' => '9e0c41aa', 'label' => 'X', 'writesFiles' => false, 'loud' => true]]));

        self::assertStringContainsString('has the unknown arguments loud', $refused);
    }

    /**
     * Asserts the result is a refusal and answers its message.
     *
     * @param Result<ScriptTaskDeclaration> $result
     */
    private static function refusalOf(Result $result): string
    {
        self::assertTrue($result->isFailure(), 'Expected a refusal, got: ' . $result->getMessage());

        return $result->getMessage();
    }
}
