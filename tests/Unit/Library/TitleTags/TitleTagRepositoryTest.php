<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Models\ResultSubtype;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStorageTest;

/** Pins database refusals from every catalog and dependency write. */
final class TitleTagRepositoryTest extends TitleTagStorageTest
{
    /** @return iterable<string, array{'create'|'update'|'visibility'|'appearance'|'archive'|'archiveMany'|'remoteArchive'|'delete'|'ruleOutput'|'assignments'|'merge'|'forgetTag'|'clearSends', string, string}> */
    public static function refusedWrites(): iterable
    {
        yield 'create' => ['create', 'tags', 'INSERT'];
        yield 'update' => ['update', 'tags', 'UPDATE'];
        yield 'panel visibility' => ['visibility', 'tags', 'UPDATE'];
        yield 'appearance' => ['appearance', 'tags', 'UPDATE'];
        yield 'archive' => ['archive', 'tags', 'UPDATE'];
        yield 'bulk archive' => ['archiveMany', 'tags', 'UPDATE'];
        yield 'remote archive' => ['remoteArchive', 'tags', 'UPDATE'];
        yield 'delete' => ['delete', 'tags', 'DELETE'];
        yield 'rule output' => ['ruleOutput', 'tag_definition_tags', 'DELETE'];
        yield 'forget the tag\'s states' => ['forgetTag', 'media_title_tags', 'DELETE'];
        yield 'merge junction insert' => ['merge', 'tag_definition_tags', 'INSERT'];
        yield 'merge junction delete' => ['merge', 'tag_definition_tags', 'DELETE'];
        yield 'merge lets go of the link\'s sends' => ['clearSends', 'tag_mapping_titles', 'UPDATE'];
        yield 'merge mappings' => ['merge', 'tag_mappings', 'UPDATE'];
        yield 'merge former links' => ['merge', 'tag_former_links', 'UPDATE'];
        yield 'merge rule conditions' => ['merge', 'tag_definitions', 'UPDATE'];
    }

    /**
     * A refused write returns a database failure.
     * @param 'create'|'update'|'visibility'|'appearance'|'archive'|'archiveMany'|'remoteArchive'|'delete'|'ruleOutput'|'forgetTag'|'clearSends'|'merge' $write
     */
    #[DataProvider('refusedWrites')]
    public function testARefusedWriteReturnsADatabaseFailure(string $write, string $table, string $operation): void
    {
        if ($write === 'delete') {
            $this->exec('UPDATE tag_mapping_titles SET send_operation = NULL, send_state = NULL, attempts = 0');
            $this->exec('DELETE FROM media_title_tags');
            $this->exec('DELETE FROM tag_mappings');
            $this->exec('DELETE FROM tag_former_links');
            $this->exec('DELETE FROM tag_definition_tags');
        }
        $this->refuseWrite($table, $operation);
        $tags = $this->fixture->tagRepository;
        $result = match ($write) {
            'create' => $tags->create('New', 'new', '', null, null),
            'update' => $tags->update(1, 'Changed', 'changed', '', null, null, 1),
            'visibility' => $tags->setPanelVisibilityMany([1], false),
            'appearance' => $tags->setAppearanceMany([1], 'set', '#112233', 'set', 'star'),
            'archive' => $tags->setArchived(1, true),
            'archiveMany' => $tags->setArchivedMany([1], true),
            'remoteArchive' => $tags->archiveAsRemoteDeleted(1, 1),
            'delete' => $tags->delete(1),
            'ruleOutput' => $tags->removeRuleOutputTag(1, 1),
            'forgetTag' => $this->stack->changes->forgetTag(1),
            'clearSends' => $this->stack->sends->clearForMapping(1),
            'merge' => $tags->moveAutomationDependencies(1, 2, 'tag-1', 'tag-2'),
        };

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertStringContainsString('storage refusal', $result->getMessage());
    }

    /** Deleting an attached tag refuses the foreign key. */
    public function testDeletingAnAttachedTagRefusesTheForeignKey(): void
    {
        $result = $this->fixture->tagRepository->delete(1);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }
}
