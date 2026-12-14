<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\TitleTagDeleteService;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TitleTagStackFactory;
use Tests\Support\TitleTagStorageTest;

/** Pins queued-tag deletion and rollback at each write boundary. */
final class TitleTagDeleteStorageTest extends TitleTagStorageTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("UPDATE tag_definitions SET config_json = '{\"conditions\":[],\"assignment_mode\":\"maintain\"}'");
        $this->exec("INSERT INTO ui_presets (kind, name, config_json)
            VALUES ('tag_workspace', 'Tag workspace', '{\"tag_key\":\"tag-1\"}')");
    }

    /** Deleting an attached tag forgets its owed sends before its links. */
    public function testDeletingAnAttachedTagForgetsItsOwedSendsBeforeItsLinks(): void
    {
        $result = $this->fixture->deleter()->delete(1);

        self::assertSame(1, self::assertSucceeded($result));
        self::assertSame([
            'tags' => [['id' => 2]],
            'links' => [['id' => 2]],
            'pushes' => [],
            'assignments' => [],
            'rules' => [],
            'workspaces' => [],
            'former' => [],
            'skips' => [['connection_id' => 1, 'remote_key' => '1', 'skip_kind' => 'unlinked']],
        ], [
            'tags' => $this->rows('SELECT id FROM tags'),
            'links' => $this->rows('SELECT id FROM tag_mappings'),
            'pushes' => $this->rows('SELECT * FROM tag_mapping_titles WHERE send_state IS NOT NULL'),
            'assignments' => $this->rows('SELECT * FROM media_title_tags'),
            'rules' => $this->rows('SELECT id FROM tag_definitions'),
            'workspaces' => $this->rows('SELECT id FROM ui_presets'),
            'former' => $this->rows('SELECT * FROM tag_former_links'),
            'skips' => $this->rows('SELECT connection_id, remote_key, skip_kind FROM tag_remote_skips'),
        ]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusedWrites(): iterable
    {
        yield 'remember unlink' => ['linked', 'tag_remote_skips', 'INSERT'];
        yield 'former link' => ['linked', 'tag_former_links', 'INSERT'];
        yield 'linked assignments' => ['linked', 'media_title_tags', 'DELETE'];
        yield 'link records' => ['linked', 'tag_mapping_titles', 'DELETE'];
        yield 'mapping' => ['linked', 'tag_mappings', 'DELETE'];
        yield 'single tag rule' => ['linked', 'tag_definitions', 'DELETE'];
        yield 'shared rule' => ['sharedRule', 'tag_definition_tags', 'DELETE'];
        yield 'manual assignments' => ['manual', 'media_title_tags', 'DELETE'];
        yield 'workspace' => ['linked', 'ui_presets', 'DELETE'];
        yield 'tag' => ['linked', 'tags', 'DELETE'];
    }

    /** A refused delete rolls back every earlier write. */
    #[DataProvider('refusedWrites')]
    public function testARefusedDeleteRollsBackEveryEarlierWrite(string $case, string $table, string $operation): void
    {
        if ($case === 'sharedRule') {
            $this->exec('INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (1, 2)');
        }
        if ($case === 'manual') {
            $this->exec("UPDATE media_title_tags SET source_kind = 'person', source_key = ''");
        }
        $before = $this->snapshot();
        $this->refuseWrite($table, $operation);

        $result = $this->fixture->deleter()->delete(1);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame($before, $this->snapshot());
    }

    /** A successful remote clear sends removals before deleting the tag. */
    public function testASuccessfulRemoteClearSendsRemovalsBeforeDeletingTheTag(): void
    {
        $gateway = new RecordingRemoteTagGateway();
        // Sonarr answers each series with no tags left, which confirms the removals.
        $gateway->reportTagsByTitle = [10 => [], 11 => [], 12 => []];
        $stack = new TitleTagStackFactory($this->main, $this->logger, $this->factory, $this->transaction, $gateway, StubConnectionRegistry::withTypes('sonarr'));
        $service = $this->deleter($stack);

        self::assertSame(1, self::assertSucceeded($service->delete(1, [1])));
        self::assertSame([
            ['operation' => 'remove', 'tag' => '1', 'title_ids' => [10, 11, 12], 'connection_id' => 1],
        ], $gateway->applied);
        self::assertSame([
            ['media_title_id' => 10, 'tags_json' => '[]'],
            ['media_title_id' => 11, 'tags_json' => '[]'],
            ['media_title_id' => 12, 'tags_json' => '[]'],
        ], $this->rows('SELECT media_title_id, tags_json FROM mediamanager_titles ORDER BY media_title_id'));
    }

    /** A refused remote-clear enqueue returns its database failure. */
    public function testARefusedRemoteClearReturnsADatabaseFailure(): void
    {
        $this->refuseWrite('tag_mapping_titles', 'INSERT');

        $result = $this->fixture->deleter()->delete(1, [1]);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }

    /** Builds deletion whose remote clear sends through the caller's stack. */
    private function deleter(TitleTagStackFactory $stack): TitleTagDeleteService
    {
        return new TitleTagDeleteService(
            $this->fixture->tagRepository,
            new TitleTagRuleRepository($this->main, $this->logger, $this->factory, resultHandler: new \App\Core\Utils\ResultHandler($this->logger), ),
            new UiPresetRepository($this->main, $this->logger, new ResultHandler($this->logger), $this->factory),
            $this->fixture->integration,
            new TagSkipRepository($this->main, $this->logger, $this->factory),
            $stack->remoteClear,
            $stack->changes,
            $this->transaction,
        );
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $out = [];
        foreach (['tags', 'tag_mappings', 'media_title_tags', 'title_tag_removals', 'tag_mapping_titles', 'runtime.title_tag_changes', 'tag_former_links',
            'tag_remote_skips', 'tag_definitions', 'tag_definition_tags', 'ui_presets'] as $table) {
            $out[$table] = $this->rows('SELECT * FROM ' . $table . ' ORDER BY rowid');
        }

        return $out;
    }
}
