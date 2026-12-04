<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\Web\Config\TaskResultColumns;
use App\Web\Presenters\LibraryVocabulary;

/** Supplies the shared media-filter catalog and lookup vocabulary to UI hosts. */
final class FilterVocabularyProvider
{
    public function __construct(
        private readonly LibraryRepository $libraryRepository,
        private readonly MediaTableContextResolver $mediaTableContextResolver,
        private readonly ResultHandler $resultHandler,
        private readonly MediaServerGroupVisibility $mediaServerGroupVisibility,
        private readonly LibraryRegistry $libraryRegistry,
    ) {}

    /**
     * The filter-builder catalog with connection availability attached to every group.
     * The client hides unavailable groups until a preset references one.
     *
     * @return array<int, array<string, mixed>>
     */
    public function catalog(): array
    {
        return $this->mediaServerGroupVisibility->annotateGroupList($this->labelCatalog(MediaTableMetadata::filterBuilderCatalog()), 'group');
    }

    /**
     * Returns the labels filter chips need before either condition builder opens.
     *
     * @return array<int, array<string, mixed>>
     */
    public function conditionLabels(): array
    {
        $vocabulary = LibraryVocabulary::of($this->libraryRegistry);
        $labels = MediaTableMetadata::conditionLabels();
        foreach ($labels as &$group) {
            $group['label'] = $vocabulary->label($group['label']);
            foreach ($group['fields'] as &$field) {
                $field['label'] = $vocabulary->label($field['label']);
            }
        }
        unset($group, $field);
        // A rule on a run's recorded value names its group outside the results view too.
        // The run in view supplies its field labels.
        $labels[] = ['group' => TaskResultFields::SOURCE, 'label' => TaskResultColumns::HEADER_GROUP_LABEL, 'multi_track' => false, 'fields' => []];
        return $labels;
    }

    /** @return list<array<string, mixed>> */
    public function columns(): array
    {
        return (LibraryVocabulary::of($this->libraryRegistry))->columns();
    }

    /**
     * Returns the sort keys available before the column builder opens.
     *
     * @return array<string, string>
     */
    public function columnSortKeys(): array
    {
        $keys = [];
        foreach (MediaColumnReferenceCatalog::columns() as $key => $column) {
            $sortKey = $column['sort_key'] ?? '';
            if (is_string($sortKey) && $sortKey !== '') {
                $keys[$key] = $sortKey;
            }
        }
        return $keys;
    }

    /** @return array<int, array<string, mixed>> */
    public function columnGroups(): array
    {
        return $this->mediaServerGroupVisibility->annotateGroupList($this->labelCatalog(MediaColumnReferenceCatalog::groupedBuilderOptions()), 'key');
    }

    /** @return array<int, array<string, mixed>> */
    public function filterFields(): array
    {
        return $this->labelCatalog(array_values(MediaTableMetadata::filterFields()));
    }

    /**
     * @param array<int, array<string, mixed>> $catalog
     * @return array<int, array<string, mixed>>
     */
    private function labelCatalog(array $catalog): array
    {
        $vocabulary = LibraryVocabulary::of($this->libraryRegistry);
        /** @var array<int, array<string, mixed>> $catalog */
        $catalog = $vocabulary->catalog($catalog);
        return $catalog;
    }

    /**
     * Callers that already hold the libraries or Servarr maps pass them in so
     * one payload build never loads the same table twice; anything omitted is
     * loaded here.
     *
     * @param array<int, array<string, mixed>>|null $libraries Pre-loaded library rows.
     * @param array<string, array<int, string>>|null $tagMapsByType Pre-loaded per-type Servarr tag maps.
     * @param array<string, array<int, string>>|null $cfMapsByType Pre-loaded per-type custom-format maps.
     * @return array<string, list<array<string, mixed>>>
     */
    public function lookupData(?array $libraries = null, ?array $tagMapsByType = null, ?array $cfMapsByType = null): array
    {
        if ($libraries === null) {
            $librariesResult = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
            /** @var array<int, array<string, mixed>> $libraries */
            $libraries = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
        }

        return $this->mediaTableContextResolver->buildFilterLookupData($libraries, $tagMapsByType, $cfMapsByType);
    }
}
