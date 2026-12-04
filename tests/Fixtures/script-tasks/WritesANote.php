<?php

declare(strict_types=1);

namespace Tabularr\ScriptTasks;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;

/**
 * Writes a note beside each video through the public set's writing path: a temp path from
 * OutputTempPathProvider, FileInstaller::installBeside() and an OutputFile the run records.
 */
#[Task(
    key: '7a3c5e01',
    label: 'Write Fixture Notes',
    writesFiles: true,
    description: 'Writes a note beside each video.',
    category: 'convert',
    defaults: ['include_extensions' => ['@video'], 'skip_processed' => false],
    mutatesFiles: true,
)]
final class WritesANote extends AbstractBatchProcessor
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly OutputTempPathProvider $tempPaths,
        private readonly FileInstaller $installer,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $source = $taskRunFile->getEffectivePath();
        $destination = preg_replace('/\.[^.\/\\\\]+$/D', '', $source) . '.note.txt';
        if (is_file(WindowsLongPath::forPhp($destination))) {
            return ItemResult::unchanged(FileReport::summary('The note is already there'));
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report(FileReport::summary('Would write a note'))->build());
        }

        $temp = $this->tempPaths->forSource($source, 'txt')->log($this->resultHandler, __METHOD__);
        if ($temp->isFailure()) {
            return $temp;
        }
        file_put_contents(WindowsLongPath::forPhp($temp->getValue()), 'A note about ' . basename($source) . "\n");
        $installed = $this->installer->installBeside($taskRunFile, $temp->getValue(), $destination)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            $this->tempPaths->release($temp->getValue());
            return $installed;
        }

        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile($destination, OutputKind::AddIndependent))
            ->report(FileReport::summary('Wrote a note'))
            ->build());
    }
}
