<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Core\Process\ExternalTool;
use App\Tasks\Batch\Contracts\ChecksFileNeedsInterface;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every task that reads with Tesseract declares the English model and tells which of its files wait
 * for a model, so Run Task names a missing model on the task's tile and a run whose every file
 * waits for one stops before its first file with one sentence, as it does for a missing tool. A task
 * that leaves either out opens each file only to skip it, and its tile says nothing of the model.
 */
final class TasksThatReadWithTesseractCheckTheirModelsTest extends TestCase
{
    public function testEveryTaskThatNeedsTesseractChecksItsModels(): void
    {
        $readers = array_filter(
            (new TaskRegistry())->all(),
            static fn(TaskDefinition $definition): bool => \in_array(ExternalTool::Tesseract, $definition->getRequiredTools(), true),
        );
        self::assertNotEmpty($readers);

        foreach ($readers as $definition) {
            self::assertContains(TaskModel::TesseractEnglish, $definition->getModels(), $definition->getLabel() . ' declares no Tesseract model.');
            self::assertTrue(
                is_subclass_of($definition->getClassName(), ChecksFileNeedsInterface::class),
                $definition->getLabel() . ' does not tell which of its files wait for a model.',
            );
        }
    }
}
