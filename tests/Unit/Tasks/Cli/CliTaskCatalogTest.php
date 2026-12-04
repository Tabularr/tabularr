<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\MediaInfoSyncSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\StubsTaskRegistry;
use Tests\Support\Tasks\TaskKeys;

/** The catalog reads the registry at every call and splits its tasks into user and system. */
final class CliTaskCatalogTest extends TestCase
{
    use StubsTaskRegistry;

    public function testIsUserReturnsTrueForARegisteredUserTask(): void
    {
        $catalog = new CliTaskCatalog($this->registryOf(self::userTask('a0000001', 'App\\Tasks\\User\\TestTask')));

        $this->assertTrue($catalog->isUser('a0000001'));
        $this->assertFalse($catalog->isSystem('a0000001'));
        $this->assertSame('App\\Tasks\\User\\TestTask', $catalog->userTask('a0000001')?->getClassName());
    }

    public function testIsSystemReturnsTrueForSystemTask(): void
    {
        $catalog = new CliTaskCatalog($this->registryOf(self::systemTask(TaskKeys::scan('scan'), [])));

        $this->assertTrue($catalog->isSystem(TaskKeys::scan('scan')));
        $this->assertFalse($catalog->isUser(TaskKeys::scan('scan')));
        $this->assertNull($catalog->userTask(TaskKeys::scan('scan')));
    }

    public function testGetDefaultsForUserTask(): void
    {
        $catalog = new CliTaskCatalog($this->registryOf(self::userTask('a0000001', 'App\\Tasks\\User\\TestTask', defaults: ['file_time_limit_seconds' => 3600])));

        $this->assertSame(['file_time_limit_seconds' => 3600], $catalog->getDefaults('a0000001'));
    }

    public function testGetDefaultsForSystemTask(): void
    {
        $key = TaskKeys::of(MediaInfoSyncSystemTask::class);
        $catalog = new CliTaskCatalog($this->registryOf(self::systemTask($key, ['file_time_limit_seconds' => 7200])));

        $this->assertSame(['file_time_limit_seconds' => 7200], $catalog->getDefaults($key));
    }

    public function testGetDefaultsForUnknownTaskReturnsEmptyArray(): void
    {
        $catalog = new CliTaskCatalog($this->registryOf());

        $this->assertSame([], $catalog->getDefaults('nonexistent'));
        $this->assertNull($catalog->userTask('nonexistent'));
    }

    public function testListsUserAndSystemKeysApart(): void
    {
        $catalog = new CliTaskCatalog($this->registryOf(
            self::userTask('a0000001', 'App\\Tasks\\User\\TaskA', 'A'),
            self::systemTask(TaskKeys::scan('scan'), []),
            self::userTask('a0000002', 'App\\Tasks\\User\\TaskB', 'B'),
        ));

        $this->assertSame(['a0000001', 'a0000002'], $catalog->listUserKeys());
        $this->assertSame([TaskKeys::scan('scan')], $catalog->listSystemKeys());
    }

    /** Suggestions are the handles of registered tasks, user and system, that share the prefix. */
    public function testSuggestReturnsMatchingHandles(): void
    {
        $catalog = new CliTaskCatalog(new TaskRegistry());

        $suggestions = $catalog->suggest('find');
        $this->assertContains('find-tracks-longer-than-video', $suggestions);
        $this->assertNotContains('remux', $suggestions);
        $this->assertSame([], array_filter($suggestions, static fn(string $handle): bool => !str_starts_with($handle, 'find')));
        $this->assertContains('library-scan', $catalog->suggest('library'));
        $this->assertContains('check-video-truncation', $catalog->suggest('check'));
    }

    public function testSuggestReturnsEmptyArrayForNoMatch(): void
    {
        $this->assertSame([], (new CliTaskCatalog($this->registryOf()))->suggest('zzz'));
    }

    /** @param array<int|string, mixed> $defaults */
    private static function systemTask(string $key, array $defaults): TaskDefinition
    {
        return new TaskDefinition($key, 'App\\Tasks\\System\\Some', 'Some System Task', '', false, false, 1, TaskDefinition::SCOPE_SYSTEM, [], $defaults);
    }
}
