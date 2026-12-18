<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Naming;

use App\Tasks\Naming\GeneratedName;
use App\Tasks\Naming\GeneratedNameKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Tasks/Naming/GeneratedName.php
 *
 * A name Tabularr made from a task's label is recognized by its exact shape and drawn again with
 * any label, and a name a person gave is never taken for one.
 */
final class GeneratedNameTest extends TestCase
{
    private const string LABEL = 'Sync Subtitle Files';

    public function testEachPresetShapeIsRecognizedAndDrawnWithANewLabel(): void
    {
        $default = GeneratedName::ofPreset('Default - ' . self::LABEL, [self::LABEL]);
        $schedule = GeneratedName::ofPreset('Schedule - ' . self::LABEL . ' - 20260101-120000', [self::LABEL]);
        $preset = GeneratedName::ofPreset('Preset - ' . self::LABEL . ' - 20261217-235959', [self::LABEL]);

        self::assertSame(GeneratedNameKind::Default, $default?->kind);
        self::assertSame('Default - Match Subtitles', $default->draw('Match Subtitles'));
        self::assertSame(GeneratedNameKind::Schedule, $schedule?->kind);
        self::assertSame('Schedule - Match Subtitles - 20260101-120000', $schedule->draw('Match Subtitles'));
        self::assertSame(GeneratedNameKind::Preset, $preset?->kind);
        self::assertSame('Preset - Match Subtitles - 20261217-235959', $preset->draw('Match Subtitles'));
    }

    /** @return iterable<string, array{string}> */
    public static function personNames(): iterable
    {
        yield 'a name of its own' => ['Nightly subtitles'];
        yield 'the label alone' => [self::LABEL];
        yield 'another word after the label' => ['Preset - ' . self::LABEL . ' - mine'];
        yield 'a short stamp' => ['Preset - ' . self::LABEL . ' - 2026-12-17'];
        yield 'another case' => ['default - ' . self::LABEL];
        yield 'text after the default' => ['Default - ' . self::LABEL . ' 2'];
    }

    #[DataProvider('personNames')]
    public function testANameAPersonGaveIsNotRecognizedAsAPreset(string $name): void
    {
        self::assertNull(GeneratedName::ofPreset($name, [self::LABEL]));
    }

    public function testATriggerNameKeepsItsSourceAndItsNumber(): void
    {
        $plain = GeneratedName::ofTrigger('Sonarr: ' . self::LABEL, ['Sonarr'], [self::LABEL]);
        $second = GeneratedName::ofTrigger('Sonarr: ' . self::LABEL . ' 2', ['Sonarr'], [self::LABEL]);
        $tenth = GeneratedName::ofTrigger('Sonarr: ' . self::LABEL . ' 10', ['Sonarr'], [self::LABEL]);
        $script = GeneratedName::ofTrigger('Custom Command: ' . self::LABEL, ['Custom Webhook', 'Custom Command'], [self::LABEL]);
        $noSource = GeneratedName::ofTrigger(self::LABEL . ' 3', [], [self::LABEL]);

        self::assertSame('Sonarr: Match Subtitles', $plain?->draw('Match Subtitles'));
        self::assertSame('Sonarr: Match Subtitles 2', $second?->draw('Match Subtitles'));
        self::assertSame('Sonarr: Match Subtitles 10', $tenth?->draw('Match Subtitles'));
        self::assertSame('Custom Command: Match Subtitles', $script?->draw('Match Subtitles'));
        self::assertSame('Match Subtitles 3', $noSource?->draw('Match Subtitles'));
        self::assertSame(GeneratedNameKind::Trigger, $plain->kind);
    }

    public function testATriggerNameTheWizardNeverOffersIsAPersonsName(): void
    {
        self::assertNull(GeneratedName::ofTrigger('Sonarr: ' . self::LABEL . ' 1', ['Sonarr'], [self::LABEL]), 'The wizard numbers from 2.');
        self::assertNull(GeneratedName::ofTrigger('Sonarr: ' . self::LABEL . ' 02', ['Sonarr'], [self::LABEL]));
        self::assertNull(GeneratedName::ofTrigger('Radarr: ' . self::LABEL, ['Sonarr'], [self::LABEL]), 'Another source is a name a person wrote.');
        self::assertNull(GeneratedName::ofTrigger(self::LABEL, ['Sonarr'], [self::LABEL]), 'A source with a name always prefixes it.');
    }

    public function testAnEarlierLabelIsRecognizedAfterTheCurrentOne(): void
    {
        $generated = GeneratedName::ofPreset('Default - Old Name', ['New Name', 'Old Name']);

        self::assertSame('Default - New Name', $generated?->draw('New Name'));
    }

    public function testATaskLabelListLeadsWithTheCurrentOneAndHoldsItsEarlierOnes(): void
    {
        self::assertSame(['Rename Files to Episode Order', 'Rename to Episode Order'], GeneratedName::labelsOf('3b3ffe32', 'Rename Files to Episode Order'));
        self::assertSame(['A Later Name', 'Rename Files to Episode Order', 'Rename to Episode Order'], GeneratedName::labelsOf('3b3ffe32', 'A Later Name'));
        self::assertSame(['Only Name'], GeneratedName::labelsOf('ffff0000', 'Only Name'));
        self::assertSame(
            'Preset - Rename Files to Episode Order - 20261201-080000',
            GeneratedName::ofPreset('Preset - Rename to Episode Order - 20261201-080000', GeneratedName::labelsOf('3b3ffe32', 'Rename Files to Episode Order'))?->draw('Rename Files to Episode Order'),
        );
    }

    public function testStoredColumnsGiveTheNameBack(): void
    {
        $stored = GeneratedName::fromStored('preset', 'Preset - ', ' - 20261217-000000');

        self::assertSame('Preset - Edit Tracks - 20261217-000000', $stored?->draw('Edit Tracks'));
        self::assertNull(GeneratedName::fromStored(null, '', ''), 'A name a person gave stores no kind.');
        self::assertNull(GeneratedName::fromStored('a later kind', '', ''), 'A kind this version does not know is left alone.');
    }

    public function testANewPresetAndASeededScheduleTakeTheirShapes(): void
    {
        self::assertSame('Preset - Edit Tracks - 19700101-000100', GeneratedName::newPreset(60)->draw('Edit Tracks'));
        self::assertSame('Edit Tracks', GeneratedName::seededSchedule()->draw('Edit Tracks'));
        self::assertSame(GeneratedNameKind::Task, GeneratedName::seededSchedule()->kind);
    }
}
