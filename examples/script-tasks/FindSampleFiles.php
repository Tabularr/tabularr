<?php

declare(strict_types=1);

namespace Tabularr\ScriptTasks;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Lists video files whose name marks them as a sample and whose size is under a limit.
 *
 * A release often carries a short clip named `sample` beside the film or the episode. This
 * finder reports each one, so the user can remove it. It is the example script task: copy it
 * into the data root's `tasks/` folder, then switch it on in Settings → Script Tasks.
 */
#[Task(
    key: '5d117bce',
    label: 'Find Sample Files',
    writesFiles: false,
    description: 'Lists video files whose name marks them as a sample and whose size is under the limit.',
    icon: 'fa-scissors',
    category: 'find',
    defaults: [
        'include_extensions' => ['@video'],
        'max_size_mb'  => self::DEFAULT_MAX_SIZE_MB,
    ],
    optionsSchema: [
        [
            'key'         => 'max_size_mb',
            'type'        => 'number',
            'label'       => 'Sample Size Limit',
            'description' => 'A file named as a sample is listed only when it is smaller than this.',
            'min'         => 1,
            'unit'        => 'MB',
        ],
    ],
    mutatesFiles: false,
    resultProfile: TaskResultProfile::Finder,
    resultWords: ['match' => 'Sample', 'none' => 'No samples'],
)]
final class FindSampleFiles extends AbstractBatchProcessor
{
    /** Larger than any sample clip, and smaller than a short episode. */
    public const int DEFAULT_MAX_SIZE_MB = 300;

    /** The word "sample" standing alone in a name, as in `Film.2020.sample` or `sample-film`. */
    private const string SAMPLE_PATTERN = '/(?<![a-z0-9])sample(?![a-z0-9])/i';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly ByteFormatter $byteFormatter,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if (preg_match(self::SAMPLE_PATTERN, $taskRunFile->getFileName()) !== 1) {
            return ItemResult::unchanged(FileReport::summary('The name does not mark a sample'));
        }

        $limitMb = Cast::toInt($this->taskRunOptions->get('max_size_mb', self::DEFAULT_MAX_SIZE_MB), self::DEFAULT_MAX_SIZE_MB);
        $size = $taskRunFile->getFileSize();
        $sizeText = $this->byteFormatter->format($size);
        if ($size >= $limitMb * 1024 * 1024) {
            return ItemResult::unchanged(FileReport::summary('Named as a sample, but ' . $sizeText . ' is not under ' . $limitMb . ' MB'));
        }

        return Result::successWithObject(
            ProcessOutcome::matched()->withReport(FileReport::summary('A sample of ' . $sizeText)),
            'The file is a sample.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
