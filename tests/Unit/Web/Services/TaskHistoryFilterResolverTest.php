<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Tasks\User\Manage\MoveFiles;
use App\Web\Http\Request;
use App\Web\Models\TaskDashboardDateRange;
use App\Web\Services\TaskHistoryFilterResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** The Task dashboard filter fields become one history filter, the same for the list and its bulk actions. */
final class TaskHistoryFilterResolverTest extends TestCase
{
    private const int NOW = 1_792_000_000;

    public function testEveryFieldReachesTheFilter(): void
    {
        $filter = $this->resolver()->resolve(new Request('POST', '/x', body: [
            'status' => ' Failed ',
            'trigger_source' => ' webhook ',
            'search' => ' move ',
            'date_range' => 'week',
            'kind' => 'system',
            'show_reviewed' => '1',
        ]), self::NOW);

        self::assertSame('failed', $filter->normalizedStatus());
        self::assertSame('webhook', $filter->triggerSource);
        self::assertSame('move', $filter->search);
        self::assertSame(TaskDashboardDateRange::Week->since(self::NOW), $filter->historySince);
        self::assertSame(TaskDashboardKind::System, $filter->kind);
        self::assertSame([TaskKeys::of(MoveFiles::class)], $filter->matchingTaskKeys);
        self::assertTrue($filter->showReviewed);
        self::assertFalse($filter->hidesReviewed());
    }

    public function testBlankFieldsAndAllMeanNoFilter(): void
    {
        $filter = $this->resolver()->resolve(new Request('GET', '/x', ['status' => 'all', 'search' => '  ']), self::NOW);

        self::assertNull($filter->status);
        self::assertNull($filter->triggerSource);
        self::assertNull($filter->search);
        self::assertSame([], $filter->matchingTaskKeys);
        self::assertSame(TaskDashboardDateRange::Month->since(self::NOW), $filter->historySince, 'the range defaults to a month');
        self::assertSame(TaskDashboardKind::All, $filter->kind);
        self::assertFalse($filter->hidesReviewed());
    }

    /** Each error filter hides reviewed runs by default, and no other filter does. */
    public function testOnlyTheErrorFiltersHideReviewedRuns(): void
    {
        $hides = [];
        foreach (['', 'active', 'errors', 'completed', 'completed_with_errors', 'failed', 'canceled'] as $status) {
            $hides[$status] = $this->resolver()->resolve(new Request('GET', '/x', ['status' => $status]), self::NOW)->hidesReviewed();
        }

        self::assertSame(['' => false, 'active' => false, 'errors' => true, 'completed' => false, 'completed_with_errors' => true, 'failed' => true, 'canceled' => false], $hides);
    }

    /** A search finds the old runs of a retired task by the name the history shows for them. */
    public function testASearchMatchesTheNameOfARetiredTask(): void
    {
        $byName = $this->resolver()->resolve(new Request('GET', '/x', ['search' => 'ask media servers']), self::NOW);
        $byMark = $this->resolver()->resolve(new Request('GET', '/x', ['search' => 'retired']), self::NOW);

        self::assertSame(['3cde026f'], $byName->matchingTaskKeys);
        self::assertSame(array_keys(TaskRegistry::RETIRED_KEYS), $byMark->matchingTaskKeys);
    }

    public function testTheAllRangeHasNoCutoff(): void
    {
        self::assertNull($this->resolver()->resolve(new Request('GET', '/x', ['date_range' => 'all']), self::NOW)->historySince);
    }

    private function resolver(): TaskHistoryFilterResolver
    {
        $definition = new TaskDefinition(
            key: TaskKeys::of(MoveFiles::class),
            className: 'MoveFiles',
            label: 'Move Files',
            description: '',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: 'user',
            optionsSchema: [],
            defaultOptions: [],
        );
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('all')->willReturn([TaskKeys::of(MoveFiles::class) => $definition]);

        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap(['Z:' => '/srv/library/media']));

        return new TaskHistoryFilterResolver($registry, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
    }
}
