<?php

declare(strict_types=1);

namespace Tests\Support\Config;

use App\Config\Cli\RunOptions;
use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Presenters\TaskDefinitionPresenter;
use DI\ContainerBuilder;
use PHPUnit\Framework\Assert;
use Tests\Support\Tasks\TaskKeys;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** The Run Task payload uses registered defaults with no stored settings. */
final class TaskPickerRegistryDefaults
{
    /** @return array<string, mixed> */
    public static function payload(): array
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        $run = new RunOptions([]);
        $run->applyMasterDefaults([]);
        $definition = (new TaskRegistry())->get(TaskKeys::of(CleanSubtitleFiles::class));
        Assert::assertNotNull($definition);

        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            TaskDefinitionPresenter::class => \DI\create(TaskDefinitionPresenter::class)->constructor($run),
        ]);
        $presenter = $builder->build()->get(TaskDefinitionPresenter::class);
        Assert::assertInstanceOf(TaskDefinitionPresenter::class, $presenter);

        return $presenter->present($definition);
    }
}

echo json_encode(TaskPickerRegistryDefaults::payload(), JSON_THROW_ON_ERROR);
