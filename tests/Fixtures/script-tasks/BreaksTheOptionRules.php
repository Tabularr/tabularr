<?php

declare(strict_types=1);

namespace Tabularr\ScriptTasks;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Contracts\Task;

#[Task(
    key: '9e0c41aa',
    label: 'Fixture Task',
    writesFiles: false,
    category: 'find',
    mutatesFiles: false,
    optionsSchema: [['key' => 'keep_small', 'type' => 'checkbox', 'label' => 'small files only', 'description' => 'Lists small files.']],
)]
final class BreaksTheOptionRules extends AbstractBatchProcessor
{
    public function __construct(Config $config, LoggerInterface $logger, ResultHandler $resultHandler)
    {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return ItemResult::unchanged('Checked ' . $taskRunFile->getBaseName());
    }
}
