<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\MediaTableContextResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/** Filter vocabulary preserves complete catalogs and request-local lookup data. */
final class FilterVocabularyProviderTest extends TestCase
{
    /** Preloaded rows bypass reads while omitted rows preserve success and failure outcomes. */
    public function testLookupDataPreservesPreloadedAndFetchedLibraries(): void
    {
        $rows = [['id' => 7, 'name' => 'Movies']];
        $tags = ['radarr' => [8 => 'Tag']];
        $formats = ['radarr' => [9 => 'Format']];
        $repository = $this->createMock(LibraryRepository::class);
        $repository->expects(self::exactly(2))->method('listLibraries')->willReturnOnConsecutiveCalls(
            Result::successWithArray($rows),
            Result::databaseFailure('read refused'),
        );
        $context = $this->createMock(MediaTableContextResolver::class);
        $seen = [];
        $context->expects(self::exactly(3))->method('buildFilterLookupData')
            ->willReturnCallback(static function (array $libraries, ?array $tagMaps, ?array $formatMaps) use (&$seen): array {
                $seen[] = [$libraries, $tagMaps, $formatMaps];
                return ['libraries' => $libraries];
            });
        $provider = $this->provider($repository, $context, false);
        self::assertSame(['libraries' => $rows], $provider->lookupData($rows, $tags, $formats));
        self::assertSame(['libraries' => $rows], $provider->lookupData());
        self::assertSame(['libraries' => []], $provider->lookupData());
        self::assertSame([[$rows, $tags, $formats], [$rows, null, null], [[], null, null]], $seen);
    }

    /** Music wording follows the current registry answer across every complete catalog. */
    public function testCatalogsUseLibraryVocabularyAndConnectionAvailability(): void
    {
        foreach ([false, true] as $music) {
            $provider = $this->provider(self::createStub(LibraryRepository::class), self::createStub(MediaTableContextResolver::class), $music);
            foreach ([$provider->columns(), $provider->catalog(), $provider->columnGroups(), $provider->filterFields()] as $catalog) {
                self::assertGreaterThan(10, count($catalog));
                $encoded = json_encode($catalog, JSON_THROW_ON_ERROR);
                self::assertStringContainsString($music ? 'Season / Disc' : 'Season', str_replace('\\/', '/', $encoded));
            }
            $groups = array_column($provider->columnGroups(), null, 'key');
            self::assertTrue($groups['file']['available']);
            self::assertFalse($groups['plex_title']['available']);
            self::assertSame('Plex', $groups['plex_title']['required_connection']);
        }
    }

    /** The early sort projection covers every sortable column without builder metadata. */
    public function testColumnSortKeysMatchTheCompleteCatalog(): void
    {
        $provider = $this->provider(self::createStub(LibraryRepository::class), self::createStub(MediaTableContextResolver::class), false);
        $expected = [];
        foreach ($provider->columns() as $column) {
            if (($column['sort_key'] ?? '') !== '') {
                self::assertIsString($column['key']);
                $expected[$column['key']] = $column['sort_key'];
            }
        }
        self::assertSame($expected, $provider->columnSortKeys());
        self::assertLessThan(strlen(json_encode($provider->columns(), JSON_THROW_ON_ERROR)), strlen(json_encode($expected, JSON_THROW_ON_ERROR)));
    }

    /**
     * Chip labels cover every field, including hidden fields and unavailable sources, and
     * name the group of a run's recorded values, whose fields belong to the run in view.
     */
    public function testConditionLabelsMatchEveryCatalogEntry(): void
    {
        foreach ([false, true] as $music) {
            $provider = $this->provider(self::createStub(LibraryRepository::class), self::createStub(MediaTableContextResolver::class), $music);
            $expected = [];
            foreach ($provider->catalog() as $group) {
                self::assertIsArray($group['fields']);
                $fields = [];
                foreach ($group['fields'] as $field) {
                    self::assertIsArray($field);
                    $fields[] = ['field' => $field['field'], 'label' => $field['label']]
                        + (isset($field['value_labels']) ? ['value_labels' => $field['value_labels']] : [])
                        + (($field['value_type'] ?? '') === 'bool_select' ? ['value_labels' => MediaTableMetadata::YES_NO_NAMES] : [])
                        + (isset($field['gone_label']) ? ['lookup_type' => $field['lookup_type'], 'gone_label' => $field['gone_label']] : []);
                }
                // A chip names a source as the builder's source list does.
                $label = MediaTableMetadata::BUILDER_SOURCE_NAMES[Cast::toString($group['group'])] ?? $group['label'];
                $expected[] = ['group' => $group['group'], 'label' => $label, 'multi_track' => $group['multi_track'], 'fields' => $fields];
            }
            $expected[] = ['group' => 'task_result', 'label' => 'Task run values', 'multi_track' => false, 'fields' => []];
            self::assertSame($expected, $provider->conditionLabels());
        }
    }

    /** Constructs the provider without external service or database access. */
    private function provider(LibraryRepository $libraries, MediaTableContextResolver $context, bool $music): FilterVocabularyProvider
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('hasMusicLibraries')->willReturn($music);
        $registry->method('hasSeriesLibraries')->willReturn(true);
        return new FilterVocabularyProvider(
            $libraries,
            $context,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            new MediaServerGroupVisibility(StubConnectionRegistry::withTypes()->providers()),
            $registry,
        );
    }
}
