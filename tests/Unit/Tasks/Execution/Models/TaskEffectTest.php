<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEffect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A task's effect follows from its declarations, and the riskier answer wins where two fit.
 */
final class TaskEffectTest extends TestCase
{
    /** @return iterable<string, array{array<string, bool|string>, TaskEffect|null}> */
    public static function declarations(): iterable
    {
        yield 'a system task has none' => [['scope' => TaskDefinition::SCOPE_SYSTEM, 'writesFiles' => true], null];
        yield 'writing nothing reports only' => [['writesFiles' => false, 'mutatesFiles' => false], TaskEffect::ReportOnly];
        yield 'a connected app change writes no file' => [['writesFiles' => false, 'mutatesFiles' => false, 'changesConnectedApps' => true], TaskEffect::ConnectedApps];
        yield 'a new file beside the original adds files' => [['mutatesFiles' => false], TaskEffect::AddsFiles];
        yield 'deleting files Tabularr wrote removes files' => [['mutatesFiles' => false, 'deletesWrittenFiles' => true], TaskEffect::RemovesFiles];
        yield 'deleting files Tabularr wrote outranks adding files' => [['deletesWrittenFiles' => true, 'mutatesFiles' => false, 'writesFiles' => true], TaskEffect::RemovesFiles];
        yield 'a rename' => [['renamesOnly' => true], TaskEffect::Renames];
        yield 'a rename outranks an in-place edit' => [['renamesOnly' => true, 'keepsNoCopy' => true], TaskEffect::Renames];
        yield 'an edit with no copy and no undo' => [['keepsNoCopy' => true], TaskEffect::Irreversible];
        yield 'an undo makes an edit with no copy reversible' => [['keepsNoCopy' => true, 'offersUndo' => true], TaskEffect::Modifies];
        yield 'a restore in File History makes an edit with no copy reversible' => [['keepsNoCopy' => true, 'fileHistoryRestores' => true], TaskEffect::Modifies];
        yield 'a replacement keeps the original in the trash' => [[], TaskEffect::Modifies];
        yield 'lossy is a marker, not an effect' => [['lossy' => true], TaskEffect::Modifies];
    }

    /** @param array<string, bool|string> $declared */
    #[DataProvider('declarations')]
    public function testEffectFollowsTheDeclarations(array $declared, ?TaskEffect $expected): void
    {
        self::assertSame($expected, self::definition($declared)->effect());
    }

    public function testThePayloadCarriesTheEffectAndTheMarkers(): void
    {
        $payload = self::definition(['lossy' => true, 'experimental' => 'New cut detection.'])->toArray();

        self::assertSame(['modifies', true, 'New cut detection.'], [$payload['effect'], $payload['lossy'], $payload['experimental']]);
    }

    public function testOnlyIrreversibleWarns(): void
    {
        $warning = array_values(array_filter(TaskEffect::cases(), static fn(TaskEffect $effect): bool => $effect->warns()));

        self::assertSame([TaskEffect::Irreversible], $warning);
    }

    /** Each label is one or two words in sentence case, and each tooltip is one sentence. */
    public function testEveryEffectHasAShortLabelAndASentence(): void
    {
        foreach (TaskEffect::cases() as $effect) {
            $words = explode(' ', $effect->label());
            self::assertLessThanOrEqual(2, count($words), $effect->label());
            self::assertSame(ucfirst(strtolower($effect->label())), $effect->label(), 'sentence case: ' . $effect->label());
            self::assertMatchesRegularExpression('/^[A-Z][^.]*\.$/', $effect->description(), $effect->name);
        }
    }

    /** @param array<string, bool|string> $declared */
    private static function definition(array $declared): TaskDefinition
    {
        $flag = static fn(string $name, bool $default = false): bool => (bool) ($declared[$name] ?? $default);

        return new TaskDefinition(
            key: 'a1b2c3d4',
            className: 'App\Tasks\User\MyTask',
            label: 'My Task',
            description: '',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: (string) ($declared['scope'] ?? TaskDefinition::SCOPE_USER),
            optionsSchema: [],
            defaultOptions: [],
            offersUndo: $flag('offersUndo'),
            mutatesFiles: $flag('mutatesFiles', true),
            writesFiles: $flag('writesFiles', true),
            lossy: $flag('lossy'),
            keepsNoCopy: $flag('keepsNoCopy'),
            fileHistoryRestores: $flag('fileHistoryRestores'),
            renamesOnly: $flag('renamesOnly'),
            changesConnectedApps: $flag('changesConnectedApps'),
            deletesWrittenFiles: $flag('deletesWrittenFiles'),
            experimental: (string) ($declared['experimental'] ?? ''),
        );
    }
}
