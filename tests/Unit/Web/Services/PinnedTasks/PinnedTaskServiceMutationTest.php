<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\PinnedTasks;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Services\PinnedTasks\PinnedTaskOrder;
use App\Web\Services\PinnedTasks\PinnedTaskService;
use PHPUnit\Framework\TestCase;

/** Holds stored pin normalization, natural ordering, and failed writes. */
final class PinnedTaskServiceMutationTest extends TestCase
{
    public function testStoredIdsAreTrimmedBeforeDeduplication(): void
    {
        $service = $this->service(['order' => 'custom', 'task_keys' => [' b ', 'a', 'b', ' ', [], null, ' a ']]);

        self::assertSame(['b', 'a'], $service->current()->taskKeys);
        self::assertSame(PinnedTaskOrder::Custom, $service->current()->order);
    }

    public function testLabelsSortNaturallyAndEqualLabelsSortById(): void
    {
        $service = $this->service(['order' => 'alphabetical', 'task_keys' => ['b', 'a', 'ten', 'two']], ['b' => 'Same', 'a' => 'Same', 'ten' => 'Task 10', 'two' => 'task 2']);

        self::assertSame(['a', 'b', 'two', 'ten'], $service->current()->taskKeys);
    }

    public function testAnUnknownOrderAndScalarIdsReadAsTheDefault(): void
    {
        $list = $this->service(['order' => 'dragged', 'task_keys' => 'a'])->current();

        self::assertSame(['order' => 'alphabetical', 'task_keys' => []], $list->toArray());
    }

    public function testDuplicateDraggedIdsKeepOnePinAndAppendUnsentPins(): void
    {
        $service = $this->service(['order' => 'custom', 'task_keys' => ['a', 'b']]);
        $result = $service->reorder(['b', 'b', 'gone']);

        self::assertTrue($result->isSuccess());
        self::assertSame(['order' => 'custom', 'task_keys' => ['b', 'a']], $result->getValue()->toArray());
    }

    public function testAReadFailureProducesAnEmptyAlphabeticalList(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::databaseFailure('Read refused'));
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('all')->willReturn([]);
        $service = new PinnedTaskService($settings, $registry, new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame(['order' => 'alphabetical', 'task_keys' => []], $service->current()->toArray());
    }

    public function testAWriteFailureDoesNotReportASavedList(): void
    {
        $result = $this->service(['order' => 'custom', 'task_keys' => ['a', 'b']], failure: true)->unpin('a');

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('The pinned tasks could not be saved: ' . ReaderMessage::DATABASE_ERROR, $result->getMessage());
        self::assertSame('Write refused', $result->getCause()?->getMessage());
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, string> $labels
     */
    private function service(array $stored, array $labels = ['a' => 'Alpha', 'b' => 'Beta'], bool $failure = false): PinnedTaskService
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray(['value' => $stored]));
        $settings->method('upsertJson')->willReturn($failure ? Result::databaseFailure('Write refused') : Result::successWithBool(true));
        $definitions = [];
        foreach ($labels as $id => $label) {
            $definition = self::createStub(TaskDefinition::class);
            $definition->method('getKey')->willReturn($id);
            $definition->method('getLabel')->willReturn($label);
            $definition->method('isTaskPickerEligible')->willReturn(true);
            $definitions[$id] = $definition;
        }
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('all')->willReturn($definitions);
        $registry->method('get')->willReturnCallback(static fn(string $id): ?TaskDefinition => $definitions[$id] ?? null);

        return new PinnedTaskService($settings, $registry, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
