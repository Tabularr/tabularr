<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskOptionRequirements;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Audio\RemoveAudioTracks;
use App\Tasks\User\Subtitles\RemoveSubtitleTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** PHP and JS share the set rule, and declared requirements name unset task options. */
final class TaskOptionRequirementsTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool}> */
    public static function values(): iterable
    {
        $json = file_get_contents(__DIR__ . '/../../../Fixtures/Tasks/option-set-cases.json');
        self::assertNotFalse($json);
        $cases = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($cases);
        foreach ($cases as $case) {
            self::assertIsArray($case);
            self::assertIsString($case['name']);
            self::assertIsBool($case['set']);
            yield $case['name'] => [$case['value'], $case['set']];
        }
    }

    #[DataProvider('values')]
    public function testSetRule(mixed $value, bool $set): void
    {
        self::assertSame($set, TaskOptionRequirements::isSet($value));
    }

    public function testEveryRequirementNamesADeclaredOptionWhoseDefaultIsUnset(): void
    {
        $count = 0;
        foreach ((new TaskRegistry())->all() as $definition) {
            self::assertSame([], $this->contractErrors($definition), $definition->getLabel());
            $count += count($definition->getRequiresOneOf());
        }
        self::assertGreaterThanOrEqual(16, $count);
    }

    public function testAnUndeclaredRequirementAndASetDefaultFailTheContract(): void
    {
        $definition = new TaskDefinition('test', '', 'Test', '', false, false, 1, 'user', [['key' => 'present']], ['present' => true], requiresOneOf: ['missing', 'present']);
        self::assertSame(['missing is not declared', 'present has a set default'], $this->contractErrors($definition));
    }

    /** @return list<string> */
    private function contractErrors(TaskDefinition $definition): array
    {
        $keys = array_column($definition->getOptionsSchema(), 'key');
        $errors = [];
        foreach ($definition->getRequiresOneOf() as $key) {
            if (!in_array($key, $keys, true)) {
                $errors[] = $key . ' is not declared';
            } elseif (!array_key_exists($key, $definition->getDefaultOptions()) || TaskOptionRequirements::isSet($definition->getDefaultOptions()[$key])) {
                $errors[] = $key . ' has a set default';
            }
        }
        return $errors;
    }

    public function testDefaultsAndExplicitClearsUseTheEffectiveOptions(): void
    {
        $definition = new TaskDefinition('test', '', 'Test', '', false, false, 1, 'user', [], ['list' => ['en']], requiresOneOf: ['list']);
        self::assertNull(TaskOptionRequirements::refusal($definition, []));
        self::assertSame('Test cannot run until one of its options is set.', TaskOptionRequirements::refusal($definition, ['list' => []]));
        self::assertSame(['list'], $definition->toArray()['requires_one_of']);
    }

    public function testKeepForcedDoesNotEnableSubtitleRemovalAndBadChannelBoundsAreRefused(): void
    {
        $registry = new TaskRegistry();
        $subtitles = $registry->get(TaskKeys::of(RemoveSubtitleTracks::class));
        self::assertNotNull($subtitles);
        self::assertNotNull(TaskOptionRequirements::refusal($subtitles, ['keep_forced' => true]));
        self::assertNull(TaskOptionRequirements::refusal($subtitles, ['keep_forced' => true, 'remove_sdh' => true]));
        $audio = $registry->get(TaskKeys::of(RemoveAudioTracks::class));
        self::assertNotNull($audio);
        self::assertSame(NameMark::fromStars('*Maximum Channels to Keep* cannot be less than *Minimum Channels to Keep* when both options are greater than 0.'), TaskOptionRequirements::refusal($audio, ['min_channels' => 8, 'max_channels' => 6]));
        self::assertNull(TaskOptionRequirements::refusal($audio, ['min_channels' => 8, 'max_channels' => 0]));
        self::assertNull(TaskOptionRequirements::refusal($audio, ['min_channels' => 0, 'max_channels' => 6]));
    }
}
