<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata\Providers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\ScriptTaskApi;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use Override;

#[ScriptTaskApi('A Matroska file\'s tracks as mkvmerge reads them.')]
class MkvMergeProvider extends AbstractMetadataProvider
{
    /** The fixed first line of a failed read, which a file's report leads with while the tool's own words follow below it. */
    public const string READ_FAILED = 'Could not read the file with mkvmerge';

    public function __construct(
        Config                $config,
        LoggerInterface       $logger,
        ResultHandler         $resultHandler,
        private readonly MkvMergeMetadataCache $mkvMergeMetadataCache,
        private readonly CommandRunner           $execCommand,
        private readonly ToolPathResolver $toolPaths,
        WritePolicy                       $writePolicy,
    ) {
        $this->config = $config;
        $this->logger = $logger;
        $this->resultHandler = $resultHandler;
        $this->writePolicy = $writePolicy;
    }

    /**
     * Reads current container metadata without cache reuse or source timestamp changes.
     * @return Result<array<array-key, mixed>>
     */
    public function readFresh(string $path): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-J', $path);
        $result = $this->execCommand->run($command, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Result::commandFailure('Could not read the file with mkvmerge: ' . MkvMergeIdentifyProblem::fromOutput($this->execCommand->output(), $result->getMessage()))->withCause($result);
        }
        $metadata = Json::decodeValue($this->execCommand->output(), $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if ($jsonError !== null) {
            return Result::invalidJsonFailure('mkvmerge returned invalid metadata: ' . $jsonError);
        }
        if (!is_array($metadata)) {
            return Result::invalidJsonFailure('mkvmerge returned no metadata object.');
        }
        return Result::successWithArray($metadata);
    }

    #[Override]
    protected function getDbCacheObject(): MkvMergeMetadataCache
    {
        return $this->mkvMergeMetadataCache;
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @return Result<string>
     */
    #[Override]
    protected function generateJson(TaskRunFile $taskRunFile): Result
    {
        if (!file_exists(WindowsLongPath::forPhp($taskRunFile->getRealPath()))) {
            return Result::fileNotFoundFailure('File does not exist');
        }

        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-J', $taskRunFile->getRealPath());
        $this->logger->debug('Reading mkvmerge metadata for: ' . LogText::path($taskRunFile->getRealPath()), origin: __METHOD__);
        $execResult = $this->execCommand->run($command, logDebug: false, timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS)->log($this->resultHandler, __METHOD__);
        if ($execResult->isFailure() || !$this->execCommand->output()) {
            $message = self::READ_FAILED . ': ' . MkvMergeIdentifyProblem::fromOutput($this->execCommand->output(), $execResult->getMessage());

            return $execResult->isFailure() ? Result::commandFailure($message)->withCause($execResult) : Result::commandFailure($message);
        }

        $this->mkvMergeMetadataCache->add($taskRunFile, $this->execCommand->output())
            ->log($this->resultHandler, __METHOD__);

        return Result::successWithString($this->execCommand->output(), 'JSON generated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

}
