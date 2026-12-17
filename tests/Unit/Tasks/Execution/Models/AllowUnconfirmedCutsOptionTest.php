<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Config\Cli\OptionSpec;
use App\Config\Cli\OptionSpecRegistry;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Web\Presenters\TaskDefinitionPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;

/** Only Split Multi-Episode Files has Allow Unconfirmed Cuts, as an option of its own. */
final class AllowUnconfirmedCutsOptionTest extends TestCase
{
    private const string KEY = 'allow_unconfirmed_cuts';

    public function testOnlySplitMultiEpisodeFileDeclaresIt(): void
    {
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]));
        $declaring = [];
        foreach ((new TaskRegistry())->all() as $key => $definition) {
            if (array_key_exists(self::KEY, LaunchOptionSanitizer::fieldsByKey($definition))) {
                $declaring[] = $key;
            }
            self::assertSame(
                array_key_exists(self::KEY, LaunchOptionSanitizer::fieldsByKey($definition)),
                in_array(self::KEY, self::keysOf($presenter->presentForApi($definition)), true),
                $definition->getLabel(),
            );
        }

        self::assertSame([TaskKeys::of(SplitMultiEpisodeFile::class)], $declaring);
    }

    /** It is off until a person turns it on, and the panel folds it away. */
    public function testItIsOffAndFoldedOnSplitMultiEpisodeFile(): void
    {
        $split = (new TaskRegistry())->get(TaskKeys::of(SplitMultiEpisodeFile::class));
        self::assertInstanceOf(TaskDefinition::class, $split);
        $field = LaunchOptionSanitizer::fieldsByKey($split)[self::KEY];

        self::assertSame('Allow Unconfirmed Cuts', $field['label'] ?? null);
        self::assertTrue($field['folded'] ?? null);
        self::assertFalse($split->getDefaultOptions()[self::KEY] ?? null);
        self::assertSame(
            'A cut that no black screen or chapter mark confirms is made at the exact share of the runtime, and the parts follow Finished Output, whose Wait When Unsure keeps them in Staged Files. Off, a file with such a cut is not split.',
            $field['description'] ?? null,
        );
    }

    /** A launch and a preset of Split keep it, and no other task takes it. */
    public function testALaunchOfAnotherTaskDropsIt(): void
    {
        $sanitizer = new LaunchOptionSanitizer(self::createStub(LoggerInterface::class));
        $validator = new TaskPresetOptionsValidator();
        foreach ((new TaskRegistry())->all() as $key => $definition) {
            $isSplit = $key === TaskKeys::of(SplitMultiEpisodeFile::class);

            self::assertSame($isSplit ? [self::KEY => true] : [], $sanitizer->sanitize([self::KEY => 'true'], $definition), $definition->getLabel());
            self::assertSame($isSplit ? [self::KEY => true] : [], $validator->check([self::KEY => true], $definition)->options, $definition->getLabel());
        }
    }

    /** The old shared option is gone from the panel, the API, and the command line. */
    public function testNoSharedForceOptionIsLeft(): void
    {
        self::assertNotContains('force', MasterOptions::keys());
        self::assertNotContains('force', array_map(static fn(OptionSpec $spec): string => $spec->cliKey, (new OptionSpecRegistry())->all()));
        foreach ((new TaskRegistry())->all() as $definition) {
            self::assertArrayNotHasKey('force', LaunchOptionSanitizer::fieldsByKey($definition), $definition->getLabel());
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return list<string>
     */
    private static function keysOf(array $payload): array
    {
        $schema = is_array($payload['options_schema'] ?? null) ? $payload['options_schema'] : [];

        return array_values(array_filter(array_column($schema, 'key'), is_string(...)));
    }
}
