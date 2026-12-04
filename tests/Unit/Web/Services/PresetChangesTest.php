<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Presenters\LibraryVocabulary;
use App\Web\Services\PresetChanges;
use PHPUnit\Framework\TestCase;

/**
 * What a newer version of a preset adds, changes, and removes, in the builders' words. A style has no lasting
 * id, so it is matched by its columns and its condition, and a filter's rule by all of it.
 */
final class PresetChangesTest extends TestCase
{
    /**
     * @param array<string, string> $decoration
     * @param list<array<string, mixed>> $when
     * @return array<string, mixed>
     */
    private static function style(string $value, array $decoration, array $when = []): array
    {
        return ['enabled' => true, 'columns' => [['source' => 'video', 'field' => 'hdr_format']], 'operator' => 'contains', 'values' => [$value], 'when' => $when, 'decoration' => $decoration];
    }

    public function testAStyleIsAddedChangedOrRemovedByItsColumnsAndCondition(): void
    {
        $before = ['styles' => [self::style('2094', ['fillColor' => 'style-pink']), self::style('HLG', ['textColor' => 'style-cyan']), self::style('PQ', ['textColor' => 'style-orange'])]];
        $after = ['styles' => [self::style('HDR Vivid', ['fillColor' => 'style-teal']), self::style('2094', ['fillColor' => 'style-red']), self::style('HLG', ['textColor' => 'style-cyan', 'borderColor' => 'style-cyan'])]];

        $changes = PresetChanges::between('style', $before, $after, new LibraryVocabulary(true));

        self::assertSame(['added', 'changed', 'changed', 'removed'], array_column($changes, 'change'));
        self::assertStringContainsString('“HDR Vivid”', $changes[0]['text']);
        self::assertStringContainsString('“2094”', $changes[1]['text']);
        self::assertNotSame('', $changes[1]['before']);
        self::assertNotSame($changes[1]['before'], $changes[1]['after']);
        self::assertStringNotContainsString('2094', $changes[1]['before'], 'The rule is said again in what changed.');
        self::assertStringContainsString('“PQ”', $changes[3]['text']);
    }

    public function testTheSameVersionChangesNothingWhateverItsIdsAndOrder(): void
    {
        $one = ['styles' => [['id' => 'a'] + self::style('HLG', ['textColor' => 'style-cyan'])]];
        $two = ['styles' => [['id' => 'b'] + self::style('HLG', ['textColor' => 'style-cyan'])]];

        self::assertSame([], PresetChanges::between('style', $one, $two, new LibraryVocabulary(true)));
        self::assertSame([], PresetChanges::between('column', [['key' => 'file.filename', 'enabled' => true]], [['key' => 'file.filename', 'enabled' => true]], new LibraryVocabulary(true)));
    }

    public function testAStyleThatIsOffIsNoneAndTwoAlikeAreMatchedOneToOne(): void
    {
        $twice = ['styles' => [self::style('HLG', ['textColor' => 'style-cyan']), self::style('HLG', ['textColor' => 'style-cyan'])]];
        $once = ['styles' => [self::style('HLG', ['textColor' => 'style-cyan']), ['enabled' => false] + self::style('PQ', [])]];

        self::assertSame(['removed'], array_column(PresetChanges::between('style', $twice, $once, new LibraryVocabulary(true)), 'change'));
    }

    public function testAFiltersRuleIsMatchedWhole(): void
    {
        $rule = static fn(string $value): array => ['enabled' => true, 'source' => 'video', 'field' => 'width', 'operator' => 'gte', 'values' => [$value], 'connector' => 'and'];
        $changes = PresetChanges::between('filter', ['rules' => [$rule('3840')], 'additional_files' => ''], ['rules' => [$rule('3800')], 'additional_files' => ''], new LibraryVocabulary(true));

        self::assertSame(['added', 'removed'], array_column($changes, 'change'));
    }

    public function testAColumnThatIsRenamedIsChanged(): void
    {
        $changes = PresetChanges::between('column', [['key' => 'file.filename', 'enabled' => true]], [['key' => 'file.filename', 'enabled' => true, 'label' => 'Name'], ['key' => 'title.title', 'enabled' => true]], new LibraryVocabulary(true));

        self::assertSame(['added', 'changed'], array_column($changes, 'change'));
        self::assertStringContainsString('Filename', $changes[1]['text']);
        self::assertStringContainsString('“Name”', $changes[1]['after']);
    }
}
