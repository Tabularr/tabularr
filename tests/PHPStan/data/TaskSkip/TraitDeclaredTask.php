<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TaskSkip;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;

class TraitDeclaredTask extends AbstractBatchProcessor
{
    use DeclaresSharedSkips;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->sharedSkip($taskRunFile->getExtension() === 'a');
    }
}
